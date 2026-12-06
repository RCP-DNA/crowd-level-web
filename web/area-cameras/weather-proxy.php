<?php
/**
 * AreaCam weather proxy — JMA AMeDAS (current) + JMA forecast (widget UI payload).
 *
 * Primary: the nearest JMA AMeDAS station (configurable)
 * Forecast: JMA forecast area + temperature point (configurable)
 * Fallback: NOAA AWC METAR (configurable ICAO station) if AMeDAS fails
 *
 * All location settings come from environment variables (see .env.example).
 * Defaults point at central Tokyo as a neutral example.
 */

declare(strict_types=1);

require_once __DIR__ . '/weather-cache.inc.php';

header('Content-Type: application/json; charset=utf-8');
// ブラウザが古い JSON を掴んだままウィジェットが「取得中」で止まるのを防ぐ
header('Cache-Control: private, max-age=60, must-revalidate');
header('Pragma: no-cache');

function weather_env(string $name, string $default): string
{
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
}

define('AMEDAS_STATION_ID', weather_env('CROWD_WEATHER_AMEDAS_STATION_ID', '44132'));
define('AMEDAS_STATION_NAME', weather_env('CROWD_WEATHER_AMEDAS_STATION_NAME', '東京'));
define('FORECAST_OFFICE', weather_env('CROWD_WEATHER_FORECAST_OFFICE', '130000'));
define('FORECAST_AREA_CODE', weather_env('CROWD_WEATHER_FORECAST_AREA_CODE', '130010'));
define('FORECAST_AREA_NAME', weather_env('CROWD_WEATHER_FORECAST_AREA_NAME', '東京地方'));
define('TEMP_AREA_CODE', weather_env('CROWD_WEATHER_TEMP_AREA_CODE', '44132'));
define('PLACE_LABEL', weather_env('CROWD_WEATHER_PLACE_LABEL', '東京都心付近'));
define('PLACE_TITLE', weather_env('CROWD_WEATHER_PLACE_TITLE', '東京都千代田区'));
define('METAR_STATION_ID', weather_env('CROWD_WEATHER_METAR_STATION', 'RJTT'));

$userAgent = 'crowd-level-web-weather-proxy/0.1 (+https://github.com/RCP-DNA/crowd-level-web)';
$weatherCachePath = area_cam_weather_cache_path();
$cachedWeather = area_cam_weather_cache_read($weatherCachePath, 60);
if ($cachedWeather !== null) {
    echo $cachedWeather;
    exit;
}

$weatherLock = @fopen($weatherCachePath . '.lock', 'c+');
if ($weatherLock === false || !flock($weatherLock, LOCK_EX | LOCK_NB)) {
    $cachedWeather = area_cam_weather_cache_read($weatherCachePath, 120);
    if ($cachedWeather !== null) {
        echo $cachedWeather;
    } else {
        http_response_code(503);
        echo json_encode(['error' => 'weather_refresh_busy'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// Another request may have filled the cache while this request acquired the lock.
$cachedWeather = area_cam_weather_cache_read($weatherCachePath, 60);
if ($cachedWeather !== null) {
    echo $cachedWeather;
    exit;
}

/**
 * @return array{body:?string, http_code:int}
 */
function http_get(string $url, string $userAgent, int $timeout = 12): array
{
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "Accept: application/json, text/plain, */*\r\nUser-Agent: {$userAgent}\r\n",
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $code = (int) $m[1];
    }
    if ($raw === false) {
        return ['body' => null, 'http_code' => $code];
    }
    return ['body' => $raw, 'http_code' => $code > 0 ? $code : 200];
}

function http_get_json(string $url, string $userAgent): ?array
{
    $res = http_get($url, $userAgent);
    if ($res['body'] === null || $res['http_code'] >= 400) {
        return null;
    }
    $data = json_decode($res['body'], true);
    return is_array($data) ? $data : null;
}

function http_get_text(string $url, string $userAgent): ?string
{
    $res = http_get($url, $userAgent);
    if ($res['body'] === null || $res['http_code'] >= 400) {
        return null;
    }
    $text = trim($res['body']);
    return $text !== '' ? $text : null;
}

/** AMeDAS fields are [value, qualityFlag]. */
/** @return mixed */
function amedas_val(?array $field)
{
    if ($field === null || !array_key_exists(0, $field)) {
        return null;
    }
    return $field[0];
}

function sky_from_amedas(array $row): string
{
    $precip10 = amedas_val($row['precipitation10m'] ?? null);
    $precip1h = amedas_val($row['precipitation1h'] ?? null);
    $p10 = is_numeric($precip10) ? (float) $precip10 : 0.0;
    $p1h = is_numeric($precip1h) ? (float) $precip1h : 0.0;
    if ($p10 > 0 || $p1h > 0) {
        return $p1h >= 5.0 ? '強い雨' : '雨';
    }

    $vis = amedas_val($row['visibility'] ?? null);
    if (is_numeric($vis) && (float) $vis < 1000) {
        return '霧';
    }

    $sun1h = amedas_val($row['sun1h'] ?? null);
    if (is_numeric($sun1h)) {
        $s = (float) $sun1h;
        if ($s >= 0.7) {
            return '晴れ';
        }
        if ($s >= 0.35) {
            return 'やや曇り';
        }
        if ($s >= 0.1) {
            return 'くもり';
        }
        return 'くもり';
    }

    return '晴れ';
}

function normalize_weather_text(string $s): string
{
    $s = str_replace(["\u{3000}", '　'], ' ', $s);
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s);
}

/**
 * ウィジェット見出し用の短い天気ラベル。
 * 気象庁の「晴れ 夜のはじめ頃 くもり …」全文を .wx-sky-text に載せると
 * 1行横長で flex が潰れ、地名が縦積みになるため要約する。
 */
function short_sky_label(string $s): string
{
    $s = normalize_weather_text($s);
    if ($s === '') {
        return '';
    }
    // 先頭の定型天気語（時々・一時・のち 付き）を優先
    if (preg_match('/^(快晴|晴れ|くもり|曇り|雨|雪|霧|雷雨)(?:時々|一時|のち)?(?:快晴|晴れ|くもり|曇り|雨|雪|霧)?/u', $s, $m)) {
        return $m[0];
    }
    // スペース区切りなら先頭トークンのみ（長文予報の防御）
    $parts = preg_split('/\s+/u', $s, 2);
    $head = is_array($parts) && isset($parts[0]) ? (string) $parts[0] : $s;
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($head, 'UTF-8') > 8) {
            return mb_substr($head, 0, 8, 'UTF-8');
        }
        return $head;
    }
    return strlen($head) > 24 ? substr($head, 0, 24) : $head;
}

/**
 * 気象庁 weatherCode → 短い日本語ラベル（表示用）。
 */
function short_label_from_weather_code(?string $code): ?string
{
    if ($code === null || $code === '') {
        return null;
    }
    $n = (int) $code;
    if ($n === 100) {
        return '晴れ';
    }
    if ($n >= 101 && $n <= 104) {
        return '晴れ時々くもり';
    }
    if ($n >= 110 && $n < 200) {
        return '晴れ';
    }
    if ($n >= 200 && $n < 300) {
        if (in_array($n, [202, 203, 204, 205, 206, 207, 208, 212, 213, 214, 215], true)) {
            return '雨';
        }
        if (in_array($n, [201, 211], true)) {
            return 'くもり時々晴れ';
        }
        return 'くもり';
    }
    if ($n >= 300 && $n < 400) {
        return '雨';
    }
    if ($n >= 400 && $n < 500) {
        return '雪';
    }
    return null;
}

/**
 * JMA weatherCode → widget icon key.
 * @see https://www.jma.go.jp/bosai/forecast/
 */
function icon_from_weather_code(?string $code): string
{
    if ($code === null || $code === '') {
        return 'unknown';
    }
    $n = (int) $code;
    if ($n === 100) {
        return 'sunny';
    }
    if ($n >= 101 && $n <= 104) {
        return 'partly_cloudy';
    }
    if ($n >= 110 && $n < 200) {
        return 'partly_cloudy';
    }
    if ($n >= 200 && $n < 300) {
        // 200s cloudy / rain mixed
        if (in_array($n, [202, 203, 204, 205, 206, 207, 208, 212, 213, 214, 215], true)) {
            return 'rain';
        }
        return 'cloudy';
    }
    if ($n >= 300 && $n < 400) {
        return 'rain';
    }
    if ($n >= 400 && $n < 500) {
        return 'snow';
    }
    return 'cloudy';
}

function icon_from_sky_ja(string $sky): string
{
    // PHP 7.4 互換（str_contains は 8.0+）
    if (strpos($sky, '雪') !== false) {
        return 'snow';
    }
    if (strpos($sky, '雨') !== false || strpos($sky, '雷') !== false) {
        return 'rain';
    }
    if (strpos($sky, '霧') !== false) {
        return 'fog';
    }
    if (strpos($sky, 'やや曇') !== false || strpos($sky, '時々') !== false) {
        return 'partly_cloudy';
    }
    if (strpos($sky, '曇') !== false || strpos($sky, 'くもり') !== false) {
        return 'cloudy';
    }
    if (strpos($sky, '晴') !== false) {
        return 'sunny';
    }
    return 'unknown';
}

/**
 * 気象庁短期予報の「降水確率」時間帯（公式・通常6時間刻み）だけを返す。
 * ※1時間ごとの気温は気象庁この API に無いため、アプリ側での推定は行わない。
 *
 * @param list<array{time:string,pop:?int}> $popSlots
 * @param list<array{valid_from:?string,icon?:string,weather_code?:?string}> $periods
 * @return list<array{label:string,pop:?int,icon:string,value_label:string,source:string}>
 */
function build_official_pop_slots(array $popSlots, array $periods, string $fallbackIcon): array
{
    $tz = new DateTimeZone('Asia/Tokyo');
    $now = new DateTimeImmutable('now', $tz);
    // 枠の開始日の曜日（0=日 … 6=土）— 明日側の枠も見た目で区別できる
    $wd = ['日', '月', '火', '水', '木', '金', '土'];
    $out = [];
    foreach ($popSlots as $ps) {
        $time = (string) ($ps['time'] ?? '');
        if ($time === '') {
            continue;
        }
        try {
            $pt = (new DateTimeImmutable($time))->setTimezone($tz);
        } catch (Exception $e) {
            continue;
        }
        // 終了済みの枠はスキップ（進行中・これからを最大6枠）
        $end = $pt->modify('+6 hours');
        if ($end < $now) {
            continue;
        }
        $h0 = (int) $pt->format('G');
        $h1 = ($h0 + 6) % 24;
        $dow = $wd[(int) $pt->format('w')];
        // 例: 「水 12-18時」「木 0-6時」— 今日/明日を曜日で判別
        $label = sprintf('%s %d-%d時', $dow, $h0, $h1 === 0 ? 24 : $h1);
        $pop = $ps['pop'];

        // 各6時間枠は、その開始時刻以前で最も新しい気象庁の日別予報コードを使う。
        // 当日のアイコンを翌日以降へ流用すると、降水確率0%でも雨アイコンになるため。
        $icon = $fallbackIcon;
        $matchedPeriodAt = null;
        foreach ($periods as $period) {
            $validFrom = (string) ($period['valid_from'] ?? '');
            if ($validFrom === '') {
                continue;
            }
            try {
                $periodAt = (new DateTimeImmutable($validFrom))->setTimezone($tz);
            } catch (Exception $e) {
                continue;
            }
            if ($periodAt > $pt || ($matchedPeriodAt !== null && $periodAt <= $matchedPeriodAt)) {
                continue;
            }
            $periodIcon = (string) ($period['icon'] ?? '');
            if ($periodIcon === '') {
                $periodIcon = icon_from_weather_code(isset($period['weather_code']) ? (string) $period['weather_code'] : null);
            }
            if ($periodIcon !== '' && $periodIcon !== 'unknown') {
                $icon = $periodIcon;
            }
            $matchedPeriodAt = $periodAt;
        }
        if ($pop !== null && $pop >= 50) {
            $icon = 'rain';
        } elseif ($pop !== null && $pop >= 30 && ($icon === 'sunny' || $icon === 'partly_cloudy')) {
            $icon = 'partly_cloudy';
        }
        $out[] = [
            'label' => $label,
            'hour' => $label, // 互換
            'weekday' => $dow,
            'weekday_num' => (int) $pt->format('w'),
            'date' => $pt->format('Y-m-d'),
            'pop' => $pop,
            'temp_c' => null, // 推定気温は出さない
            'icon' => $icon,
            'value_label' => $pop === null ? '—' : ($pop . '%'),
            'source' => 'jma-forecast-pop',
        ];
        if (count($out) >= 6) {
            break;
        }
    }
    return $out;
}

/**
 * 気象庁 temps 配列をスロット時刻ごとに分解（公式値のみ）。
 *
 * @param list<string|int|float> $temps
 * @param list<string> $tTimes
 * @return array{today_max:?float,today_min:?float,tomorrow_max:?float,tomorrow_min:?float}
 */
function parse_official_temps(array $temps, array $tTimes): array
{
    $tz = new DateTimeZone('Asia/Tokyo');
    $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $tomorrow = (new DateTimeImmutable('now', $tz))->modify('+1 day')->format('Y-m-d');
    $result = [
        'today_max' => null,
        'today_min' => null,
        'tomorrow_max' => null,
        'tomorrow_min' => null,
    ];
    foreach ($temps as $i => $tv) {
        if ($tv === '' || $tv === null || !is_numeric($tv)) {
            continue;
        }
        $val = (float) $tv;
        $td = $tTimes[$i] ?? '';
        try {
            $dt = (new DateTimeImmutable($td))->setTimezone($tz);
        } catch (Exception $e) {
            continue;
        }
        $day = $dt->format('Y-m-d');
        $hour = (int) $dt->format('G');
        // 慣例: 09時枠＝その日の最高、00時枠＝その日の最低
        if ($hour === 9) {
            if ($day === $today) {
                $result['today_max'] = $val;
            } elseif ($day === $tomorrow) {
                $result['tomorrow_max'] = $val;
            }
        } elseif ($hour === 0) {
            if ($day === $today) {
                $result['today_min'] = $val;
            } elseif ($day === $tomorrow) {
                $result['tomorrow_min'] = $val;
            }
        }
    }
    return $result;
}

/**
 * @return array{current:?array, forecast:?array, error:?string}
 */
function fetch_jma_weather(string $userAgent): array
{
    $latestRaw = http_get_text(
        'https://www.jma.go.jp/bosai/amedas/data/latest_time.txt',
        $userAgent
    );
    if ($latestRaw === null) {
        return ['current' => null, 'forecast' => null, 'error' => 'amedas_latest_time_failed'];
    }

    try {
        $latestDt = new DateTimeImmutable($latestRaw);
    } catch (Exception $e) {
        return ['current' => null, 'forecast' => null, 'error' => 'amedas_latest_time_parse'];
    }

    $mapKey = $latestDt->format('YmdHis');
    $map = http_get_json(
        'https://www.jma.go.jp/bosai/amedas/data/map/' . $mapKey . '.json',
        $userAgent
    );
    if ($map === null || !isset($map[AMEDAS_STATION_ID]) || !is_array($map[AMEDAS_STATION_ID])) {
        return ['current' => null, 'forecast' => null, 'error' => 'amedas_map_failed'];
    }

    $row = $map[AMEDAS_STATION_ID];
    $temp = amedas_val($row['temp'] ?? null);
    $skyJa = sky_from_amedas($row);
    $current = [
        'source' => 'jma-amedas',
        'station_id' => AMEDAS_STATION_ID,
        'station_name' => AMEDAS_STATION_NAME,
        'observed_at' => $latestDt->format(DateTimeInterface::ATOM),
        'observed_at_unix' => $latestDt->getTimestamp(),
        'temperature_c' => is_numeric($temp) ? round((float) $temp, 1) : null,
        'humidity_pct' => amedas_val($row['humidity'] ?? null),
        'precipitation_1h_mm' => amedas_val($row['precipitation1h'] ?? null),
        'precipitation_10m_mm' => amedas_val($row['precipitation10m'] ?? null),
        'wind_ms' => amedas_val($row['wind'] ?? null),
        'visibility_m' => amedas_val($row['visibility'] ?? null),
        'sunshine_1h' => amedas_val($row['sun1h'] ?? null),
        'sky_ja' => $skyJa,
        'icon' => icon_from_sky_ja($skyJa),
        'place_label' => PLACE_LABEL,
        'place_title' => PLACE_TITLE,
    ];

    $forecast = null;
    $fcJson = http_get_json(
        'https://www.jma.go.jp/bosai/forecast/data/forecast/' . FORECAST_OFFICE . '.json',
        $userAgent
    );
    if (is_array($fcJson) && count($fcJson) > 0) {
        $block0 = $fcJson[0];
        $issued = $block0['reportDatetime'] ?? null;
        $periods = [];
        $weathers = [];
        $weatherCodes = [];
        $times = [];
        $popSlots = [];
        $parsedTemps = [
            'today_max' => null,
            'today_min' => null,
            'tomorrow_max' => null,
            'tomorrow_min' => null,
        ];

        foreach ($block0['timeSeries'] ?? [] as $ts) {
            $areas = $ts['areas'] ?? [];
            // weathers
            if (isset($areas[0]['weathers'])) {
                foreach ($areas as $area) {
                    if (($area['area']['code'] ?? '') === FORECAST_AREA_CODE) {
                        $weathers = $area['weathers'] ?? [];
                        $weatherCodes = $area['weatherCodes'] ?? [];
                        $times = $ts['timeDefines'] ?? [];
                        break;
                    }
                }
            }
            // pops (6h)
            if (isset($areas[0]['pops'])) {
                foreach ($areas as $area) {
                    if (($area['area']['code'] ?? '') === FORECAST_AREA_CODE) {
                        $pops = $area['pops'] ?? [];
                        $pTimes = $ts['timeDefines'] ?? [];
                        foreach ($pops as $i => $p) {
                            $popSlots[] = [
                                'time' => $pTimes[$i] ?? '',
                                'pop' => ($p === '' || $p === null) ? null : (int) $p,
                            ];
                        }
                        break;
                    }
                }
            }
            // temps for the configured point（公式・スロット別）
            if (isset($areas[0]['temps'])) {
                foreach ($areas as $area) {
                    if (($area['area']['code'] ?? '') === TEMP_AREA_CODE) {
                        $parsedTemps = parse_official_temps(
                            $area['temps'] ?? [],
                            $ts['timeDefines'] ?? []
                        );
                        break;
                    }
                }
            }
        }

        $parsedTemps = $parsedTemps ?? [
            'today_max' => null,
            'today_min' => null,
            'tomorrow_max' => null,
            'tomorrow_min' => null,
        ];
        // カード表示用: 最高＝今日の最高（公式）、最低＝今日の最低が妥当ならそれ、否则は明日朝の最低
        $tempMax = $parsedTemps['today_max'];
        $tempMin = $parsedTemps['today_min'];
        $tempMinLabel = '最低';
        $tempMaxLabel = '最高';
        if ($tempMin === null || ($tempMax !== null && $tempMin >= $tempMax)) {
            // 今日最低が欠測・不自然なときは明日朝の最低（公式）を明示ラベルで
            if ($parsedTemps['tomorrow_min'] !== null) {
                $tempMin = $parsedTemps['tomorrow_min'];
                $tempMinLabel = '明日朝';
            }
        }
        if ($tempMax !== null) {
            $tempMaxLabel = '今日最高';
        }

        foreach ($weathers as $i => $w) {
            $text = normalize_weather_text((string) $w);
            if ($text === '') {
                continue;
            }
            $code = isset($weatherCodes[$i]) ? (string) $weatherCodes[$i] : null;
            $periods[] = [
                'valid_from' => $times[$i] ?? null,
                'summary_ja' => $text,
                'weather_code' => $code,
                'icon' => icon_from_weather_code($code),
                'wx_code' => null,
                'change_type' => null,
            ];
        }

        // Prefer forecast sky for "now" label if richer than AMeDAS heuristic
        $todayCode = isset($weatherCodes[0]) ? (string) $weatherCodes[0] : null;
        $todayWeather = isset($weathers[0]) ? normalize_weather_text((string) $weathers[0]) : null;

        $forecast = [
            'source' => 'jma-forecast',
            'office_id' => FORECAST_OFFICE,
            'area_code' => FORECAST_AREA_CODE,
            'area_name' => FORECAST_AREA_NAME,
            'issued_at' => $issued,
            'periods' => $periods,
            'temp_max_c' => $tempMax,
            'temp_min_c' => $tempMin,
            'temp_max_label' => $tempMaxLabel,
            'temp_min_label' => $tempMinLabel,
            'temps_official' => $parsedTemps,
            'today_weather_code' => $todayCode,
            'today_weather_ja' => $todayWeather,
            'pop_slots' => $popSlots,
        ];
    }

    return ['current' => $current, 'forecast' => $forecast, 'error' => null];
}

/**
 * @return array{current:?array, forecast:?array}
 */
function fetch_awc_fallback(string $userAgent): array
{
    $url = 'https://aviationweather.gov/api/data/metar?ids=' . rawurlencode(METAR_STATION_ID) . '&format=json';
    $rows = http_get_json($url, $userAgent);
    if (!is_array($rows) || count($rows) === 0) {
        return ['current' => null, 'forecast' => null];
    }
    $r = $rows[0];
    $cover = strtoupper((string) ($r['cover'] ?? ''));
    $raw = (string) ($r['rawOb'] ?? '');
    $skyMap = [
        'SKC' => '快晴', 'CLR' => '快晴', 'CAVOK' => '晴れ', 'NSC' => '晴れ', 'NCD' => '晴れ',
        'FEW' => '晴れ', 'SCT' => 'くもり', 'BKN' => 'くもり', 'OVC' => '曇り',
    ];
    if ($cover === '' && preg_match('/\bCAVOK\b/i', $raw)) {
        $sky = '晴れ';
    } else {
        $sky = $skyMap[$cover] ?? ($cover !== '' ? $cover : '—');
    }
    $current = [
        'source' => 'noaa-awc-metar-fallback',
        'station_id' => METAR_STATION_ID,
        'station_name' => $r['name'] ?? METAR_STATION_ID,
        'observed_at' => $r['reportTime'] ?? null,
        'observed_at_unix' => $r['obsTime'] ?? null,
        'temperature_c' => $r['temp'] ?? null,
        'sky_ja' => $sky,
        'icon' => icon_from_sky_ja($sky),
        'raw_metar' => $raw,
        'place_label' => METAR_STATION_ID . ' 付近（予備）',
        'place_title' => METAR_STATION_ID,
    ];
    return ['current' => $current, 'forecast' => null];
}

function build_display(?array $current, ?array $forecast): array
{
    $placeTitle = PLACE_TITLE;
    $skyJa = '';
    $icon = 'unknown';
    $tempC = null;
    $maxC = null;
    $minC = null;
    $maxLabel = '最高';
    $minLabel = '最低';
    $popSlots = [];
    $forecastPeriods = [];

    $amedasSky = '';
    $forecastSkyLong = '';
    $forecastCode = null;

    if ($current !== null) {
        $placeTitle = (string) ($current['place_title'] ?? PLACE_TITLE);
        $amedasSky = (string) ($current['sky_ja'] ?? '');
        $skyJa = $amedasSky;
        $icon = (string) ($current['icon'] ?? icon_from_sky_ja($skyJa));
        $tempC = isset($current['temperature_c']) ? (float) $current['temperature_c'] : null;
    }

    if ($forecast !== null) {
        if (!empty($forecast['today_weather_ja'])) {
            $forecastSkyLong = normalize_weather_text((string) $forecast['today_weather_ja']);
        }
        if (!empty($forecast['today_weather_code'])) {
            $forecastCode = (string) $forecast['today_weather_code'];
            $icon = icon_from_weather_code($forecastCode);
        }
        // 見出し sky_ja は短い語のみ。長文予報は sky_detail / forecast_line 側へ。
        $fromCode = short_label_from_weather_code($forecastCode);
        if ($fromCode !== null && $fromCode !== '') {
            $skyJa = $fromCode;
        } elseif ($forecastSkyLong !== '') {
            $skyJa = short_sky_label($forecastSkyLong);
        } elseif ($amedasSky !== '') {
            $skyJa = short_sky_label($amedasSky);
        }
        if (array_key_exists('temp_max_c', $forecast) && $forecast['temp_max_c'] !== null) {
            $maxC = (float) $forecast['temp_max_c'];
        }
        if (array_key_exists('temp_min_c', $forecast) && $forecast['temp_min_c'] !== null) {
            $minC = (float) $forecast['temp_min_c'];
        }
        $maxLabel = (string) ($forecast['temp_max_label'] ?? '最高');
        $minLabel = (string) ($forecast['temp_min_label'] ?? '最低');
        $popSlots = $forecast['pop_slots'] ?? [];
        $forecastPeriods = $forecast['periods'] ?? [];
    } elseif ($skyJa !== '') {
        $skyJa = short_sky_label($skyJa);
    }

    // 下段: 気象庁の降水確率（公式6時間枠）のみ。気温の推定はしない。
    $timeline = build_official_pop_slots($popSlots, $forecastPeriods, $icon);

    $currentLine = '現在の天気：取得中';
    if ($current !== null) {
        $tempStr = $tempC !== null ? $tempC . '℃' : '—';
        $place = (string) ($current['place_label'] ?? PLACE_LABEL);
        // 1行サマリも短い sky を使う（長文で UI を壊さない）
        $currentLine = '現在の天気：' . $tempStr . ($skyJa !== '' ? ' ' . $skyJa : '') . '（' . $place . '）';
    }

    $forecastLine = 'この後の天気：予報を取得中';
    if ($forecast !== null && !empty($forecast['periods'])) {
        $periods = $forecast['periods'];
        $pick = $periods[0]['summary_ja'] ?? '';
        if (count($periods) >= 2) {
            $today = normalize_weather_text((string) $pick);
            $next = normalize_weather_text((string) ($periods[1]['summary_ja'] ?? ''));
            if ($next !== '' && $next !== $today) {
                $forecastLine = 'この後の天気：' . $next . '（' . FORECAST_AREA_NAME . '・気象庁）';
            } elseif ($today !== '') {
                $forecastLine = 'この後の天気：' . $today . '（' . FORECAST_AREA_NAME . '・気象庁）';
            } else {
                $forecastLine = 'この後の天気：大きな変化は予想されていません';
            }
        } elseif ($pick !== '') {
            $forecastLine = 'この後の天気：' . normalize_weather_text((string) $pick)
                . '（' . FORECAST_AREA_NAME . '・気象庁）';
        } else {
            $forecastLine = 'この後の天気：大きな変化は予想されていません';
        }
    } elseif ($current !== null && ($current['source'] ?? '') === 'noaa-awc-metar-fallback') {
        $forecastLine = 'この後の天気：予報を取得できませんでした';
    }

    $src = $current['source'] ?? '';
    if ($src === 'jma-amedas' || $src === '') {
        $attr = '※現況：気象庁アメダス' . AMEDAS_STATION_NAME . '。予報・降水確率・気温：気象庁（' . FORECAST_AREA_NAME . '／地点' . AMEDAS_STATION_NAME . '）。下段は降水確率（公式）。';
    } elseif ($src === 'noaa-awc-metar-fallback') {
        $attr = '※予備：' . METAR_STATION_ID . ' METAR（アメダス取得失敗時）。';
    } else {
        $attr = '※気象庁データ。';
    }

    return [
        'current_line' => $currentLine,
        'forecast_line' => $forecastLine,
        'attribution' => $attr,
        'place' => $placeTitle,
        'place_note' => '予報区域は' . FORECAST_AREA_NAME,
        'temp_c' => $tempC,
        'sky_ja' => $skyJa,
        // 互換・詳細用。UI 見出しには使わない（長文になり得る）
        'sky_detail' => $forecastSkyLong !== '' ? $forecastSkyLong : null,
        'icon' => $icon,
        'temp_max_c' => $maxC,
        'temp_min_c' => $minC,
        'temp_max_label' => $maxLabel,
        'temp_min_label' => $minLabel,
        // 下段は公式降水確率。hourly キーは互換のため同じ配列を載せる
        'timeline_kind' => 'jma_pop_6h',
        'timeline' => $timeline,
        'hourly' => $timeline,
    ];
}

$jma = fetch_jma_weather($userAgent);
$current = $jma['current'];
$forecast = $jma['forecast'];
$fetchError = $jma['error'];

if ($current === null) {
    $fb = fetch_awc_fallback($userAgent);
    $current = $fb['current'];
    if ($forecast === null) {
        $forecast = $fb['forecast'];
    }
}

if ($current === null && $forecast === null) {
    http_response_code(502);
    echo json_encode([
        'error' => 'weather_no_data',
        'detail' => $fetchError,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$fetchedAt = gmdate('c');
$display = build_display($current, $forecast);

$weatherJson = json_encode([
    'station_id' => $current['station_id'] ?? AMEDAS_STATION_ID,
    'station_name' => $current['station_name'] ?? AMEDAS_STATION_NAME,
    'current' => $current,
    'forecast' => $forecast,
    'display' => $display,
    'fetched_at' => $fetchedAt,
    'source_chain' => [
        'primary' => 'jma-amedas+' . FORECAST_AREA_CODE,
        'fallback' => 'noaa-awc-metar-' . METAR_STATION_ID,
        'last_error' => $fetchError,
    ],
    'poll_hints' => [
        'current_poll_minutes' => 10,
        'forecast_poll_minutes' => 30,
        'current_watch_key' => isset($current['observed_at_unix']) ? (string) $current['observed_at_unix'] : null,
        'forecast_watch_key' => $forecast['issued_at'] ?? null,
        'metar_poll_minutes' => 10,
        'taf_poll_minutes' => 30,
        'metar_watch_key' => isset($current['observed_at_unix']) ? (string) $current['observed_at_unix'] : null,
        'taf_watch_key' => $forecast['issued_at'] ?? null,
    ],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
area_cam_weather_cache_write($weatherCachePath, $weatherJson);
echo $weatherJson;
