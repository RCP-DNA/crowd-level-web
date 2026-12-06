<?php
declare(strict_types=1);

require_once __DIR__ . '/../web/zone-board/snapshot.inc.php';

function zone_board_prototype_assert_same(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

$jst = new DateTimeZone('Asia/Tokyo');
zone_board_prototype_assert_same(false, zone_board_prototype_is_open(new DateTimeImmutable('2026-08-24T09:59:59+09:00')), '09:59 JST must be closed.');
zone_board_prototype_assert_same(true, zone_board_prototype_is_open(new DateTimeImmutable('2026-08-24T10:00:00+09:00')), '10:00 JST must be open.');
zone_board_prototype_assert_same(true, zone_board_prototype_is_open(new DateTimeImmutable('2026-08-24T21:59:59+09:00')), '21:59 JST must be open.');
zone_board_prototype_assert_same(false, zone_board_prototype_is_open(new DateTimeImmutable('2026-08-24T22:00:00+09:00')), '22:00 JST must be closed.');

$closed = zone_board_prototype_refresh_result(new DateTimeImmutable('2026-08-24T09:00:00', $jst));
zone_board_prototype_assert_same(true, $closed['ok'], 'The closed screen must be a successful server response.');
zone_board_prototype_assert_same(false, $closed['open'], 'The closed screen must not be treated as open.');
zone_board_prototype_assert_same(true, $closed['skipped'], 'The closed screen must skip snapshot refresh.');
zone_board_prototype_assert_same('営業時間外（10:00〜22:00）', $closed['time_display']['label'], 'The closed screen must disclose the business hours.');

$entry = (string) file_get_contents(__DIR__ . '/../web/zone-board/index.php');
zone_board_prototype_assert_same(true, str_contains($entry, 'window.setTimeout(() => window.location.reload(), 60000);'), 'The closed screen must actively re-check opening hours every 60 seconds.');

echo 'ZoneBoard prototype business-hours tests: OK' . PHP_EOL;
