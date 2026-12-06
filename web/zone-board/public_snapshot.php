<?php
declare(strict_types=1);

require_once __DIR__ . '/snapshot.inc.php';

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

$kind = $_GET['kind'] ?? null;
if (!is_string($kind) || !in_array($kind, ['data', 'graph', 'image'], true)
    || !zone_board_prototype_is_open()) {
    http_response_code(404);
    exit;
}

try {
    if (!zone_board_snapshot_is_fresh()) {
        http_response_code(503);
        exit;
    }

    $paths = zone_board_paths();
    if ($kind === 'image') {
        $slot = filter_input(INPUT_GET, 'slot', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 3],
        ]);
        if ($slot === false || $slot === null) {
            http_response_code(404);
            exit;
        }
        $image = file_get_contents($paths['images'][$slot]);
        if ($image === false) {
            throw new RuntimeException('Snapshot image is unavailable.');
        }
        header('Content-Type: image/jpeg');
        echo $image;
        exit;
    }

    $source = file_get_contents($kind === 'data' ? $paths['data'] : $paths['graph']);
    if ($source === false) {
        throw new RuntimeException('Snapshot is unavailable.');
    }
    $decoded = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException('Snapshot is invalid.');
    }
    $public = $kind === 'data' ? zone_board_public_data(zone_board_validate_info($source)) : zone_board_public_graph($decoded);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($public, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    http_response_code(503);
}
