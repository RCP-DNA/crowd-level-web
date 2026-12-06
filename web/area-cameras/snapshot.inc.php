<?php
/**
 * AreaCam スナップショット更新（方式B）
 * - DB は最大でも約 SNAPSHOT_TTL 秒に1回
 * - 成果物: runtime/ 配下の area_data.json, image1.jpg, image2.jpg, grf_data.json, snapshot_meta.json
 * - 同時アクセスは flock で直列化（更新中の他リクエストは既存ファイルを使う）
 * - Docker では runtime/ を named volume にし、Mac と production server の UID 差を吸収する
 */

declare(strict_types=1);

const AREA_CAM_SNAPSHOT_TTL_SEC = 60;
const AREA_CAM_DATA_TIME_STALE_SEC = 180;
// get_congestion_info の既存JSONはISO形式だがUTCオフセットを含まない店舗（JST）時刻。
const AREA_CAM_DATA_TIMEZONE = 'Asia/Tokyo';
const AREA_CAM_FACILITY_ID = 101;

// --- グラフ履歴（index.php と同じ一時対処フラグ）---
const AREA_CAM_GRAPH_HISTORY_TEMP_ENABLED = true;
const AREA_CAM_GRAPH_HISTORY_STAGE_NUM = 135;
const AREA_CAM_GRAPH_HISTORY_RANGE_NORMAL = 21;
const AREA_CAM_GRAPH_HISTORY_OFFSET_TEMP = 365;
const AREA_CAM_GRAPH_HISTORY_RANGE_TEMP = 21;

/**
 * @return array{dir:string,data:string,img1:string,img2:string,grf:string,meta:string,lock:string}
 */
function area_cam_snapshot_paths(): array
{
    $dir = __DIR__ . '/runtime';
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create the prototype runtime directory.');
    }
    return [
        'dir' => $dir,
        'data' => $dir . '/area_data.json',
        'img1' => $dir . '/image1.jpg',
        'img2' => $dir . '/image2.jpg',
        'grf' => $dir . '/grf_data.json',
        'meta' => $dir . '/snapshot_meta.json',
        'lock' => $dir . '/.snapshot.lock',
    ];
}

function area_cam_build_graph_count_history_sql(
    int $facility_id,
    string $tag,
    int $stage_num,
    int $range_days,
    int $dow,
    ?int $offset_days = null
): string {
    $tag_sql = str_replace("'", "''", $tag);

    if ($offset_days === null) {
        return "select get_count_history({$facility_id}, '{$tag_sql}', 'hour', {$stage_num}::smallint, {$range_days},'dow={$dow}')";
    }

    $offset_days = (int) $offset_days;

    return "select CAST(array_to_json(array_agg(jsonb_build_array(p.x, p.y) ORDER BY p.x)) AS text) AS get_count_history
        from (
            select x, pc_normalize_stage(
                aggregate_by_type(
                    array_agg(num / coalesce(congestion_levels[array_length(congestion_levels, 1)], 2147483647)),
                    'wavg',
                    array_agg(monitoring_area)
                ),
                {$stage_num}::smallint
            ) y
            from pc_get_location_visiting_history(
                {$facility_id},
                'hour',
                tsrange((CURRENT_DATE - {$offset_days} - {$range_days})::date, (CURRENT_DATE - {$offset_days})::date),
                '{$tag_sql}',
                'dow={$dow}'
            ) h
            join locations o on o.store_id = {$facility_id} and o.location_name = h.location
            group by x
            order by x
        ) p";
}

/**
 * @return array{updated_at_unix:int,updated_at:string,files:array<string,int>}
 */
function area_cam_snapshot_meta_from_files(): array
{
    $p = area_cam_snapshot_paths();
    $times = [];
    foreach (['data', 'img1', 'img2', 'grf'] as $k) {
        $path = $p[$k];
        $times[$k] = is_file($path) ? (int) filemtime($path) : 0;
    }
    $updated = 0;
    if (is_file($p['meta'])) {
        $raw = @file_get_contents($p['meta']);
        $j = $raw !== false ? json_decode($raw, true) : null;
        if (is_array($j) && isset($j['updated_at_unix'])) {
            $updated = (int) $j['updated_at_unix'];
        }
    }
    if ($updated <= 0) {
        $updated = max($times);
    }
    return [
        'updated_at_unix' => $updated,
        'updated_at' => $updated > 0
            ? gmdate('c', $updated)
            : null,
        'files' => [
            'area_data.json' => $times['data'],
            'image1.jpg' => $times['img1'],
            'image2.jpg' => $times['img2'],
            'grf_data.json' => $times['grf'],
        ],
        'ttl_sec' => AREA_CAM_SNAPSHOT_TTL_SEC,
        'mode' => 'snapshot_b',
    ];
}

function area_cam_snapshot_is_fresh(?array $meta = null): bool
{
    $meta = $meta ?? area_cam_snapshot_meta_from_files();
    $updated = (int) ($meta['updated_at_unix'] ?? 0);
    if ($updated <= 0) {
        return false;
    }
    $p = area_cam_snapshot_paths();
    if (!is_file($p['data']) || !is_file($p['img1']) || !is_file($p['img2'])) {
        return false;
    }
    return (time() - $updated) < AREA_CAM_SNAPSHOT_TTL_SEC;
}

/**
 * JSON の時刻を厳密に解釈する。オフセットなしの既存JSONは店舗時刻（JST）。
 */
function area_cam_parse_snapshot_data_time($raw, DateTimeZone $dataTimezone): ?DateTimeImmutable
{
    if (!is_string($raw)) {
        return null;
    }

    $value = trim($raw);
    if ($value === '') {
        return null;
    }

    $hasOffset = (bool) preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/i', $value);
    $formats = $hasOffset
        ? ['Y-m-d\TH:i:s.uP', 'Y-m-d H:i:s.uP', 'Y-m-d\TH:i:sP', 'Y-m-d H:i:sP']
        : ['Y-m-d\TH:i:s.u', 'Y-m-d H:i:s.u', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s'];

    foreach ($formats as $format) {
        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value, $dataTimezone);
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed === false || (is_array($errors) && ((int) $errors['warning_count'] > 0 || (int) $errors['error_count'] > 0))) {
            continue;
        }
        return $parsed->setTimezone($dataTimezone);
    }

    return null;
}

/** PHP実行環境のdate.timezoneを使い、未設定時はPHPと同じUTCを明示する。 */
function area_cam_php_runtime_timezone(): DateTimeZone
{
    $timezone = trim((string) ini_get('date.timezone'));
    if ($timezone === '') {
        $timezone = 'UTC';
    }

    try {
        return new DateTimeZone($timezone);
    } catch (Throwable $e) {
        return new DateTimeZone('UTC');
    }
}

/** @return array{label:string,state:string,source:?string,server_now:string,server_timezone:string,data_timezone:string,age_sec:?int} */
function area_cam_data_time_display_context_from_records(array $records, ?DateTimeImmutable $serverNow = null): array
{
    $serverTimezone = area_cam_php_runtime_timezone();
    $dataTimezone = new DateTimeZone(AREA_CAM_DATA_TIMEZONE);
    $now = $serverNow === null
        ? new DateTimeImmutable('now', $serverTimezone)
        : $serverNow->setTimezone($serverTimezone);
    $latest = null;
    $latestRaw = null;

    foreach ($records as $record) {
        $raw = is_array($record) && array_key_exists('time', $record) ? $record['time'] : null;
        $parsed = area_cam_parse_snapshot_data_time($raw, $dataTimezone);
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
        return $base + [
            'label' => '日時未取得（時点）',
            'state' => 'invalid',
            'age_sec' => null,
        ];
    }

    $weekdays = ['日', '月', '火', '水', '木', '金', '土'];
    $label = (int) $latest->format('n') . '月' . (int) $latest->format('j') . '日（'
        . $weekdays[(int) $latest->format('w')] . '） ' . $latest->format('H時i分');
    $ageSec = $now->getTimestamp() - $latest->getTimestamp();
    if ($ageSec < 0) {
        return $base + [
            'label' => $label . '時点（将来時刻）',
            'state' => 'future',
            'age_sec' => $ageSec,
        ];
    }
    if ($ageSec >= AREA_CAM_DATA_TIME_STALE_SEC) {
        return $base + [
            'label' => $label . '時点',
            'state' => 'stale',
            'age_sec' => $ageSec,
        ];
    }

    return $base + [
        'label' => $label . '現在',
        'state' => 'current',
        'age_sec' => $ageSec,
    ];
}

/** @return array{label:string,state:string,source:?string,server_now:string,server_timezone:string,data_timezone:string,age_sec:?int} */
function area_cam_data_time_display_context(): array
{
    $paths = area_cam_snapshot_paths();
    $raw = @file_get_contents($paths['data']);
    $records = $raw === false ? null : json_decode($raw, true);

    return area_cam_data_time_display_context_from_records(is_array($records) ? $records : []);
}

/**
 * Returns the database configuration supplied by the process environment.
 *
 * Do not add a fallback credential here.  In Apache this can be supplied with
 * SetEnv, and Docker can pass the same variables through env_file.  Keeping
 * the values outside the document root prevents accidental source exposure.
 *
 * @return array{dsn:string,user:string,password:string}|null
 */
function area_cam_database_config(): ?array
{
    $dsn = getenv('CROWD_DB_DSN');
    $user = getenv('CROWD_DB_USER');
    $password = getenv('CROWD_DB_PASSWORD');

    if (!is_string($dsn) || $dsn === '' || !is_string($user) || $user === '' || !is_string($password) || $password === '') {
        return null;
    }

    return [
        'dsn' => $dsn,
        'user' => $user,
        'password' => $password,
    ];
}

/**
 * DB からスナップショットを取り直してファイルに書く。
 *
 * @return array{ok:bool, refreshed:bool, error:?string, meta:array}
 */
function area_cam_snapshot_fetch_and_write(): array
{
    $p = area_cam_snapshot_paths();
    $metaBase = area_cam_snapshot_meta_from_files();
    $dbConfig = area_cam_database_config();
    if ($dbConfig === null) {
        return [
            'ok' => false,
            'refreshed' => false,
            'error' => 'db_configuration_missing',
            'meta' => $metaBase,
        ];
    }

    try {
        $dbh = new PDO($dbConfig['dsn'], $dbConfig['user'], $dbConfig['password']);
        $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $sql_congestion = 'select info, encode(images[1], \'base64\') as image1, encode(images[2], \'base64\') as image2 from get_congestion_info(' . AREA_CAM_FACILITY_ID . ') as (info text, images bytea[])';
        $congestion = $dbh->query($sql_congestion);
        $value = null;
        if ($congestion) {
            foreach ($congestion as $row) {
                $value = $row;
            }
        }
        if ($value === null) {
            return [
                'ok' => false,
                'refreshed' => false,
                'error' => 'congestion_empty',
                'meta' => $metaBase,
            ];
        }

        $string_info = $value['info'] ?? $value['INFO'] ?? null;
        $string_jpg1 = $value['image1'] ?? $value['IMAGE1'] ?? null;
        $string_jpg2 = $value['image2'] ?? $value['IMAGE2'] ?? null;
        if ($string_info === null || $string_jpg1 === null || $string_jpg2 === null) {
            return [
                'ok' => false,
                'refreshed' => false,
                'error' => 'congestion_fields_missing',
                'meta' => $metaBase,
            ];
        }

        file_put_contents($p['data'], $string_info);
        file_put_contents($p['img1'], base64_decode((string) $string_jpg1, true) ?: '');
        file_put_contents($p['img2'], base64_decode((string) $string_jpg2, true) ?: '');

        $offset = AREA_CAM_GRAPH_HISTORY_TEMP_ENABLED ? AREA_CAM_GRAPH_HISTORY_OFFSET_TEMP : null;
        $range = AREA_CAM_GRAPH_HISTORY_TEMP_ENABLED ? AREA_CAM_GRAPH_HISTORY_RANGE_TEMP : AREA_CAM_GRAPH_HISTORY_RANGE_NORMAL;
        $arr_grf_cam1 = [];
        $arr_grf_cam2 = [];
        $arr_grf_sum = [];

        for ($i = 0; $i <= 6; $i++) {
            $sql1 = area_cam_build_graph_count_history_sql(
                AREA_CAM_FACILITY_ID,
                'cam-1',
                AREA_CAM_GRAPH_HISTORY_STAGE_NUM,
                $range,
                $i,
                $offset
            );
            $sql2 = area_cam_build_graph_count_history_sql(
                AREA_CAM_FACILITY_ID,
                'cam-2',
                AREA_CAM_GRAPH_HISTORY_STAGE_NUM,
                $range,
                $i,
                $offset
            );
            $grf1 = $dbh->query($sql1);
            $grf2 = $dbh->query($sql2);
            if ($grf1 === false || $grf2 === false) {
                return [
                    'ok' => false,
                    'refreshed' => false,
                    'error' => "graph_sql_failed_day_{$i}",
                    'meta' => $metaBase,
                ];
            }
            $row1 = $grf1->fetch(PDO::FETCH_ASSOC);
            $row2 = $grf2->fetch(PDO::FETCH_ASSOC);
            $arr_grf_cam1["w$i"] = $row1['get_count_history'] ?? $row1['GET_COUNT_HISTORY'] ?? '[]';
            $arr_grf_cam2["w$i"] = $row2['get_count_history'] ?? $row2['GET_COUNT_HISTORY'] ?? '[]';
        }

        for ($i = 0; $i <= 6; $i++) {
            $key = 'w' . $i;
            $data_cam1 = json_decode((string) $arr_grf_cam1[$key], true) ?: [];
            $data_cam2 = json_decode((string) $arr_grf_cam2[$key], true) ?: [];
            $sum_data = [];
            for ($j = 0; $j < 24; $j++) {
                $hour = str_pad((string) $j, 2, '0', STR_PAD_LEFT);
                $v1 = isset($data_cam1[$j][1]) ? $data_cam1[$j][1] : 0;
                $v2 = isset($data_cam2[$j][1]) ? $data_cam2[$j][1] : 0;
                $sum_data[] = [$hour, $v1 + $v2];
            }
            $arr_grf_sum[$key] = $sum_data;
        }

        file_put_contents($p['grf'], json_encode($arr_grf_sum, JSON_UNESCAPED_UNICODE));

        $now = time();
        $meta = [
            'updated_at_unix' => $now,
            'updated_at' => gmdate('c', $now),
            'files' => [
                'area_data.json' => (int) filemtime($p['data']),
                'image1.jpg' => (int) filemtime($p['img1']),
                'image2.jpg' => (int) filemtime($p['img2']),
                'grf_data.json' => (int) filemtime($p['grf']),
            ],
            'ttl_sec' => AREA_CAM_SNAPSHOT_TTL_SEC,
            'mode' => 'snapshot_b',
        ];
        file_put_contents($p['meta'], json_encode($meta, JSON_UNESCAPED_UNICODE));

        $dbh = null;

        return [
            'ok' => true,
            'refreshed' => true,
            'error' => null,
            'meta' => $meta,
        ];
    } catch (Throwable $e) {
        error_log('AreaCam snapshot refresh failed');
        return [
            'ok' => false,
            'refreshed' => false,
            'error' => 'database_refresh_failed',
            'meta' => $metaBase,
        ];
    }
}

/**
 * 古ければ更新。新鮮ならスキップ。ロックで同時実行を1本に。
 *
 * @return array{ok:bool, refreshed:bool, skipped:bool, error:?string, meta:array}
 */
function area_cam_refresh_snapshot_if_stale(): array
{
    $p = area_cam_snapshot_paths();
    $meta = area_cam_snapshot_meta_from_files();

    if (area_cam_snapshot_is_fresh($meta)) {
        return [
            'ok' => true,
            'refreshed' => false,
            'skipped' => true,
            'error' => null,
            'meta' => $meta,
        ];
    }

    $lockFp = @fopen($p['lock'], 'c+');
    if ($lockFp === false) {
        // ロックファイルが作れない場合は更新を試みる（フォールバック）
        $r = area_cam_snapshot_fetch_and_write();
        return [
            'ok' => $r['ok'],
            'refreshed' => $r['refreshed'],
            'skipped' => false,
            'error' => $r['error'],
            'meta' => $r['meta'],
        ];
    }

    // 非ブロッキング: 他が更新中なら既存スナップショットを返す
    if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
        fclose($lockFp);
        return [
            'ok' => true,
            'refreshed' => false,
            'skipped' => true,
            'error' => null,
            'meta' => area_cam_snapshot_meta_from_files(),
            'busy' => true,
        ];
    }

    try {
        // ロック取得後に再判定（他が先に更新済みの可能性）
        $meta = area_cam_snapshot_meta_from_files();
        if (area_cam_snapshot_is_fresh($meta)) {
            return [
                'ok' => true,
                'refreshed' => false,
                'skipped' => true,
                'error' => null,
                'meta' => $meta,
            ];
        }

        $r = area_cam_snapshot_fetch_and_write();
        return [
            'ok' => $r['ok'],
            'refreshed' => $r['refreshed'],
            'skipped' => false,
            'error' => $r['error'],
            'meta' => $r['meta'],
        ];
    } finally {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
}

function area_cam_snapshot_files_ready(): bool
{
    $p = area_cam_snapshot_paths();
    return is_file($p['data']) && is_file($p['img1']) && is_file($p['img2']);
}
