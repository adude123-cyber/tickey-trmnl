<?php
// Export the plugins in a LaraPaper device playlist to plugins.json (run on the Mac).
// Usage: php export.php /path/to/larapaper "A" > plugins.json
// Private details are stripped: auth headers are refused and coordinates are rounded (~1 km).

$root = $argv[1] ?? getenv('HOME').'/trmnl/larapaper';
$playlistName = $argv[2] ?? 'A';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$playlist = App\Models\Playlist::where('name', $playlistName)->first();
if (! $playlist) {
    fwrite(STDERR, "Playlist '$playlistName' not found\n");
    exit(1);
}

$keep = ['name', 'data_stale_minutes', 'data_strategy', 'polling_url', 'polling_verb', 'polling_body',
    'render_markup', 'render_markup_view', 'render_markup_half_horizontal', 'render_markup_half_vertical',
    'render_markup_quadrant', 'render_markup_shared', 'configuration_template', 'configuration',
    'markup_language', 'transform_code', 'transform_language', 'framework_version', 'dark_mode', 'no_bleed',
    'preferred_renderer', 'plugin_type', 'icon_url', 'author_name', 'flux_icon_name', 'trmnlp_id', 'alias',
    'detail_view_route', 'data_payload'];

$roundCoords = function ($value) use (&$roundCoords) {
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            if (is_string($k) && preg_match('/^(lat|latitude|lon|lng|longitude)$/i', $k) && is_numeric($v)) {
                $value[$k] = (string) round((float) $v, 2);
            } else {
                $value[$k] = $roundCoords($v);
            }
        }
    }
    return $value;
};

$out = [];
$skipped = [];
foreach ($playlist->items()->where('is_active', true)->orderBy('order')->with('plugin')->get() as $item) {
    $p = $item->plugin;
    if (! $p) {
        continue;
    }
    if (! empty($p->polling_header)) {
        $skipped[] = $p->name.' (uses private API headers)';
        continue;
    }
    $row = [];
    foreach ($keep as $col) {
        $row[$col] = $p->getAttribute($col);
    }
    // Static plugins keep their data; polled ones fetch fresh data in the cloud.
    if ($p->data_strategy === 'polling') {
        unset($row['data_payload']);
    }
    $row['configuration'] = $roundCoords($row['configuration']);
    $out[] = $row;
}

echo json_encode(['plugins' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
fwrite(STDERR, 'Exported '.count($out)." plugin(s)\n");
foreach ($skipped as $s) {
    fwrite(STDERR, "Skipped: $s\n");
}
