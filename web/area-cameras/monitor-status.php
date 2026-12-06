<?php
/**
 * AreaCam freshness monitor status endpoint.
 *
 * This intentionally does not call area_cam_refresh_snapshot_if_stale(): a
 * monitoring request must observe the displayed-data state without causing a
 * refresh that could conceal the condition being watched.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/snapshot.inc.php';

$meta = area_cam_snapshot_meta_from_files();
$timeDisplay = area_cam_data_time_display_context();

echo json_encode([
    'schema_version' => 1,
    'checked_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
    'time_display' => $timeDisplay,
    'snapshot' => [
        'updated_at' => $meta['updated_at'] ?? null,
        'updated_at_unix' => (int) ($meta['updated_at_unix'] ?? 0),
        'ttl_sec' => (int) ($meta['ttl_sec'] ?? 0),
        'mode' => $meta['mode'] ?? null,
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
