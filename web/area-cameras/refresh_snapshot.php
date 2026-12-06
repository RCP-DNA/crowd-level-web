<?php
/**
 * AreaCam スナップショット更新 API（方式B）
 * GET → 古ければ DB 更新し meta JSON を返す。新鮮ならスキップ。
 * ブラウザは毎分これを呼び、続けて runtime/area_data.json / 画像を読む。
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/snapshot.inc.php';

$result = area_cam_refresh_snapshot_if_stale();
$meta = $result['meta'] ?? area_cam_snapshot_meta_from_files();

echo json_encode([
    'ok' => (bool) ($result['ok'] ?? false) || area_cam_snapshot_files_ready(),
    'refreshed' => (bool) ($result['refreshed'] ?? false),
    'skipped' => (bool) ($result['skipped'] ?? false),
    'busy' => (bool) ($result['busy'] ?? false),
    'error' => $result['error'] ?? null,
    // Keep the existing meta.updated_at_unix consumer without exposing
    // internal filenames, per-file mtimes, or the snapshot implementation mode.
    'meta' => ['updated_at_unix' => (int) ($meta['updated_at_unix'] ?? 0)],
    'updated_at_unix' => (int) ($meta['updated_at_unix'] ?? 0),
    'ttl_sec' => AREA_CAM_SNAPSHOT_TTL_SEC,
    // JSONのDB時刻と同一PHP実行環境の現在時刻で判定済みの表示用コンテキスト。
    'time_display' => area_cam_data_time_display_context(),
], JSON_UNESCAPED_UNICODE);
