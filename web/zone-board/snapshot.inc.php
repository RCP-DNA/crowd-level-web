<?php
declare(strict_types=1);

const ZONE_BOARD_FACILITY_ID = 100;
const ZONE_BOARD_SNAPSHOT_TTL_SEC = 60;
const ZONE_BOARD_DATA_TIME_STALE_SEC = 180;
const ZONE_BOARD_OPEN_HOUR = 10;
const ZONE_BOARD_CLOSE_HOUR = 22;
// `area_history.period` is a 30-minute aggregate bucket (00 and 30 minutes).
// Each row keeps the sum of source person counts and its sample_count; the
// individual source rows are intentionally not retained as history.
const ZONE_BOARD_HISTORY_BUCKET_MINUTES = 30;
// Display only: every bar uses the same graph-generation maximum as its
// denominator. The highest complete bar therefore reaches 70% of the fixed
// qualitative scale, preserving raw ratios without a fixed subtraction.
const ZONE_BOARD_GRAPH_PEAK_FILL_RATIO = 0.70;
const ZONE_BOARD_GRAPH_MAX_LEVEL = 2.0;
const ZONE_BOARD_ZONE_TYPES = ['run', 'weight', 'crct', 'str'];

function zone_board_paths(): array
{
    // Runtime contains raw person samples and must never be inside the web root.
    // Docker mounts a writable named volume here; other hosts may override it.
    $dir = getenv('ZONE_BOARD_PROTOTYPE_RUNTIME_DIR') ?: dirname(__DIR__, 2) . '/zone-board-prototype-runtime';
    $dir = rtrim($dir, '/');
    if ($dir === '' || !str_starts_with($dir, '/')) {
        throw new RuntimeException('Snapshot runtime must be an absolute directory outside the web root.');
    }
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create the snapshot runtime directory.');
    }
    $dir = (string) realpath($dir);
    $webRoot = (string) realpath(dirname(__DIR__));
    if ($dir === $webRoot || str_starts_with($dir, $webRoot . '/')) {
        throw new RuntimeException('Snapshot runtime must be outside the web root.');
    }
    return [
        'dir' => $dir,
        'data' => $dir . '/data.json',
        'graph' => $dir . '/grf_data.json',
        'meta' => $dir . '/snapshot_meta.json',
        'lock' => $dir . '/.snapshot.lock',
        'images' => [
            0 => $dir . '/image1.jpg',
            1 => $dir . '/image2.jpg',
            2 => $dir . '/image3.jpg',
            3 => $dir . '/image4.jpg',
        ],
    ];
}

/** Only fields needed by the browser may cross the public response boundary. */
function zone_board_public_data(array $rows): array
{
    return array_map(static fn (array $row): array => [
        'type' => (string) $row['type'],
        'level' => (int) $row['level'],
        'image_index' => (int) $row['image_index'],
    ], $rows);
}

function zone_board_public_graph(array $graph): array
{
    $public = ['scale' => zone_board_congestion_display_scale()];
    foreach (range(0, 6) as $weekday) {
        $rows = $graph['w' . $weekday] ?? null;
        if (!is_array($rows) || count($rows) !== ZONE_BOARD_CLOSE_HOUR - ZONE_BOARD_OPEN_HOUR) {
            throw new RuntimeException('The public graph is incomplete.');
        }
        foreach (array_values($rows) as $index => $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== 2
                || $row[0] !== ZONE_BOARD_OPEN_HOUR + $index
                || ($row[1] !== null && (!is_int($row[1]) && !is_float($row[1])))
                || ($row[1] !== null && (!is_finite((float) $row[1]) || $row[1] < 0 || $row[1] > ZONE_BOARD_GRAPH_MAX_LEVEL))) {
                throw new RuntimeException('The public graph contains an invalid display value.');
            }
        }
        $public['w' . $weekday] = array_values($rows);
    }
    return $public;
}

function zone_board_data_timezone(): DateTimeZone
{
    $name = getenv('ZONE_BOARD_DATA_TIMEZONE') ?: 'Asia/Tokyo';
    try {
        return new DateTimeZone($name);
    } catch (Throwable $e) {
        return new DateTimeZone('Asia/Tokyo');
    }
}

/** The opening schedule is a store rule, not a browser or DB-data timezone. */
function zone_board_business_timezone(): DateTimeZone
{
    return new DateTimeZone('Asia/Tokyo');
}

function zone_board_business_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', zone_board_business_timezone());
}

function zone_board_prototype_is_open(?DateTimeImmutable $now = null): bool
{
    $now = ($now ?? zone_board_business_now())->setTimezone(zone_board_business_timezone());
    $hour = (int) $now->format('G');
    return $hour >= ZONE_BOARD_OPEN_HOUR && $hour < ZONE_BOARD_CLOSE_HOUR;
}

/** @return array{label:string,state:string,server_now:string,server_timezone:string} */
function zone_board_closed_time_display_context(DateTimeImmutable $now): array
{
    $now = $now->setTimezone(zone_board_business_timezone());
    return [
        'label' => '営業時間外（10:00〜22:00）',
        'state' => 'closed',
        'server_now' => $now->format(DateTimeInterface::ATOM),
        'server_timezone' => $now->getTimezone()->getName(),
    ];
}

function zone_board_php_runtime_timezone(): DateTimeZone
{
    $name = trim((string) ini_get('date.timezone')) ?: 'UTC';
    try {
        return new DateTimeZone($name);
    } catch (Throwable $e) {
        return new DateTimeZone('UTC');
    }
}

function zone_board_parse_snapshot_data_time(mixed $raw, DateTimeZone $dataTimezone): ?DateTimeImmutable
{
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable(trim($raw), $dataTimezone))->setTimezone($dataTimezone);
    } catch (Throwable $e) {
        return null;
    }
}

/** @return array{label:string,state:string,source:?string,server_now:string,server_timezone:string,data_timezone:string,age_sec:?int} */
function zone_board_data_time_display_context_from_records(array $records, ?DateTimeImmutable $serverNow = null): array
{
    $serverTimezone = zone_board_php_runtime_timezone();
    $dataTimezone = zone_board_data_timezone();
    $now = $serverNow === null ? new DateTimeImmutable('now', $serverTimezone) : $serverNow->setTimezone($serverTimezone);
    $latest = null;
    $latestRaw = null;
    foreach ($records as $record) {
        $raw = is_array($record) && array_key_exists('time', $record) ? $record['time'] : null;
        $parsed = zone_board_parse_snapshot_data_time($raw, $dataTimezone);
        if ($parsed !== null && ($latest === null || $parsed > $latest)) {
            $latest = $parsed;
            $latestRaw = (string) $raw;
        }
    }

    $base = [
        'source' => $latestRaw,
        'server_now' => $now->format(DateTimeInterface::ATOM),
        'server_timezone' => $serverTimezone->getName(),
        'data_timezone' => $dataTimezone->getName(),
    ];
    if ($latest === null) {
        return $base + ['label' => '日時未取得（時点）', 'state' => 'invalid', 'age_sec' => null];
    }

    $weekdays = ['日', '月', '火', '水', '木', '金', '土'];
    $label = (int) $latest->format('n') . '月' . (int) $latest->format('j') . '日（'
        . $weekdays[(int) $latest->format('w')] . '） ' . $latest->format('H時i分');
    $ageSec = $now->getTimestamp() - $latest->getTimestamp();
    if ($ageSec < 0) {
        return $base + ['label' => $label . '時点（将来時刻）', 'state' => 'future', 'age_sec' => $ageSec];
    }
    if ($ageSec >= ZONE_BOARD_DATA_TIME_STALE_SEC) {
        return $base + ['label' => $label . '時点', 'state' => 'stale', 'age_sec' => $ageSec];
    }
    return $base + ['label' => $label . '現在', 'state' => 'current', 'age_sec' => $ageSec];
}

/** @return array{label:string,state:string,source:?string,server_now:string,server_timezone:string,data_timezone:string,age_sec:?int} */
function zone_board_data_time_display_context(): array
{
    $raw = @file_get_contents(zone_board_paths()['data']);
    try {
        $records = $raw === false ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $records = [];
    }
    return zone_board_data_time_display_context_from_records(is_array($records) ? $records : []);
}

function zone_board_db_config(): array
{
    $config = [
        'dsn' => getenv('CROWD_DB_DSN') ?: '',
        'user' => getenv('CROWD_DB_USER') ?: '',
        'password' => getenv('CROWD_DB_PASSWORD') ?: '',
    ];
    foreach ($config as $value) {
        if ($value === '') {
            throw new RuntimeException('CROWD_DB_DSN, CROWD_DB_USER, and CROWD_DB_PASSWORD must be configured.');
        }
    }
    return $config;
}

function zone_board_connect(): PDO
{
    $config = zone_board_db_config();
    $pdo = new PDO($config['dsn'], $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function zone_board_snapshot_meta(): array
{
    $path = zone_board_paths()['meta'];
    if (!is_file($path)) {
        return [];
    }
    try {
        $meta = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        return is_array($meta) ? $meta : [];
    } catch (Throwable $e) {
        return [];
    }
}

function zone_board_snapshot_files_ready(): bool
{
    $paths = zone_board_paths();
    foreach ([$paths['data'], $paths['graph'], $paths['meta']] as $path) {
        if (!is_file($path) || filesize($path) === 0) {
            return false;
        }
    }
    foreach ($paths['images'] as $path) {
        if (!is_file($path) || filesize($path) === 0) {
            return false;
        }
    }
    return true;
}

function zone_board_snapshot_is_fresh(?array $meta = null): bool
{
    $meta = $meta ?? zone_board_snapshot_meta();
    return zone_board_snapshot_files_ready()
        && isset($meta['updated_at_unix'])
        && is_int($meta['updated_at_unix'])
        && $meta['updated_at_unix'] >= time() - ZONE_BOARD_SNAPSHOT_TTL_SEC;
}

function zone_board_validate_info(string $raw): array
{
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data) || count($data) !== 4) {
        throw new RuntimeException('Current congestion JSON must contain exactly four zones.');
    }

    $byType = [];
    foreach ($data as $row) {
        if (!is_array($row) || !isset($row['time'], $row['type'], $row['level'], $row['image_index'])) {
            throw new RuntimeException('Current congestion JSON has a missing required field.');
        }
        $type = (string) $row['type'];
        if (!in_array($type, ZONE_BOARD_ZONE_TYPES, true) || isset($byType[$type])) {
            throw new RuntimeException('Current congestion JSON has an unknown or duplicate zone.');
        }
        if (!is_numeric($row['level']) || (int) $row['level'] < 0 || !is_numeric($row['image_index'])) {
            throw new RuntimeException('Current congestion JSON has an invalid level or image index.');
        }
        $imageIndex = (int) $row['image_index'];
        if ($imageIndex < 0 || $imageIndex > 3) {
            throw new RuntimeException('Current congestion JSON has an invalid image index.');
        }
        $observedAt = new DateTimeImmutable((string) $row['time'], zone_board_data_timezone());
        $byType[$type] = [
            'time' => $observedAt->format(DateTimeInterface::ATOM),
            'type' => $type,
            'level' => (int) $row['level'],
            'image_index' => $imageIndex,
        ];
    }
    foreach (ZONE_BOARD_ZONE_TYPES as $type) {
        if (!isset($byType[$type])) {
            throw new RuntimeException('Current congestion JSON is missing a required zone.');
        }
    }
    return array_values($byType);
}

function zone_board_completed_dates_by_weekday(DateTimeZone $timezone): array
{
    $result = [];
    $cursor = (new DateTimeImmutable('today', $timezone))->modify('-1 day');
    for ($weekday = 0; $weekday <= 6; $weekday++) {
        $dates = [];
        for ($date = $cursor; count($dates) < 4; $date = $date->modify('-1 day')) {
            if ((int) $date->format('w') === $weekday) {
                $dates[] = $date->format('Y-m-d');
            }
        }
        $result[$weekday] = $dates;
    }
    return $result;
}

function zone_board_graph_from_history_rows(array $rows, DateTimeZone $timezone, ?DateTimeImmutable $now = null): array
{
    $datesByWeekday = zone_board_completed_dates_by_weekday($timezone);
    $selectedDates = [];
    foreach ($datesByWeekday as $dates) {
        foreach ($dates as $date) {
            $selectedDates[$date] = true;
        }
    }
    $samples = [];
    foreach ($rows as $row) {
        if (!isset($row['observed_at'], $row['zone_type'], $row['person_count'], $row['sample_count'])) {
            continue;
        }
        $type = (string) $row['zone_type'];
        if (!in_array($type, ZONE_BOARD_ZONE_TYPES, true)
            || !is_numeric($row['person_count'])
            || !is_numeric($row['sample_count'])) {
            continue;
        }
        // PostgreSQL returns area_history.period without an offset.  It is a
        // store-local timestamp, so it must be parsed in the configured data
        // timezone before the business-hours filter is applied.
        $at = new DateTimeImmutable((string) $row['observed_at'], $timezone);
        $date = $at->format('Y-m-d');
        $hour = (int) $at->format('G');
        if (!isset($selectedDates[$date]) || $hour < ZONE_BOARD_OPEN_HOUR || $hour >= ZONE_BOARD_CLOSE_HOUR) {
            continue;
        }
        $period = $at->format('Y-m-d H:i');
        $samples[$date][$hour][$period][$type] = [
            // area_history.person_count is already the sum of every source
            // observation in this bucket.  Do not divide it by sample_count:
            // the graph intentionally compares cumulative occupancy.
            'person_count' => (float) $row['person_count'],
            'sample_count' => (int) $row['sample_count'],
        ];
    }

    $graph = [
        'schema_version' => 6,
        'metric' => 'global_peak_normalized_congestion',
        'metric_label' => '混雑傾向（4週）',
        'unit' => 'relative_level',
        'source_metric' => 'cumulative_person_samples',
        'source_unit' => 'person_samples',
        'aggregation' => 'sum(area_history.person_count)',
        'display_transform' => [
            'type' => 'global_peak_ratio',
            'global_peak_person_samples' => null,
            'peak_fill_ratio' => ZONE_BOARD_GRAPH_PEAK_FILL_RATIO,
            'max_level' => ZONE_BOARD_GRAPH_MAX_LEVEL,
        ],
        'source_weeks' => 4,
        'bucket_minutes' => ZONE_BOARD_HISTORY_BUCKET_MINUTES,
        'opening_hours' => [ZONE_BOARD_OPEN_HOUR, ZONE_BOARD_CLOSE_HOUR],
        'generated_at' => ($now ?? new DateTimeImmutable('now', $timezone))->format(DateTimeInterface::ATOM),
    ];

    for ($weekday = 0; $weekday <= 6; $weekday++) {
        $rawValues = [];
        $detail = [];
        foreach (range(ZONE_BOARD_OPEN_HOUR, ZONE_BOARD_CLOSE_HOUR - 1) as $hour) {
            $personSamples = 0.0;
            $coverage = 0;
            $sourceSamplesPerZone = 0;
            foreach ($datesByWeekday[$weekday] as $date) {
                foreach ($samples[$date][$hour] ?? [] as $byType) {
                    if (count($byType) !== count(ZONE_BOARD_ZONE_TYPES)
                        || array_diff(ZONE_BOARD_ZONE_TYPES, array_keys($byType)) !== []) {
                        continue;
                    }
                    $personSamples += array_sum(array_column($byType, 'person_count'));
                    // Every zone has one camera/area in the configured ZoneBoard
                    // facility.  The smallest count is the conservative
                    // number of synchronized source observations available
                    // for this complete four-zone bucket.
                    $sourceSamplesPerZone += min(array_column($byType, 'sample_count'));
                    $coverage++;
                }
            }
            $rawValue = $coverage === 0 ? null : round($personSamples, 1);
            $rawValues[] = [$hour, $rawValue];
            $detail[(string) $hour] = [
                'coverage' => $coverage,
                'expected' => count($datesByWeekday[$weekday]) * (60 / ZONE_BOARD_HISTORY_BUCKET_MINUTES),
                'source_samples_per_zone' => $sourceSamplesPerZone,
                'raw_person_samples' => $rawValue,
            ];
        }
        $graph['raw_w' . $weekday] = $rawValues;
        $graph['detail']['w' . $weekday] = $detail;
    }
    $globalPeak = 0.0;
    foreach (range(0, 6) as $weekday) {
        foreach ($graph['raw_w' . $weekday] as [, $rawValue]) {
            if ($rawValue !== null) {
                $globalPeak = max($globalPeak, (float) $rawValue);
            }
        }
    }
    $graph['display_transform']['global_peak_person_samples'] = $globalPeak;
    $graph['display_transform']['target_display_level'] = round(ZONE_BOARD_GRAPH_MAX_LEVEL * ZONE_BOARD_GRAPH_PEAK_FILL_RATIO, 2);
    foreach (range(0, 6) as $weekday) {
        $graph['w' . $weekday] = array_map(
            static fn (array $row): array => [$row[0], $row[1] === null ? null : zone_board_display_level((float) $row[1], $globalPeak)],
            $graph['raw_w' . $weekday]
        );
    }
    $graph['scale'] = zone_board_congestion_display_scale();
    return $graph;
}

function zone_board_display_level(float $personSamples, float $globalPeak): float
{
    if ($globalPeak <= 0.0) {
        return 0.0;
    }
    $targetLevel = ZONE_BOARD_GRAPH_MAX_LEVEL * ZONE_BOARD_GRAPH_PEAK_FILL_RATIO;
    return round(min(ZONE_BOARD_GRAPH_MAX_LEVEL, $personSamples / $globalPeak * $targetLevel), 2);
}

function zone_board_congestion_display_scale(): array
{
    return [
        'min' => 0,
        'max' => ZONE_BOARD_GRAPH_MAX_LEVEL,
        'step' => 1,
        'tick_labels' => [
            '0' => '余裕あり',
            '1' => '普通',
            '2' => '混雑',
        ],
    ];
}

/**
 * ZoneBoard stores 30-minute upstream aggregates. Each area_history.person_count
 * is the sum of source counts in the bucket, so summing it across periods,
 * zones, and completed weeks gives the exact cumulative person observations
 * retained by the upstream database. The display then maps every bar by the
 * same generation-wide peak, keeping the highest bar at 70% of the fixed
 * qualitative 0..2 scale without changing any raw value.
 */
function zone_board_graph_source_sql(): string
{
    return <<<'SQL'
SELECT h.period AS observed_at,
       c.group_tag AS zone_type,
       SUM(h.person_count) AS person_count,
       MAX(h.sample_count) AS sample_count
FROM area_history h
JOIN cameras c
  ON c.store_id = h.store_id AND c.camera_id = h.camera_id
WHERE h.store_id = :facility_id
  AND h.period >= :start_at
  AND h.period < :end_at
GROUP BY h.period, c.group_tag
ORDER BY h.period ASC, c.group_tag ASC
SQL;
}

function zone_board_build_graph(PDO $pdo): array
{
    $timezone = zone_board_data_timezone();
    $end = new DateTimeImmutable('today', $timezone);
    // Four completed occurrences of every weekday fit in the preceding 28 days.
    $start = $end->modify('-28 days');
    $statement = $pdo->prepare(zone_board_graph_source_sql());
    $statement->execute([
        ':facility_id' => ZONE_BOARD_FACILITY_ID,
        ':start_at' => $start->format('Y-m-d H:i:s'),
        ':end_at' => $end->format('Y-m-d H:i:s'),
    ]);
    return zone_board_graph_from_history_rows($statement->fetchAll(), $timezone);
}

function zone_board_write_json(string $path, array $value): void
{
    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($path, $encoded, LOCK_EX) === false) {
        throw new RuntimeException('Unable to write a snapshot artifact.');
    }
}

function zone_board_fetch_and_write(): array
{
    $pdo = zone_board_connect();
    $sql = "SELECT info, encode(images[1], 'base64') AS image1, encode(images[2], 'base64') AS image2, "
        . "encode(images[3], 'base64') AS image3, encode(images[4], 'base64') AS image4 "
        . "FROM get_congestion_info(" . ZONE_BOARD_FACILITY_ID . ") AS (info text, images bytea[])";
    $row = $pdo->query($sql)->fetch();
    if (!is_array($row) || !isset($row['info'])) {
        throw new RuntimeException('The current congestion function returned no snapshot.');
    }

    $info = zone_board_validate_info((string) $row['info']);
    $graph = zone_board_build_graph($pdo);

    $paths = zone_board_paths();
    zone_board_write_json($paths['data'], $info);
    zone_board_write_json($paths['graph'], $graph);
    foreach (range(1, 4) as $number) {
        $key = 'image' . $number;
        $bytes = isset($row[$key]) ? base64_decode((string) $row[$key], true) : false;
        if ($bytes === false || file_put_contents($paths['images'][$number - 1], $bytes, LOCK_EX) === false) {
            throw new RuntimeException('The current congestion function returned an invalid image.');
        }
    }
    $meta = [
        'updated_at_unix' => time(),
        'data_timezone' => zone_board_data_timezone()->getName(),
        'graph_source' => 'upstream_area_history_read_only',
        'graph_metric' => 'global_peak_normalized_congestion',
    ];
    zone_board_write_json($paths['meta'], $meta);
    return $meta;
}

function zone_board_refresh_if_stale(): array
{
    $meta = zone_board_snapshot_meta();
    if (zone_board_snapshot_is_fresh($meta)) {
        return ['ok' => true, 'skipped' => true, 'refreshed' => false, 'meta' => $meta];
    }

    $lock = fopen(zone_board_paths()['lock'], 'c');
    if ($lock === false) {
        return ['ok' => false, 'error' => 'lock_open_failed'];
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            // A stale snapshot must not be returned as a successful result. Give the
            // single writer a short bounded window to publish a complete generation.
            for ($attempt = 0; $attempt < 40; $attempt++) {
                usleep(50000);
                $meta = zone_board_snapshot_meta();
                if (zone_board_snapshot_is_fresh($meta)) {
                    return ['ok' => true, 'skipped' => true, 'refreshed' => false, 'meta' => $meta];
                }
            }
            return ['ok' => false, 'busy' => true, 'error' => 'refresh_busy'];
        }
        $meta = zone_board_snapshot_meta();
        if (zone_board_snapshot_is_fresh($meta)) {
            return ['ok' => true, 'skipped' => true, 'refreshed' => false, 'meta' => $meta];
        }
        $meta = zone_board_fetch_and_write();
        return ['ok' => true, 'skipped' => false, 'refreshed' => true, 'meta' => $meta];
    } catch (Throwable $e) {
        error_log('ZoneBoard snapshot refresh failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'refresh_failed'];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Keep the public screen and JSON refresh endpoint on the same server-side
 * opening-hours decision. The closed path returns before a snapshot or DB call.
 */
function zone_board_prototype_refresh_result(?DateTimeImmutable $now = null): array
{
    $now = ($now ?? zone_board_business_now())->setTimezone(zone_board_business_timezone());
    if (!zone_board_prototype_is_open($now)) {
        return [
            'ok' => true,
            'open' => false,
            'refreshed' => false,
            'skipped' => true,
            'busy' => false,
            'error' => null,
            'meta' => null,
            'time_display' => zone_board_closed_time_display_context($now),
        ];
    }

    $result = zone_board_refresh_if_stale();
    return [
        'ok' => (bool) ($result['ok'] ?? false),
        'open' => true,
        'refreshed' => (bool) ($result['refreshed'] ?? false),
        'skipped' => (bool) ($result['skipped'] ?? false),
        'busy' => (bool) ($result['busy'] ?? false),
        'error' => $result['error'] ?? null,
        'meta' => $result['meta'] ?? null,
        'time_display' => zone_board_data_time_display_context(),
    ];
}
