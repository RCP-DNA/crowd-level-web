<?php
/**
 * AreaCam prototype entry point.
 *
 * Entry point for the multi-camera area view.
 * Snapshot runtime files are written to ./runtime/ and the DB settings come from
 * CROWD_DB_* process environment variables.
 */

declare(strict_types=1);

require_once __DIR__ . '/snapshot.inc.php';

$snapshot = area_cam_refresh_snapshot_if_stale();
if (!area_cam_snapshot_files_ready()) {
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code(503);
    $error = $snapshot['error'] ?? 'snapshot_missing';
    echo "AreaCam prototype snapshot unavailable: {$error}\n";
    echo "Configure CROWD_DB_* or provide a prototype snapshot.\n";
    exit;
}

$meta = $snapshot['meta'] ?? area_cam_snapshot_meta_from_files();
$bust = (int) ($meta['updated_at_unix'] ?? time());
$areaCamTimeDisplay = area_cam_data_time_display_context();

include __DIR__ . '/ui.php';
