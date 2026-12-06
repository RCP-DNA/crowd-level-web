<?php
/**
 * Read-only AreaCam freshness monitor.
 *
 * Polls monitor-status.php, appends one JSONL observation per execution, and
 * records the first observed anomaly and its later recovery. It does not call
 * the database or refresh endpoint, and it never sends notifications.
 *
 * Examples:
 *   php monitor/freshness-monitor.php --url https://crowd.example.com/area-cameras/monitor-status.php --log-dir "$HOME/.monitoring/area-cam"
 *   php monitor/freshness-monitor.php --report 2026-09-12 --log-dir "$HOME/.monitoring/area-cam"
 */

declare(strict_types=1);

const AREA_CAM_MONITOR_SCHEMA_VERSION = 1;

function area_cam_monitor_usage(): string
{
    return "Usage:\n"
        . "  php monitor/freshness-monitor.php --url URL --log-dir DIRECTORY\n"
        . "  php monitor/freshness-monitor.php --report YYYY-MM-DD --log-dir DIRECTORY\n";
}

/** @return array{url:?string,log_dir:?string,report:?string} */
function area_cam_monitor_options(array $argv): array
{
    $options = ['url' => null, 'log_dir' => null, 'report' => null];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if (!array_key_exists($arg, ['--url' => true, '--log-dir' => true, '--report' => true]) || !isset($argv[$i + 1])) {
            throw new InvalidArgumentException('Invalid command-line option.');
        }
        $key = substr($arg, 2);
        $options[str_replace('-', '_', $key)] = $argv[++$i];
    }
    return $options;
}

function area_cam_monitor_jst_timestamp(int $unix): string
{
    return (new DateTimeImmutable('@' . $unix))
        ->setTimezone(new DateTimeZone('Asia/Tokyo'))
        ->format(DateTimeInterface::ATOM);
}

function area_cam_monitor_jst_date(int $unix): string
{
    return (new DateTimeImmutable('@' . $unix))
        ->setTimezone(new DateTimeZone('Asia/Tokyo'))
        ->format('Y-m-d');
}

function area_cam_monitor_require_log_dir(string $logDir): void
{
    if ($logDir === '' || str_contains($logDir, "\0")) {
        throw new InvalidArgumentException('A safe --log-dir is required.');
    }
    if (!is_dir($logDir) && !mkdir($logDir, 0700, true) && !is_dir($logDir)) {
        throw new RuntimeException('Unable to create the log directory.');
    }
    if (!is_writable($logDir)) {
        throw new RuntimeException('The log directory is not writable.');
    }
    @chmod($logDir, 0700);
}

/** @return array<string,mixed> */
function area_cam_monitor_read_state(string $logDir): array
{
    $path = $logDir . '/monitor-state.json';
    $raw = @file_get_contents($path);
    $state = $raw === false ? null : json_decode($raw, true);
    return is_array($state) ? $state : [];
}

/** @param array<string,mixed> $state */
function area_cam_monitor_write_state(string $logDir, array $state): void
{
    $path = $logDir . '/monitor-state.json';
    $tmp = $path . '.' . getmypid() . '.tmp';
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Unable to persist monitor state.');
    }
    @chmod($path, 0600);
}

/** @param array<string,mixed> $record */
function area_cam_monitor_append_record(string $logDir, int $checkedAtUnix, array $record): string
{
    $path = $logDir . '/area-cam-freshness-' . area_cam_monitor_jst_date($checkedAtUnix) . '.jsonl';
    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($path, $json . "\n", FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Unable to append the monitor log.');
    }
    @chmod($path, 0600);
    return $path;
}

/** @return resource */
function area_cam_monitor_acquire_lock(string $logDir)
{
    $lock = @fopen($logDir . '/.monitor.lock', 'c+');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        throw new RuntimeException('Unable to acquire the monitor lock.');
    }
    return $lock;
}

/** @return array{ok:bool,http_status:?int,payload:?array<string,mixed>,error:?string} */
function area_cam_monitor_fetch_status(string $url): array
{
    $parts = parse_url($url);
    if (!is_array($parts) || !in_array($parts['scheme'] ?? null, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
        return ['ok' => false, 'http_status' => null, 'payload' => null, 'error' => 'invalid_monitor_url'];
    }

    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'timeout' => 20,
        'ignore_errors' => true,
        'header' => "Accept: application/json\r\nUser-Agent: AreaCam-Freshness-Monitor/1\r\n",
    ]]);
    $raw = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $firstHeader = is_array($headers) && isset($headers[0]) ? $headers[0] : '';
    preg_match('/\s(\d{3})\s/', $firstHeader, $matches);
    $httpStatus = isset($matches[1]) ? (int) $matches[1] : null;
    if ($raw === false || $httpStatus === null || $httpStatus < 200 || $httpStatus >= 300) {
        return ['ok' => false, 'http_status' => $httpStatus, 'payload' => null, 'error' => 'endpoint_unavailable'];
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload) || !is_array($payload['time_display'] ?? null)) {
        return ['ok' => false, 'http_status' => $httpStatus, 'payload' => null, 'error' => 'invalid_status_payload'];
    }
    return ['ok' => true, 'http_status' => $httpStatus, 'payload' => $payload, 'error' => null];
}

/** @param array<string,mixed> $fetched @param array<string,mixed> $priorState @return array{record:array<string,mixed>,state:array<string,mixed>} */
function area_cam_monitor_build_observation(array $fetched, array $priorState, int $checkedAtUnix): array
{
    $checkedAt = area_cam_monitor_jst_timestamp($checkedAtUnix);
    $timeDisplay = is_array($fetched['payload']['time_display'] ?? null) ? $fetched['payload']['time_display'] : [];
    $displayState = $fetched['ok'] ? (string) ($timeDisplay['state'] ?? 'invalid') : 'endpoint_error';
    $healthy = $displayState === 'current';
    $incident = is_array($priorState['incident'] ?? null) ? $priorState['incident'] : null;
    $event = 'healthy';
    $durationSec = null;

    if (!$healthy && $incident === null) {
        $incident = ['started_at_unix' => $checkedAtUnix, 'started_at' => $checkedAt, 'initial_state' => $displayState];
        $event = 'incident_opened';
    } elseif (!$healthy) {
        $event = 'incident_continues';
    } elseif ($incident !== null) {
        $event = 'incident_recovered';
        $durationSec = max(0, $checkedAtUnix - (int) ($incident['started_at_unix'] ?? $checkedAtUnix));
    }

    $record = [
        'schema_version' => AREA_CAM_MONITOR_SCHEMA_VERSION,
        'checked_at' => $checkedAt,
        'checked_at_unix' => $checkedAtUnix,
        'event' => $event,
        'monitor_state' => $displayState,
        'http_status' => $fetched['http_status'] ?? null,
        'error' => $fetched['error'] ?? null,
        'display_label' => $timeDisplay['label'] ?? null,
        'source_data_time' => $timeDisplay['source'] ?? null,
        'source_age_sec' => $timeDisplay['age_sec'] ?? null,
        'site_server_now' => $timeDisplay['server_now'] ?? null,
        'site_server_timezone' => $timeDisplay['server_timezone'] ?? null,
        'data_timezone' => $timeDisplay['data_timezone'] ?? null,
        'incident_started_at' => $incident['started_at'] ?? null,
        'incident_duration_sec' => $durationSec,
    ];

    $nextState = ['schema_version' => AREA_CAM_MONITOR_SCHEMA_VERSION, 'last_check' => $record];
    if (!$healthy) {
        $nextState['incident'] = $incident;
    }
    return ['record' => $record, 'state' => $nextState];
}

/** @return array<string,mixed> */
function area_cam_monitor_daily_report(string $logDir, string $date): array
{
    $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    if ($dateObject === false || $dateObject->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('--report must be YYYY-MM-DD.');
    }
    $path = $logDir . '/area-cam-freshness-' . $date . '.jsonl';
    $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    $records = [];
    foreach ($lines as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $records[] = $row;
        }
    }
    $events = array_count_values(array_map(static fn(array $row): string => (string) ($row['event'] ?? 'unknown'), $records));
    $last = $records === [] ? null : $records[array_key_last($records)];
    $incidentEvents = [];
    foreach ($records as $row) {
        if (!in_array($row['event'] ?? null, ['incident_opened', 'incident_recovered'], true)) {
            continue;
        }
        $incidentEvents[] = [
            'event' => $row['event'],
            'observed_at' => $row['checked_at'] ?? null,
            'incident_started_at' => $row['incident_started_at'] ?? null,
            'duration_sec' => $row['incident_duration_sec'] ?? null,
            'monitor_state' => $row['monitor_state'] ?? null,
            'display_label' => $row['display_label'] ?? null,
            'source_data_time' => $row['source_data_time'] ?? null,
        ];
    }
    return [
        'date' => $date,
        'log_path' => $path,
        'checks' => count($records),
        'incidents_opened' => (int) ($events['incident_opened'] ?? 0),
        'incidents_recovered' => (int) ($events['incident_recovered'] ?? 0),
        'last_monitor_state' => $last['monitor_state'] ?? null,
        'last_checked_at' => $last['checked_at'] ?? null,
        'last_display_label' => $last['display_label'] ?? null,
        'last_incident_started_at' => $last['incident_started_at'] ?? null,
        'incident_events' => $incidentEvents,
    ];
}

function area_cam_monitor_main(array $argv): int
{
    try {
        $options = area_cam_monitor_options($argv);
        $logDir = (string) ($options['log_dir'] ?? '');
        area_cam_monitor_require_log_dir($logDir);
        $lock = area_cam_monitor_acquire_lock($logDir);
        try {
            if ($options['report'] !== null) {
                echo json_encode(area_cam_monitor_daily_report($logDir, (string) $options['report']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                return 0;
            }
            if ($options['url'] === null) {
                throw new InvalidArgumentException('--url is required unless --report is used.');
            }
            $checkedAtUnix = time();
            $fetched = area_cam_monitor_fetch_status((string) $options['url']);
            $result = area_cam_monitor_build_observation($fetched, area_cam_monitor_read_state($logDir), $checkedAtUnix);
            $logPath = area_cam_monitor_append_record($logDir, $checkedAtUnix, $result['record']);
            area_cam_monitor_write_state($logDir, $result['state']);
            echo json_encode($result['record'] + ['log_path' => $logPath], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            return $fetched['ok'] ? 0 : 2;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'AreaCam freshness monitor: ' . $e->getMessage() . "\n");
        return 1;
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(area_cam_monitor_main($argv));
}
