<?php
// Render every plugin in plugins.json with LaraPaper and write a static TRMNL API site.
// Usage: php render.php /path/to/larapaper plugins.json out_dir base_url
//
// The site works with TRMNL firmware pointed at base_url:
//   GET {base}/api/setup    -> static pairing reply
//   GET {base}/api/display  -> the screen for this time slot (rotates through the plugins)

[$_, $root, $pluginsFile, $outDir, $baseUrl] = $argv + [null, null, 'plugins.json', 'site', ''];
$baseUrl = rtrim($baseUrl, '/');
$slotMinutes = (int) (getenv('SLOT_MINUTES') ?: 30);

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\GenerateScreenJob;
use App\Models\Device;
use App\Models\DeviceModel;
use App\Models\Plugin;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$defs = json_decode(file_get_contents($pluginsFile), true)['plugins'] ?? [];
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
foreach ($defs as $i => $def) {
    $name = $def['name'] ?? "plugin $i";
    try {
        $plugin = Plugin::create(array_merge($def, ['user_id' => $user->id, 'uuid' => (string) Str::uuid()]));
        if (($def['data_strategy'] ?? null) === 'polling') {
            // Some data sources are slow to answer: retry before giving up.
            for ($try = 1; $try <= 3; $try++) {
                $plugin->updateDataPayload();
                $plugin->refresh();
                if (! empty($plugin->data_payload)) {
                    break;
                }
                fwrite(STDERR, "retry $name (no data, attempt $try)\n");
                sleep(3);
            }
            if (empty($plugin->data_payload)) {
                fwrite(STDERR, "skip  $name (its data source didn't answer)\n");
                continue;
            }
        }
        $markup = $plugin->render(device: $device);
        if (str_contains($markup, 'TRMNL_SKIP_DISPLAY')) {
            $payload = json_encode($plugin->data_payload);
            fwrite(STDERR, "skip  $name (plugin asked not to be shown). data: ".Str::limit((string) $payload, 400)."\n");
            continue;
        }
        GenerateScreenJob::dispatchSync($device->id, $plugin->id, $markup, null);
        $plugin->refresh();
        $src = "images/generated/{$plugin->current_image}.png";
        if (! $plugin->current_image || ! Storage::disk('public')->exists($src)) {
            fwrite(STDERR, "fail  $name (no image)\n");
            continue;
        }
        $file = sprintf('%02d-%s-%s.png', $i, Str::slug($name), $stamp);
        copy(Storage::disk('public')->path($src), "$outDir/screens/$file");
        $screens[] = ['name' => $name, 'file' => $file];
        fwrite(STDERR, "ok    $name -> $file\n");
    } catch (Throwable $e) {
        fwrite(STDERR, "fail  $name: ".Str::limit($e->getMessage(), 300)."\n");
    }
}

if (! $screens) {
    fwrite(STDERR, "No screens rendered\n");
    exit(1);
}

// Which screen is up now: rotate by time slot, so each plugin gets its turn.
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
$setup = [
    'status' => 200,
    'api_key' => 'tickey-public',
    'friendly_id' => 'TICKEY',
    'image_url' => "$baseUrl/screens/{$now['file']}",
    'message' => 'Tickey cloud screens',
];
file_put_contents("$outDir/api/setup", json_encode($setup, JSON_UNESCAPED_SLASHES));

// A small gallery page.
$items = '';
foreach ($screens as $s) {
    $items .= '<figure><img src="screens/'.htmlspecialchars($s['file']).'" alt=""><figcaption>'.htmlspecialchars($s['name']).'</figcaption></figure>';
}
$html = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tickey screens</title>'
    .'<style>body{font:15px system-ui;margin:24px;background:#f3f2ee;color:#1c1c1e}img{width:100%;max-width:800px;border:1px solid #ccc;background:#fff}figure{margin:0 0 24px}</style>'
    .'<h1>Tickey screens</h1><p>Updated '.gmdate('Y-m-d H:i').' UTC · now showing: '.htmlspecialchars($now['name']).'</p>'.$items;
file_put_contents("$outDir/index.html", $html);
touch("$outDir/.nojekyll");
fwrite(STDERR, 'Now showing: '.$now['name']."\n");
