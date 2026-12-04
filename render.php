<?php
// Render Tickey's TRMNL screens with LaraPaper and write a static TRMNL API site.
// Usage: php render.php /path/to/larapaper out_dir base_url
//
// Screens come from two places, shown in this order:
//   plugins.json  - plugins exported from a LaraPaper editor (publish.sh)
//   screens.yml   - community catalog plugins added by name (edit on github.com)
//
// The site works with TRMNL firmware pointed at base_url:
//   GET {base}/api/setup    -> static pairing reply
//   GET {base}/api/display  -> the screen for this time slot (rotates through all screens)

[$_, $root, $outDir, $baseUrl] = $argv + [null, null, 'site', ''];
$baseUrl = rtrim($baseUrl, '/');
$here = __DIR__;

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\GenerateScreenJob;
use App\Models\Device;
use App\Models\DeviceModel;
use App\Models\Plugin;
use App\Models\User;
use App\Services\PluginImportService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

function say(string $s): void
{
    fwrite(STDERR, $s."\n");
}

$screensCfg = is_file("$here/screens.yml") ? (Yaml::parseFile("$here/screens.yml") ?? []) : [];
$slotMinutes = max(1, (int) ($screensCfg['minutes_per_screen'] ?? (getenv('SLOT_MINUTES') ?: 30)));

@mkdir("$outDir/api", 0777, true);
@mkdir("$outDir/screens", 0777, true);

$user = User::firstOrCreate(['email' => 'cloud@tickey.local'], ['name' => 'Tickey', 'password' => bcrypt(Str::random(32))]);
// Time zone for every plugin (clocks, departure times, "updated at").
$tz = (string) ($screensCfg['timezone'] ?? 'America/Los_Angeles');
if (! in_array($tz, timezone_identifiers_list(), true)) {
    $tz = 'America/Los_Angeles';
}
$user->timezone = $tz;
$user->save();
say("Time zone: $tz");
$model = DeviceModel::where('name', 'og_plus')->first() ?? DeviceModel::where('width', 800)->first();
$device = Device::firstOrCreate(['mac_address' => '00:00:00:00:00:01'], [
    'name' => 'Tickey cloud', 'friendly_id' => 'TICKEY', 'api_key' => Str::random(22), 'user_id' => $user->id,
    'default_refresh_interval' => $slotMinutes * 60, 'device_model_id' => $model?->id, 'width' => 800, 'height' => 480,
]);

$stamp = gmdate('YmdHi');
$screens = [];
$problems = [];

// Last published screens (name => file), so a screen whose data source is down this round
// keeps showing its last good image instead of disappearing.
$previous = [];
try {
    foreach (Http::timeout(15)->get("$baseUrl/screens.json")->json() ?? [] as $p) {
        if (! empty($p['name']) && ! empty($p['file'])) {
            $previous[$p['name']] = $p['file'];
        }
    }
} catch (Throwable) {
}

// Optional per-plugin style tweaks from screens.yml ("css:"), added after the plugin's own styles.
function applyCss(Plugin $plugin, $css): void
{
    $css = trim((string) $css);
    if ($css === '' || str_contains($css, '</style')) {
        return;
    }
    $tag = "\n<style>$css</style>";
    if (! empty($plugin->render_markup_shared)) {
        $plugin->render_markup_shared .= $tag;
    } else {
        $plugin->render_markup = (string) $plugin->render_markup.$tag;
    }
    $plugin->save();
}

// Flight plugins using the free ADSB.lol feed get no routes or aircraft names from it.
// Fill them in from adsbdb.com (free, no account) before the plugin's own script runs.
// Distance (nm) from a point to the great-circle path between two airports.
function crossTrackNm(float $lat, float $lon, float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $R = 3440.065;  // earth radius, nm
    $rad = M_PI / 180;
    $d13 = 2 * asin(sqrt(sin(($lat - $lat1) * $rad / 2) ** 2 + cos($lat1 * $rad) * cos($lat * $rad) * sin(($lon - $lon1) * $rad / 2) ** 2));
    $brg = fn ($la1, $lo1, $la2, $lo2) => atan2(sin(($lo2 - $lo1) * $rad) * cos($la2 * $rad),
        cos($la1 * $rad) * sin($la2 * $rad) - sin($la1 * $rad) * cos($la2 * $rad) * cos(($lo2 - $lo1) * $rad));
    $xt = asin(sin($d13) * sin($brg($lat1, $lon1, $lat, $lon) - $brg($lat1, $lon1, $lat2, $lon2)));
    $at = acos(max(-1, min(1, cos($d13) / max(1e-9, cos($xt)))));
    $d12 = 2 * asin(sqrt(sin(($lat2 - $lat1) * $rad / 2) ** 2 + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lon2 - $lon1) * $rad / 2) ** 2));
    if ($at > $d12 + 0.02) {  // beyond the destination: distance to the nearer airport instead
        $d23 = 2 * asin(sqrt(sin(($lat - $lat2) * $rad / 2) ** 2 + cos($lat2 * $rad) * cos($lat * $rad) * sin(($lon - $lon2) * $rad / 2) ** 2));
        return min($d13, $d23) * $R;
    }
    return abs($xt) * $R;
}

function enrichAdsb(array $payload): array
{
    if (! isset($payload['ac']) || ! is_array($payload['ac'])) {
        return $payload;
    }
    static $cache = [];
    $get = function (string $url) use (&$cache) {
        if (! array_key_exists($url, $cache)) {
            try {
                $r = Http::timeout(6)->get($url);
                $cache[$url] = $r->successful() ? ($r->json('response') ?? null) : null;
            } catch (Throwable) {
                $cache[$url] = null;
            }
        }
        return $cache[$url];
    };
    // Closest aircraft first (ADSB.lol gives distance as "dst"); look up a handful.
    $order = array_keys($payload['ac']);
    usort($order, fn ($a, $b) => ($payload['ac'][$a]['dst'] ?? 1e9) <=> ($payload['ac'][$b]['dst'] ?? 1e9));
    $filled = 0;
    foreach (array_slice($order, 0, 6) as $i) {
        $row = &$payload['ac'][$i];
        $callsign = strtoupper(trim((string) ($row['flight'] ?? '')));
        if ($callsign !== '' && empty($row['orig_iata']) && empty($row['dest_iata'])) {
            $fr = $get('https://api.adsbdb.com/v0/callsign/'.rawurlencode($callsign))['flightroute'] ?? null;
            // Only trust the route if this plane is actually near its path (flight numbers get
            // reused, and the free database has stale routes).
            $plausible = is_array($fr) && isset($row['lat'], $row['lon'], $fr['origin']['latitude'], $fr['destination']['latitude'])
                && crossTrackNm((float) $row['lat'], (float) $row['lon'],
                    (float) $fr['origin']['latitude'], (float) $fr['origin']['longitude'],
                    (float) $fr['destination']['latitude'], (float) $fr['destination']['longitude']) <= 80;
            // The airline comes from the flight number's prefix (reliable even when the route is stale).
            if (is_array($fr) && ! empty($fr['airline']['name']) && preg_match('/^[A-Z]{3}\d/', $callsign)) {
                $row['ownOp'] = $fr['airline']['name'];
                $row['_airline_set'] = true;
            }
            if (is_array($fr) && ! $plausible) {
                say("note  ignoring stale route for $callsign (".($fr['origin']['iata_code'] ?? '?').'→'.($fr['destination']['iata_code'] ?? '?').')');
            }
            if ($plausible) {
                $row['orig_iata'] = $fr['origin']['iata_code'] ?? ($fr['origin']['icao_code'] ?? null);
                $row['dest_iata'] = $fr['destination']['iata_code'] ?? ($fr['destination']['icao_code'] ?? null);
                $filled++;
            }
        }
        $hex = strtolower(trim((string) ($row['hex'] ?? ''), " ~"));
        if ($hex !== '' && (empty($row['desc']) || empty($row['r']) || empty($row['ownOp']))) {
            $ac = $get('https://api.adsbdb.com/v0/aircraft/'.rawurlencode($hex))['aircraft'] ?? null;
            if (is_array($ac)) {
                if (empty($row['desc'])) {
                    $row['desc'] = trim(($ac['manufacturer'] ?? '').' '.($ac['type'] ?? ''));
                }
                if (empty($row['r']) && ! empty($ac['registration'])) {
                    $row['r'] = $ac['registration'];
                }
                // Registered owner is often a bank, lessor or manufacturer: only for private planes.
                if (empty($row['ownOp']) && empty($row['_airline_set']) && ! empty($ac['registered_owner'])
                    && ! preg_match('/^[A-Z]{3}\d/', $callsign)) {
                    $row['ownOp'] = $ac['registered_owner'];
                }
            }
        }
        unset($row['_airline_set']);
        unset($row);
    }
    say("note  flight data: added routes for $filled aircraft from adsbdb.com");
    return $payload;
}

// A payload failed if it (or any IDX_n part of a multi-URL plugin) is just an error.
$isError = fn ($v): bool => is_array($v) && isset($v['error']) && count($v) === 1;
$failedParts = function ($payload) use ($isError): array {
    if (empty($payload)) {
        return ['*'];
    }
    if (! is_array($payload)) {
        return [];
    }
    if ($isError($payload)) {
        return ['*'];
    }
    $bad = [];
    foreach ($payload as $k => $v) {
        if (is_string($k) && str_starts_with($k, 'IDX_') && $isError($v)) {
            $bad[] = $k;
        }
    }
    return $bad;
};

$render = function (Plugin $plugin, string $name, ?string $catalogName = null)
    use (&$screens, &$problems, $device, $outDir, $stamp, $previous, $baseUrl, $failedParts) {
    $n = count($screens) + count($problems);
    // Fall back to the last good image of this screen (if there is one).
    $stale = function (string $why) use (&$screens, &$problems, $name, $catalogName, $previous, $baseUrl, $outDir): void {
        $old = $previous[$name] ?? null;
        if ($old) {
            try {
                $img = Http::timeout(20)->get("$baseUrl/screens/$old");
                if ($img->successful() && strlen($img->body()) > 100) {
                    file_put_contents("$outDir/screens/$old", $img->body());
                    $screens[] = ['name' => $name, 'file' => $old, 'catalog' => $catalogName, 'stale' => true];
                    say("keep  $name (showing last good screen: $why)");
                    return;
                }
            } catch (Throwable) {
            }
        }
        $problems[] = "$name: $why";
        say("skip  $name ($why)");
    };
    try {
        if ($plugin->data_strategy === 'polling' && $plugin->polling_url) {
            // Fetch, and keep re-asking for any parts that failed (slow or rate-limited APIs),
            // combining the good parts across attempts. Then shape the data with the plugin's script.
            $merged = $plugin->fetchPollingPayload();
            $urlLines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $plugin->polling_url))));
            for ($try = 1; $try <= 6 && ($bad = $failedParts($merged)); $try++) {
                say("retry $name (missing: ".implode(',', $bad).", attempt $try)");
                sleep(2 * $try);  // back off: free APIs limit how fast you can ask
                if ($bad === ['*'] || count($urlLines) < 2) {
                    $merged = $plugin->fetchPollingPayload();
                    continue;
                }
                // Multi-part data: re-ask only for the missing parts, one at a time.
                foreach ($bad as $k) {
                    $i = (int) substr($k, 4);
                    if (! isset($urlLines[$i])) {
                        continue;
                    }
                    $one = $plugin->replicate();
                    $one->polling_url = $urlLines[$i];
                    $part = $one->fetchPollingPayload();
                    if (! $failedParts($part)) {
                        $merged[$k] = $part;
                    }
                    sleep(1);
                }
            }
            if ($failedParts($merged)) {
                $stale("its data source didn't answer");
                return;
            }
            if (str_contains((string) $plugin->polling_url, 'adsb.lol') && is_array($merged)) {
                $merged = enrichAdsb($merged);
            }
            $attrs = (new ReflectionMethod(Plugin::class, 'transformedPayloadAttributes'))->invoke($plugin, $merged);
            $plugin->update($attrs);
            $plugin->refresh();
            if ($plugin->transform_error) {
                say("note  $name: data script problem: ".Str::limit((string) $plugin->transform_error, 200));
            }
            // Very large data can't be handed to the TRMNL-compatible template engine (128 KB limit).
            // Keep only the fields the plugin's templates actually mention (a template can't show
            // anything it doesn't name), which typically shrinks it a lot.
            $size = strlen((string) json_encode($plugin->data_payload));
            if ($size > 40000) {
                $tpl = implode("\n", array_filter([$plugin->render_markup, $plugin->render_markup_shared,
                    $plugin->render_markup_half_horizontal, $plugin->render_markup_half_vertical, $plugin->render_markup_quadrant]));
                $prune = function ($v) use (&$prune, $tpl) {
                    if (! is_array($v)) {
                        return $v;
                    }
                    if (array_is_list($v)) {
                        return array_map($prune, $v);
                    }
                    $out = [];
                    foreach ($v as $k => $x) {
                        if (str_contains($tpl, (string) $k)) {
                            $out[$k] = $prune($x);
                        }
                    }
                    return $out;
                };
                $slim = $prune($plugin->data_payload);
                $plugin->data_payload = $slim;
                $plugin->save();
                say("note  $name: trimmed data from $size to ".strlen((string) json_encode($slim)).' bytes');
            }
        }
        try {
            $markup = $plugin->render(device: $device);
        } catch (Throwable $te) {
            // Templates written for TRMNL's own engine: retry with the compatible renderer.
            if ($plugin->preferred_renderer !== 'trmnl-liquid' && config('services.trmnl.liquid_enabled')
                && str_contains(get_class($te), 'Liquid')) {
                say("note  $name: retrying with trmnl-liquid (".Str::limit($te->getMessage(), 80).')');
                $plugin->preferred_renderer = 'trmnl-liquid';
                $plugin->save();
                $markup = $plugin->render(device: $device);
            } else {
                throw $te;
            }
        }
        if (str_contains($markup, 'TRMNL_SKIP_DISPLAY')) {
            $stale('the plugin chose not to show anything (often missing settings)');
            return;
        }
        GenerateScreenJob::dispatchSync($device->id, $plugin->id, $markup, null);
        $plugin->refresh();
        $src = "images/generated/{$plugin->current_image}.png";
        if (! $plugin->current_image || ! Storage::disk('public')->exists($src)) {
            $stale('no image was produced');
            return;
        }
        $file = sprintf('%02d-%s-%s.png', $n, Str::slug($name) ?: 'screen', $stamp);
        copy(Storage::disk('public')->path($src), "$outDir/screens/$file");
        $screens[] = ['name' => $name, 'file' => $file, 'catalog' => $catalogName];
        say("ok    $name -> $file");
    } catch (Throwable $e) {
        $stale(Str::limit($e->getMessage(), 200));
    }
};

// 1. Plugins exported from the LaraPaper editor.
$defs = is_file("$here/plugins.json") ? (json_decode(file_get_contents("$here/plugins.json"), true)['plugins'] ?? []) : [];
foreach ($defs as $def) {
    try {
        $plugin = Plugin::create(array_merge($def, ['user_id' => $user->id, 'uuid' => (string) Str::uuid()]));
    } catch (Throwable $e) {
        $problems[] = ($def['name'] ?? 'plugin').': '.Str::limit($e->getMessage(), 200);
        continue;
    }
    $render($plugin, $def['name'] ?? 'Plugin');
}

// 2. Community catalog plugins listed in screens.yml.
$wanted = $screensCfg['catalog'] ?? [];
$catalog = [];
try {
    $catalog = Yaml::parse(Http::timeout(30)->get(config('app.catalog_url'))->throw()->body()) ?? [];
} catch (Throwable $e) {
    say('Could not download the plugin catalog: '.$e->getMessage());
}
$trmnlRecipes = [];  // official TRMNL catalog: id => recipe
try {
    for ($page = 1; $page <= 40; $page++) {
        $resp = Http::timeout(30)->retry(2, 1000)->get('https://trmnl.com/recipes.json', ['page' => $page, 'per_page' => 100])->throw()->json();
        foreach ($resp['data'] ?? [] as $r) {
            $trmnlRecipes[(string) $r['id']] = $r;
        }
        if (empty($resp['next_page_url'])) {
            break;
        }
    }
    say('TRMNL catalog: '.count($trmnlRecipes).' plugins');
} catch (Throwable $e) {
    say('Could not download the TRMNL catalog: '.$e->getMessage());
}
if ($wanted) {
    $importer = app(PluginImportService::class);
    foreach ($wanted as $entry) {
        $key = trim(is_array($entry) ? (string) ($entry['plugin'] ?? '') : (string) $entry);
        $settings = is_array($entry) ? (array) ($entry['settings'] ?? []) : [];
        // Official TRMNL catalog plugin, by its recipe number.
        if (is_array($entry) && isset($entry['trmnl'])) {
            $id = preg_replace('/\D/', '', (string) $entry['trmnl']);
            $r = $trmnlRecipes[$id] ?? [];
            $name = $r['name'] ?? "TRMNL plugin $id";
            try {
                $plugin = $importer->importFromUrl("https://trmnl.com/api/plugin_settings/$id/archive", $user, null, null, $r['icon_url'] ?? null, true);
                $plugin->offsetUnset('trmnlp_yaml');
                if ($settings) {
                    $plugin->configuration = array_merge((array) ($plugin->configuration ?? []), $settings);
                }
                $plugin->name = $name;
                $plugin->save();
                applyCss($plugin, $entry['css'] ?? '');
            } catch (Throwable $e) {
                $problems[] = "$name: couldn't install (".Str::limit($e->getMessage(), 150).')';
                say("fail  $name (install): ".Str::limit($e->getMessage(), 300));
                continue;
            }
            $render($plugin, $name, "trmnl:$id");
            continue;
        }
        if ($key === '') {
            continue;
        }
        $info = $catalog[$key] ?? null;
        if (! $info) {
            // Accept the plugin's display name too.
            foreach ($catalog as $k => $v) {
                if (strcasecmp($v['name'] ?? '', $key) === 0) {
                    $info = $v;
                    break;
                }
            }
        }
        if (! $info || empty($info['trmnlp']['zip_url'])) {
            $problems[] = "$key: not found in the catalog (check the spelling)";
            say("fail  $key (not in catalog)");
            continue;
        }
        $name = $info['name'] ?? $key;
        try {
            $plugin = $importer->importFromUrl(
                $info['trmnlp']['zip_url'],
                $user,
                $info['trmnlp']['zip_entry_path'] ?? null,
                $info['byos']['byos_laravel']['renderer'] ?? null,
                $info['logo_url'] ?? null,
                true,
            );
            // The importer attaches a temporary field that isn't a database column.
            $plugin->offsetUnset('trmnlp_yaml');
            if ($settings) {
                $plugin->configuration = array_merge((array) ($plugin->configuration ?? []), $settings);
                $plugin->save();
            }
            applyCss($plugin, is_array($entry) ? ($entry['css'] ?? '') : '');
        } catch (Throwable $e) {
            $problems[] = "$name: couldn't install (".Str::limit($e->getMessage(), 150).')';
            say("fail  $name (install): ".Str::limit($e->getMessage(), 300));
            continue;
        }
        $render($plugin, $name, $key);
    }
}

if (! $screens) {
    say('No screens rendered');
    exit(1);
}

// Which screen is up now: rotate by time slot, so each screen gets its turn.
$slot = intdiv(time(), $slotMinutes * 60) % count($screens);
$now = $screens[$slot];
// "Show now" from the screens page: pinned for one turn.
$pin = is_file("$here/now.json") ? (json_decode(file_get_contents("$here/now.json"), true) ?? []) : [];
if (! empty($pin['name']) && time() - (int) (($pin['at'] ?? 0) / 1000) < $slotMinutes * 60) {
    foreach ($screens as $sc) {
        if ($sc['name'] === $pin['name']) {
            $now = $sc;
            say('Pinned by "Show now": '.$sc['name']);
        }
    }
}
$display = [
    'status' => 0,
    'image_url' => "$baseUrl/screens/{$now['file']}",
    'filename' => pathinfo($now['file'], PATHINFO_FILENAME),
    'refresh_rate' => $slotMinutes * 60,
    'reset_firmware' => false,
    'update_firmware' => false,
    'firmware_url' => null,
    'special_function' => 'sleep',
];
file_put_contents("$outDir/api/display", json_encode($display, JSON_UNESCAPED_SLASHES));
file_put_contents("$outDir/screens.json", json_encode(array_map(fn ($x) => ['name' => $x['name'], 'file' => $x['file']], $screens), JSON_UNESCAPED_SLASHES));
file_put_contents("$outDir/api/display.json", json_encode($display, JSON_UNESCAPED_SLASHES));
file_put_contents("$outDir/api/setup", json_encode([
    'status' => 200,
    'api_key' => 'tickey-public',
    'friendly_id' => 'TICKEY',
    'image_url' => "$baseUrl/screens/{$now['file']}",
    'message' => 'Tickey cloud screens',
], JSON_UNESCAPED_SLASHES));

// Gallery page, with anything that went wrong listed at the top.
$e = fn ($s) => htmlspecialchars((string) $s);
$repo = getenv('GITHUB_REPOSITORY') ?: '';
function issueUrl(string $repo, string $title, string $body): string
{
    return 'https://github.com/'.$repo.'/issues/new?'.http_build_query(['title' => $title, 'body' => $body]);
}
$items = '';
foreach ($screens as $s) {
    $badge = ($s === $now ? ' <b>(on screen now)</b>' : '').(! empty($s['stale']) ? ' <i>(last good copy: its data source was down)</i>' : '');
    $rm = ($repo && $s['catalog']) ? ' · <a class="btn" href="add.html#remove='.rawurlencode($s['catalog']).'">Remove</a>' : '';
    $show = $repo ? ' · <button class="btn" data-show="'.$e($s['name']).'">Show now</button>' : '';
    $items .= '<figure><img src="screens/'.$e($s['file']).'" alt=""><figcaption>'.$e($s['name']).$badge.$show.$rm.'</figcaption></figure>';
}
$warn = '';
if ($problems) {
    $warn = '<div class="warn"><b>Needs attention:</b><ul>'.implode('', array_map(fn ($p) => '<li>'.$e($p).'</li>', $problems)).'</ul></div>';
}
$edit = $repo ? '<p><a class="btn primary" href="add.html">＋ Browse &amp; add plugins</a> &nbsp; <a href="https://github.com/'.$e($repo).'/edit/main/screens.yml">or edit the list by hand</a></p>' : '';
$html = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tickey screens</title>'
    .'<style>body{font:15px system-ui;margin:24px auto;max-width:840px;padding:0 16px;background:#f3f2ee;color:#1c1c1e}img{width:100%;border:1px solid #ccc;background:#fff;border-radius:8px}figure{margin:0 0 28px}figcaption{margin-top:6px}.btn{display:inline-block;padding:4px 12px;border:1px solid #1c1c1e;border-radius:999px;text-decoration:none;font-weight:600;font-size:14px}.primary{background:#1c1c1e;color:#fff!important;padding:8px 16px}button.btn{background:#fff;cursor:pointer;font:inherit;font-weight:600;font-size:14px}#toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#1c1c1e;color:#fff;padding:10px 18px;border-radius:999px;font-weight:600;opacity:0;transition:.2s;max-width:90vw}#toast.on{opacity:1}.warn{background:#fff3cd;border:1px solid #e6c65c;border-radius:10px;padding:10px 14px;margin:16px 0}a{color:inherit}</style>'
    .'<h1>Tickey screens</h1><p>Updated '.gmdate('Y-m-d H:i').' UTC · '.count($screens).' screens, '.$slotMinutes.' min each</p>'.$edit.$warn.$items
    .'<div id="toast"></div>'.strtr(file_get_contents("$here/show.js.tpl"), ['{{REPO}}' => $e($repo), '{{WORKER}}' => $e((string) getenv('WORKER_URL'))]);
file_put_contents("$outDir/index.html", $html);
touch("$outDir/.nojekyll");

// "Browse & add plugins" page: both catalogs, with Add buttons.
$installed = [];
foreach ($wanted as $w) {
    if (is_array($w) && isset($w['trmnl'])) {
        $installed[] = 'trmnl:'.preg_replace('/\D/', '', (string) $w['trmnl']);
    } else {
        $installed[] = strtolower(trim(is_array($w) ? (string) ($w['plugin'] ?? '') : (string) $w));
    }
}
$card = function (string $ref, string $name, string $desc, string $img, string $link, bool $have) use ($e) {
    $btn = $have ? '<span class="have">✓ Added</span>'
        : '<button class="btn" data-ref="'.$e($ref).'" data-name="'.$e($name).'">Add</button>';
    return '<div class="card" data-q="'.$e(strtolower($name.' '.$desc)).'">'
        .($img ? '<img loading="lazy" src="'.$e($img).'" alt="">' : '<div class="noimg"></div>')
        .'<div class="t">'.$e($name).'</div><div class="d">'.$e(Str::limit(strip_tags($desc), 110)).'</div>'
        .'<div class="a">'.$btn.($link ? ' <a class="more" href="'.$e($link).'" target="_blank">details</a>' : '').'</div></div>';
};
$official = '';
foreach ($trmnlRecipes as $id => $r) {
    $official .= $card('trmnl:'.$id, $r['name'] ?? "Plugin $id", (string) ($r['author_bio']['description'] ?? $r['description'] ?? ''),
        (string) ($r['screenshot_url'] ?? $r['icon_url'] ?? ''), (string) ($r['recipe_url'] ?? ''), in_array('trmnl:'.$id, $installed, true));
}
$community = '';
ksort($catalog);
foreach ($catalog as $key => $info) {
    if (! ($info['byos']['byos_laravel']['compatibility'] ?? false) || empty($info['trmnlp']['zip_url'])) {
        continue;
    }
    $name = $info['name'] ?? $key;
    $have = in_array(strtolower($key), $installed, true) || in_array(strtolower($name), $installed, true);
    $community .= $card((string) $key, $name, (string) ($info['author_bio']['description'] ?? ''),
        (string) ($info['screenshot_url'] ?? $info['logo_url'] ?? ''), (string) ($info['trmnlp']['repo'] ?? ''), $have);
}
$addHtml = file_get_contents("$here/add.html.tpl");
$addHtml = strtr($addHtml, [
    '{{REPO}}' => $e($repo),
    '{{OFFICIAL}}' => $official,
    '{{OFFICIAL_COUNT}}' => (string) count($trmnlRecipes),
    '{{COMMUNITY}}' => $community,
    '{{COMMUNITY_COUNT}}' => (string) substr_count($community, 'class="card"'),
]);
file_put_contents("$outDir/add.html", $addHtml);
say('Now showing: '.$now['name']);
