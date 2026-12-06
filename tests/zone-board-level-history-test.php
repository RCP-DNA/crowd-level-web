<?php
declare(strict_types=1);

require __DIR__ . '/../web/zone-board/snapshot.inc.php';

function assert_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

$paths = zone_board_paths();
$webRoot = realpath(__DIR__ . '/../web');
assert_same(false, $paths['dir'] === $webRoot || str_starts_with($paths['dir'], $webRoot . '/'), 'Raw prototype artifacts must stay outside the document root.');
assert_same($paths['dir'] . '/.snapshot.lock', $paths['lock'], 'Prototype lock must use the dedicated runtime directory.');

$timezone = new DateTimeZone('Asia/Tokyo');
$timeRecords = [
    ['time' => '2026-08-11T11:57:01+09:00'],
    ['time' => '2026-08-11T11:56:00+09:00'],
];
$timeNow = new DateTimeImmutable('2026-08-11T12:00:00+09:00');
assert_same('8月11日（火） 11時57分現在', zone_board_data_time_display_context_from_records($timeRecords, $timeNow)['label'], '2:59-old latest DB data must remain current.');
$staleNow = new DateTimeImmutable('2026-08-11T12:00:01+09:00');
assert_same('8月11日（火） 11時57分時点', zone_board_data_time_display_context_from_records($timeRecords, $staleNow)['label'], '3:00-old latest DB data must be marked as-of.');
assert_same('8月11日（火） 12時01分時点（将来時刻）', zone_board_data_time_display_context_from_records([['time' => '2026-08-11T12:01:00+09:00']], $timeNow)['label'], 'Future DB data must not be marked current.');
assert_same('日時未取得（時点）', zone_board_data_time_display_context_from_records([['time' => 'invalid']], $timeNow)['label'], 'Missing or invalid DB data time must remain explicit.');
$sourceSql = zone_board_graph_source_sql();
assert_same(true, strpos($sourceSql, 'FROM area_history h') !== false, 'The graph source must be the upstream ZoneBoard area history.');
assert_same(true, strpos($sourceSql, 'SUM(h.person_count) AS person_count') !== false, 'The graph source must retain cumulative source person counts.');
assert_same(false, strpos($sourceSql, 'calculate_level(') !== false, 'The graph must not turn retained counts into a lossy level average.');
assert_same(false, strpos($sourceSql, 'zone_board_level_history') !== false, 'The dev-test graph must not depend on an app-created history table.');
$dates = zone_board_completed_dates_by_weekday($timezone);
$rows = [];
foreach ($dates[0] as $date) {
    foreach (ZONE_BOARD_ZONE_TYPES as $type) {
        $personCount = $type === 'run' ? 60 : 0;
        $rows[] = ['observed_at' => $date . 'T09:00:00+09:00', 'zone_type' => $type, 'person_count' => 99, 'sample_count' => 60];
        $rows[] = ['observed_at' => $date . 'T10:00:00+09:00', 'zone_type' => $type, 'person_count' => $personCount, 'sample_count' => 60];
        $rows[] = ['observed_at' => $date . 'T10:30:00+09:00', 'zone_type' => $type, 'person_count' => $personCount, 'sample_count' => 60];
    }
}
foreach ($dates[1] as $date) {
    foreach (ZONE_BOARD_ZONE_TYPES as $type) {
        $personCount = $type === 'run' ? 100 : 0;
        $rows[] = ['observed_at' => $date . 'T10:00:00+09:00', 'zone_type' => $type, 'person_count' => $personCount, 'sample_count' => 60];
        $rows[] = ['observed_at' => $date . 'T10:30:00+09:00', 'zone_type' => $type, 'person_count' => $personCount, 'sample_count' => 60];
    }
}

$graph = zone_board_graph_from_history_rows($rows, $timezone, new DateTimeImmutable('2026-08-11T13:00:00+09:00'));
assert_same(0.84, $graph['w0'][0][1], 'Every bar must use the same all-weekday peak denominator.');
assert_same(480.0, $graph['raw_w0'][0][1], 'The graph artifact must retain the original cumulative person observation total.');
assert_same(1.4, $graph['w1'][0][1], 'The global peak must reach exactly 70 percent of the qualitative scale.');
assert_same(800.0, $graph['display_transform']['global_peak_person_samples'], 'The graph must record the common maximum that normalizes every weekday.');
assert_same(0.7, $graph['display_transform']['peak_fill_ratio'], 'The graph must record the requested 70 percent peak fill ratio.');
assert_same(8, $graph['detail']['w0']['10']['coverage'], 'Four completed weeks with two 30-minute samples must have eight observations.');
assert_same(8, $graph['detail']['w0']['10']['expected'], 'Expected coverage must reflect two 30-minute aggregate buckets per hour.');
assert_same(480, $graph['detail']['w0']['10']['source_samples_per_zone'], 'Four weeks of two 60-sample buckets must retain 480 source observations per zone.');
$publicGraph = zone_board_public_graph($graph);
assert_same($graph['w0'], $publicGraph['w0'], 'The public graph must preserve visible bars.');
assert_same($graph['scale'], $publicGraph['scale'], 'The public graph must preserve the display scale.');
assert_same(false, isset($publicGraph['raw_w0']), 'Raw graph totals must not be public.');
assert_same(false, isset($publicGraph['detail']), 'Source observation details must not be public.');
assert_same(false, isset($publicGraph['display_transform']), 'The absolute normalization peak must not be public.');
assert_same(false, str_contains((string) json_encode($publicGraph), 'person_count'), 'Internal count field names must not be public.');
$invalidGraph = $graph;
$invalidGraph['w0'][0][1] = 480.0;
try {
    zone_board_public_graph($invalidGraph);
    throw new RuntimeException('Raw-sized display values must not cross the public graph boundary.');
} catch (RuntimeException $error) {
    assert_same('The public graph contains an invalid display value.', $error->getMessage(), 'An invalid graph must fail closed.');
}
$publicData = zone_board_public_data([['time' => '2026-08-11T10:00:00+09:00', 'type' => 'run', 'level' => 1, 'image_index' => 0]]);
assert_same([['type' => 'run', 'level' => 1, 'image_index' => 0]], $publicData, 'The public zone response must omit source timestamps.');
assert_same(null, $graph['w0'][2][1], 'Missing history must remain missing instead of being zero-filled.');
assert_same(12, count($graph['w0']), 'The graph must contain the 12 open-hour bars only.');
assert_same(10, $graph['w0'][0][0], 'The first graph bar must be 10:00.');
assert_same(21, $graph['w0'][11][0], 'The last graph bar must be 21:00.');
assert_same('global_peak_normalized_congestion', $graph['metric'], 'Graph metric must state the common-peak congestion display.');
assert_same(0, $graph['scale']['min'], 'The qualitative graph must start at the spare-capacity level.');
assert_same(2.0, $graph['scale']['max'], 'The qualitative graph must end at the congested level.');
assert_same('余裕あり', $graph['scale']['tick_labels']['0'], 'The low graph label must be qualitative.');
assert_same('普通', $graph['scale']['tick_labels']['1'], 'The middle graph label must match the ZoneBoard level-1 wording.');
assert_same('混雑', $graph['scale']['tick_labels']['2'], 'The high graph label must be qualitative.');
assert_same(0.7, zone_board_display_level(240.0, 480.0), 'The rate display must preserve a half-peak raw ratio.');
assert_same(1.4, zone_board_display_level(480.0, 480.0), 'The highest raw value must use 70 percent of the chart height.');
assert_same(1.4, zone_board_display_level(1000.0, 1000.0), 'The rate display must use the same target even when the raw scale changes.');

// Upstream area_history.period is a store-local, offsetless timestamp.  A
// 09:00 edge-server sample must stay outside business hours; 10:00 must not
// shift to 19:00 when PHP runs in UTC.
$naiveRows = [];
foreach ($dates[0] as $date) {
    foreach (ZONE_BOARD_ZONE_TYPES as $type) {
        $personCount = $type === 'run' ? 60 : 0;
        $naiveRows[] = ['observed_at' => $date . ' 09:00:00', 'zone_type' => $type, 'person_count' => 99, 'sample_count' => 60];
        $naiveRows[] = ['observed_at' => $date . ' 10:00:00', 'zone_type' => $type, 'person_count' => $personCount, 'sample_count' => 60];
        $naiveRows[] = ['observed_at' => $date . ' 10:30:00', 'zone_type' => $type, 'person_count' => $personCount, 'sample_count' => 60];
    }
}
$naiveGraph = zone_board_graph_from_history_rows($naiveRows, $timezone, new DateTimeImmutable('2026-08-11T13:00:00+09:00'));
assert_same(480.0, $naiveGraph['raw_w0'][0][1], 'Offsetless 10:00 history must remain in the 10:00 business-hour slot.');
assert_same(null, $naiveGraph['w0'][9][1], 'Offsetless 09:00 history must stay excluded instead of shifting into 19:00.');

echo "prototype level-history tests: OK\n";
