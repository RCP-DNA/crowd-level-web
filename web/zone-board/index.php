<?php
declare(strict_types=1);
require_once __DIR__ . '/snapshot.inc.php';

$result = zone_board_prototype_refresh_result();
$open = (bool) ($result['open'] ?? false);
$ready = $open && (bool) ($result['ok'] ?? false) && zone_board_snapshot_files_ready();
$meta = $open ? ($result['meta'] ?? zone_board_snapshot_meta()) : [];
$appVersion = (string) (filemtime(__DIR__ . '/app.js') ?: time());
$styleVersion = (string) (filemtime(__DIR__ . '/style.css') ?: time());
$timeDisplay = $result['time_display'] ?? zone_board_data_time_display_context();
$zoneLabels = [
  'run' => 'ゾーンA',
  'weight' => 'ゾーンB',
  'crct' => 'ゾーンC',
  'str' => 'ゾーンD',
];
?><!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
<?php if (!$open): ?>
  <meta http-equiv="refresh" content="60">
<?php endif; ?>
  <title>混雑状況 デモ施設 デモ店</title>
  <link rel="icon" href="images/logo.svg">
  <link rel="stylesheet" href="style.css?v=<?= htmlspecialchars($styleVersion, ENT_QUOTES, 'UTF-8') ?>">
</head>
<body>
<main id="wrap">
  <img id="logo" src="images/logo.svg" alt="Crowd Level Web">
  <section class="sheet">
    <header class="site-header">
      <h1><span class="store-name">デモ施設</span></h1>
      <h2>デモ店 混雑状況</h2>
      <p id="snapshot-status" class="present-time"><?= htmlspecialchars($timeDisplay['label'], ENT_QUOTES, 'UTF-8') ?></p>
    </header>
<?php if (!$open): ?>
  <section class="current closed-current" aria-label="営業時間外のお知らせ">
    <div class="zones">
<?php foreach ($zoneLabels as $type => $label): ?>
      <article class="zone closed" id="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
        <h3><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></h3>
        <div class="closed-copy"><p>ただいま<br>準備中です</p><small>営業時間 10:00〜22:00</small></div>
      </article>
<?php endforeach; ?>
    </div>
  </section>
<?php elseif (!$ready): ?>
  <p class="error">現在、混雑状況のデータを取得できません。しばらくしてから再読み込みしてください。</p>
<?php else: ?>
  <section class="current" aria-label="施設別の混雑状況">
    <div id="zones" class="zones" aria-live="polite"></div>
  </section>
  <section class="graph-section" aria-labelledby="graph-title">
    <h2 id="graph-title" class="sr-only">曜日別の混雑傾向</h2>
    <div class="week-graph" aria-label="曜日別混雑傾向グラフ">
      <div id="weekday-buttons" class="weekday-buttons" aria-label="曜日の選択"></div>
      <div class="chart-wrap"><canvas id="graph" aria-label="曜日別混雑傾向グラフ"></canvas></div>
    </div>
  </section>
<?php endif; ?>
  </section>
  <footer>crowd-level-web demo</footer>
</main>
<?php if ($ready): ?>
<script>window.ZONE_BOARD_SNAPSHOT_BUST = <?= json_encode((string) ($meta['updated_at_unix'] ?? time())) ?>;</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<script src="app.js?v=<?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?>"></script>
<?php elseif (!$open): ?>
<script>
  // Keep the closed page evaluating the server's JST opening-hours decision.
  // This complements the HTML meta refresh and does not contact the DB.
  window.setTimeout(() => window.location.reload(), 60000);
</script>
<?php endif; ?>
</body>
</html>
