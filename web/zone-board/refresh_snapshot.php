<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/snapshot.inc.php';

$result = zone_board_prototype_refresh_result();
$ok = (bool) ($result['ok'] ?? false);
if (!$ok) {
    http_response_code(($result['busy'] ?? false) ? 503 : 500);
    if ($result['busy'] ?? false) {
        header('Retry-After: 1');
    }
}
echo json_encode([
    'ok' => $ok,
    'open' => (bool) ($result['open'] ?? false),
    // While open this is DB-originated JSON time; while closed it is a
    // server-side opening-hours label and does not read snapshot data.
    'time_display' => ['label' => (string) (($result['time_display']['label'] ?? '') ?: '日時未取得（時点）')],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
