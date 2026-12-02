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
$slotMinutes = max(5, (int) ($screensCfg['minutes_per_screen'] ?? (getenv('SLOT_MINUTES') ?: 30)));

@mkdir("$outDir/api", 0777, true);
@mkdir("$outDir/screens", 0777, true);

$user = User::firstOrCreate(['email' => 'cloud@tickey.local'], ['name' => 'Tickey', 'password' => bcrypt(Str::random(32))]);
$model = DeviceModel::where('name', 'og_plus')->first() ?? DeviceModel::where('width', 800)->first();
$device = Device::firstOrCreate(['mac_address' => '00:00:00:00:00:01'], [
    'name' => 'Tickey cloud', 'friendly_id' => 'TICKEY', 'api_key' => Str::random(22), 'user_id' => $user->id,
    'default_refresh_interval' => $slotMinutes * 60, 'device_model_id' => $model?->id, 'width' => 800, 'height' => 480,
]);

$stamp = gmdate('YmdHi');
$screens = [];
$problems = [];

$render = function (Plugin $plugin, string $name) use (&$screens, &$problems, $device, $outDir, $stamp) {
    $n = count($screens) + count($problems);
    try {
        if ($plugin->data_strategy === 'polling' && $plugin->polling_url) {
            // Some data sources are slow to answer: retry before giving up.
            for ($try = 1; $try <= 3; $try++) {
                $plugin->updateDataPayload();
                $plugin->refresh();
                $payload = $plugin->data_payload;
                if (! empty($payload) && ! (is_array($payload) && isset($payload['error']) && count($payload) === 1)) {
                    break;
                }
                say("retry $name (no data, attempt $try)");
                sleep(3);
            }
            $payload = $plugin->data_payload;
            if (empty($payload) || (is_array($payload) && isset($payload['error']) && count($payload) === 1)) {
                $problems[] = "$name: its data source didn't answer";
                say("skip  $name (its data source didn't answer)");
                return;
            }
        }
        $markup = $plugin->render(device: $device);
        if (str_contains($markup, 'TRMNL_SKIP_DISPLAY')) {
            $problems[] = "$name: the plugin chose not to show anything (often missing settings)";
            say("skip  $name (plugin asked not to be shown). data: ".Str::limit((string) json_encode($plugin->data_payload), 300));
            return;
        }
        GenerateScreenJob::dispatchSync($device->id, $plugin->id, $markup, null);
        $plugin->refresh();
        $src = "images/generated/{$plugin->current_image}.png";
        if (! $plugin->current_image || ! Storage::disk('public')->exists($src)) {
            $problems[] = "$name: no image was produced";
            say("fail  $name (no image)");
            return;
        }
        $file = sprintf('%02d-%s-%s.png', $n, Str::slug($name) ?: 'screen', $stamp);
        copy(Storage::disk('public')->path($src), "$outDir/screens/$file");
        $screens[] = ['name' => $name, 'file' => $file];
        say("ok    $name -> $file");
    } catch (Throwable $e) {
        $problems[] = "$name: ".Str::limit($e->getMessage(), 200);
        say("fail  $name: ".Str::limit($e->getMessage(), 300));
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
if ($wanted) {
    $catalog = [];
    try {
        $catalog = Yaml::parse(Http::timeout(30)->get(config('app.catalog_url'))->throw()->body()) ?? [];
    } catch (Throwable $e) {
        say('Could not download the plugin catalog: '.$e->getMessage());
    }
    $importer = app(PluginImportService::class);
    foreach ($wanted as $entry) {
        $key = trim(is_array($entry) ? (string) ($entry['plugin'] ?? '') : (string) $entry);
        $settings = is_array($entry) ? (array) ($entry['settings'] ?? []) : [];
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
        } catch (Throwable $e) {
            $problems[] = "$name: couldn't install (".Str::limit($e->getMessage(), 150).')';
            say("fail  $name (install): ".Str::limit($e->getMessage(), 300));
            continue;
        }
        $render($plugin, $name);
    }
}

if (! $screens) {
    say('No screens rendered');
    exit(1);
}

// Which screen is up now: rotate by time slot, so each screen gets its turn.
$slot = intdiv(time(), $slotMinutes * 60) % count($screens);
$now = $screens[$slot];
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
$items = '';
foreach ($screens as $s) {
    $badge = $s === $now ? ' <b>(on screen now)</b>' : '';
    $items .= '<figure><img src="screens/'.$e($s['file']).'" alt=""><figcaption>'.$e($s['name']).$badge.'</figcaption></figure>';
}
$warn = '';
if ($problems) {
    $warn = '<div class="warn"><b>Needs attention:</b><ul>'.implode('', array_map(fn ($p) => '<li>'.$e($p).'</li>', $problems)).'</ul></div>';
}
$repo = getenv('GITHUB_REPOSITORY') ?: '';
$edit = $repo ? '<p><a href="https://github.com/'.$e($repo).'/edit/main/screens.yml">✏️ Add or remove screens</a> · <a href="https://bnussbau.github.io/trmnl-recipe-catalog/">Browse plugins</a></p>' : '';
$html = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tickey screens</title>'
    .'<style>body{font:15px system-ui;margin:24px auto;max-width:840px;padding:0 16px;background:#f3f2ee;color:#1c1c1e}img{width:100%;border:1px solid #ccc;background:#fff;border-radius:8px}figure{margin:0 0 28px}figcaption{margin-top:6px}.warn{background:#fff3cd;border:1px solid #e6c65c;border-radius:10px;padding:10px 14px;margin:16px 0}a{color:inherit}</style>'
    .'<h1>Tickey screens</h1><p>Updated '.gmdate('Y-m-d H:i').' UTC · '.count($screens).' screens, '.$slotMinutes.' min each</p>'.$edit.$warn.$items;
file_put_contents("$outDir/index.html", $html);
touch("$outDir/.nojekyll");
say('Now showing: '.$now['name']);
