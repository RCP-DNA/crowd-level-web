<?php
declare(strict_types=1);

require_once __DIR__ . '/../monitor/freshness-monitor.php';

$failures = 0;
function monitor_assert(bool $condition, string $message): void
{
    global $failures;
    echo ($condition ? 'OK  ' : 'NG  ') . $message . "\n";
    if (!$condition) {
        $failures++;
    }
}

$now = 1789146000;
$current = [
    'ok' => true,
    'http_status' => 200,
    'error' => null,
    'payload' => ['time_display' => [
        'state' => 'current', 'label' => '9月12日（金） 02時00分現在', 'source' => '2026-09-12T02:00:00',
        'age_sec' => 0, 'server_now' => '2026-09-12T02:00:00+09:00', 'server_timezone' => 'Asia/Tokyo', 'data_timezone' => 'Asia/Tokyo',
    ]],
];
$stale = $current;
$stale['payload']['time_display']['state'] = 'stale';
$stale['payload']['time_display']['label'] = '9月11日（木） 23時59分時点';
$stale['payload']['time_display']['age_sec'] = 7260;

$first = area_cam_monitor_build_observation($stale, [], $now);
monitor_assert($first['record']['event'] === 'incident_opened', 'stale state opens an incident');
monitor_assert($first['record']['incident_started_at'] !== null, 'opened incident records its first observation time');

$continued = area_cam_monitor_build_observation($stale, $first['state'], $now + 300);
monitor_assert($continued['record']['event'] === 'incident_continues', 'later stale state continues the same incident');
monitor_assert($continued['record']['incident_started_at'] === $first['record']['incident_started_at'], 'continued incident retains the original start time');

$recovered = area_cam_monitor_build_observation($current, $continued['state'], $now + 600);
monitor_assert($recovered['record']['event'] === 'incident_recovered', 'current state closes the incident');
monitor_assert($recovered['record']['incident_duration_sec'] === 600, 'recovery records the observed incident duration');
monitor_assert(!array_key_exists('incident', $recovered['state']), 'recovered state clears the active incident');

$failedFetch = ['ok' => false, 'http_status' => null, 'payload' => null, 'error' => 'endpoint_unavailable'];
$failed = area_cam_monitor_build_observation($failedFetch, [], $now);
monitor_assert($failed['record']['monitor_state'] === 'endpoint_error', 'endpoint failure is recorded separately from stale data');

$tmp = sys_get_temp_dir() . '/area-cam-freshness-monitor-test-' . getmypid();
area_cam_monitor_require_log_dir($tmp);
area_cam_monitor_append_record($tmp, $now, $first['record']);
area_cam_monitor_append_record($tmp, $now + 600, $recovered['record']);
$report = area_cam_monitor_daily_report($tmp, area_cam_monitor_jst_date($now));
monitor_assert($report['checks'] === 2, 'daily report counts every logged observation');
monitor_assert($report['incidents_opened'] === 1 && $report['incidents_recovered'] === 1, 'daily report counts open and recovery events');
monitor_assert(count($report['incident_events']) === 2, 'daily report includes each opening and recovery observation');
monitor_assert($report['incident_events'][1]['duration_sec'] === 600, 'daily report includes the observed recovery duration');

$jstMidnight = (new DateTimeImmutable('2026-09-12 00:05:00', new DateTimeZone('Asia/Tokyo')))->getTimestamp();
monitor_assert(area_cam_monitor_jst_date($jstMidnight) === '2026-09-12', 'log date uses the JST calendar at midnight');
area_cam_monitor_append_record($tmp, $jstMidnight, $first['record']);
monitor_assert(is_file($tmp . '/area-cam-freshness-2026-09-12.jsonl'), '00:05 JST observation is written to the JST daily log');
array_map('unlink', glob($tmp . '/*') ?: []);
rmdir($tmp);

exit($failures === 0 ? 0 : 1);
