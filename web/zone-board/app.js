(() => {
  'use strict';
  const DAYS = ['日', '月', '火', '水', '木', '金', '土'];
  const DAY_BUTTON_ORDER = [1, 2, 3, 4, 5, 6, 0];
  const ZONE_ORDER = ['run', 'weight', 'crct', 'str'];
  const ZONE_LABELS = { run: 'ゾーンA', weight: 'ゾーンB', crct: 'ゾーンC', str: 'ゾーンD' };
  let chart = null;
  let graph = null;
  // Keep the visitor's graph choice across background snapshot refreshes.
  // `null` means no explicit choice yet, so the first render uses today.
  let selectedDay = null;

  const url = (kind, slot) => `public_snapshot.php?kind=${kind}${slot === undefined ? '' : `&slot=${slot}`}&v=${encodeURIComponent(window.ZONE_BOARD_SNAPSHOT_BUST || Date.now())}&_=${Date.now()}`;
  const levelLabel = (level) => level === 9999 ? '入場制限中です' : level <= 0 ? '余裕があります' : level === 1 ? '普通です' : '混んでおります';
  const levelDetail = (level) => level <= 0 ? 'お待ちしております' : level === 9999 ? '' : 'ソーシャルディスタンスにご留意ください';
  const levelIcon = (level) => level <= 0 ? 'images/density_low.png' : level === 1 ? 'images/density_mid_people.png' : 'images/density_high.png';
  const BAR_COLOR = 'rgba(255, 255, 255, .5)';
  const CURRENT_HOUR_COLOR = '#0066b3';

  function tokyoGraphTime() {
    const parts = new Intl.DateTimeFormat('en-US', {
      timeZone: 'Asia/Tokyo', weekday: 'short', hour: '2-digit', hourCycle: 'h23'
    }).formatToParts(new Date());
    const value = (type) => parts.find((part) => part.type === type)?.value;
    const weekdays = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6 };
    return { day: weekdays[value('weekday')], hour: Number(value('hour')) };
  }

  function currentHourIndex(day, labels) {
    const now = tokyoGraphTime();
    if (Number(day) !== now.day || !Number.isInteger(now.hour)) return -1;
    return labels.findIndex((label) => Number.parseInt(String(label), 10) === now.hour);
  }

  function currentHourColors(day, labels, activeIndex = currentHourIndex(day, labels)) {
    return labels.map((_, index) => index === activeIndex ? CURRENT_HOUR_COLOR : BAR_COLOR);
  }

  function currentHourBorders(day, labels, activeIndex = currentHourIndex(day, labels)) {
    return labels.map((_, index) => index === activeIndex ? '#ffffff' : 'transparent');
  }

  function updateSnapshotStatus(timeDisplay) {
    const root = document.getElementById('snapshot-status');
    if (root && timeDisplay && typeof timeDisplay.label === 'string') root.textContent = timeDisplay.label;
  }

  function renderZones(data) {
    const root = document.getElementById('zones');
    root.replaceChildren();
    const byType = new Map(data.map((zone) => [zone.type, zone]));
    const orderedZones = ZONE_ORDER.map((type) => byType.get(type)).filter(Boolean);
    data.filter((zone) => !ZONE_ORDER.includes(zone.type)).forEach((zone) => orderedZones.push(zone));
    orderedZones.forEach((zone) => {
      const level = Number(zone.level);
      const card = document.createElement('article');
      card.className = `zone level-${Math.min(Math.max(level, 0), 2)}${level === 9999 ? ' locked' : ''}`;
      const title = document.createElement('h3');
      title.textContent = ZONE_LABELS[zone.type] || zone.type;
      const camera = document.createElement('figure');
      camera.className = 'zone-camera';
      const image = document.createElement('img');
      image.src = url('image', Number(zone.image_index));
      image.alt = `${ZONE_LABELS[zone.type] || zone.type}のカメラ画像`;
      image.loading = 'lazy';
      const cameraNote = document.createElement('figcaption');
      cameraNote.textContent = '※プライバシー保護のため人物は棒人形CGに変換されます';
      camera.append(image, cameraNote);
      const density = document.createElement('div');
      density.className = 'density-summary';
      const icon = document.createElement('img');
      icon.className = 'density-icon';
      icon.src = levelIcon(level);
      icon.alt = `混雑状況: ${levelLabel(level)}`;
      const state = document.createElement('p');
      state.className = 'level-copy';
      state.textContent = levelLabel(level);
      const detail = document.createElement('p');
      detail.className = 'level-detail';
      detail.textContent = levelDetail(level);
      density.append(icon, state, detail);
      card.append(title, camera, density);
      root.append(card);
    });
  }

  function draw(day) {
    const rows = graph[`w${day}`] || [];
    const labels = rows.map(([hour]) => `${hour}時`);
    const values = rows.map(([, value]) => value);
    const scale = graph.scale || {};
    const tickLabels = { 0: '余裕あり', ...(scale.tick_labels || {}), 1: '普通', 2: '混雑' };
    if (chart) chart.destroy();
    const activeIndex = currentHourIndex(day, labels);
    chart = new Chart(document.getElementById('graph'), {
      type: 'bar',
      data: { labels, datasets: [{ data: values, backgroundColor: currentHourColors(day, labels, activeIndex), borderColor: currentHourBorders(day, labels, activeIndex), borderWidth: labels.map((_, index) => index === activeIndex ? 2 : 0) }] },
      options: {
        responsive: true, maintainAspectRatio: false,
        scales: {
          y: {
            min: Number(scale.min) || 0,
            max: Number(scale.max) || 2,
            ticks: { color: '#fff', stepSize: Number(scale.step) || 1, callback: (value) => tickLabels[String(value)] || '' },
            grid: { color: 'rgba(255, 255, 255, .3)', drawTicks: false }
          },
          x: { ticks: { color: '#fff', maxRotation: 45, minRotation: 45 }, grid: { color: 'rgba(255, 255, 255, .1)' } }
        },
        plugins: {
          legend: { display: false },
          title: { display: true, text: `${DAYS[day]}曜日の混雑傾向（4週）`, color: '#fff', font: { weight: 'normal', size: 18 } },
          tooltip: {
            callbacks: {
              title: (contexts) => `${DAYS[day]}曜${contexts[0].label}`,
              label: (context) => {
                const max = Number(scale.max) || 2;
                const percent = Math.round((Number(context.parsed.y) || 0) / max * 100);
                return `混雑度${percent}%`;
              }
            },
            bodyFont: { size: 22 },
            titleFont: { size: 22 },
            footerFont: { size: 22 },
            backgroundColor: 'rgba(0, 0, 0, 0.5)'
          }
        }
      }
    });
  }

  function renderDayButtons(initialDay) {
    const root = document.getElementById('weekday-buttons');
    DAY_BUTTON_ORDER.forEach((day) => {
      const name = DAYS[day];
      const label = document.createElement('label');
      label.className = 'custom-radio';
      const input = document.createElement('input');
      input.type = 'radio';
      input.name = 'day';
      input.value = String(day);
      input.className = 'custom-radio-input';
      input.checked = day === initialDay;
      const mark = document.createElement('span');
      mark.className = 'custom-radio-mark';
      mark.setAttribute('aria-hidden', 'true');
      const text = document.createElement('span');
      text.textContent = name;
      input.addEventListener('change', () => {
        if (input.checked) {
          selectedDay = day;
          draw(day);
        }
      });
      label.append(input, mark, text);
      root.append(label);
    });
  }

  function loadArtifacts(timeDisplay) {
    return Promise.all([fetch(url('data'), { cache: 'no-store' }).then((r) => r.json()), fetch(url('graph'), { cache: 'no-store' }).then((r) => r.json())])
      .then(([data, graphData]) => {
      graph = graphData;
      renderZones(data);
      updateSnapshotStatus(timeDisplay);
      const day = selectedDay ?? tokyoGraphTime().day;
      if (!document.querySelector('#weekday-buttons input[name="day"]')) renderDayButtons(day);
      draw(day);
      });
  }

  function refresh() {
    fetch(`refresh_snapshot.php?_=${Date.now()}`, { cache: 'no-store' })
      .then((response) => response.ok ? response.json() : Promise.reject())
      .then((result) => {
        // At 22:00 PHP switches to the preparation screen without requesting
        // another upstream snapshot. A reload lets it render that screen.
        if (result.open === false) {
          window.location.reload();
          return undefined;
        }
        return result.ok ? loadArtifacts(result.time_display) : Promise.reject();
      })
      .catch(() => undefined);
  }

  loadArtifacts().catch(() => undefined);
  window.setInterval(refresh, 60000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
})();
