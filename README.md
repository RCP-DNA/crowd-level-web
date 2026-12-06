# crowd-level-web

> **Status: v0.1 public snapshot (alpha).** Extracted from a system that ran in production for
> real facilities; all facility names, hosts, credentials and data have been removed. UI text is Japanese.

The **web tier of a camera-based crowd monitoring system**, usable for any venue that wants
to show how crowded it is. Cameras at the edge run pose estimation (OpenPose) to count people per
area; the counts and privacy-safe frames (people rendered as stick figures) are written to a
PostgreSQL database. This repository is everything *after* the database:

- current **crowd level** per area / zone (low / medium / high / entry restricted)
- **people count** and the latest anonymized camera frame
- **hourly / weekday trend graphs** (Chart.js) from historical counts
- a **weather widget** (Japan Meteorological Agency AMeDAS + forecast, NOAA METAR fallback)
- **data-feed health monitoring**: a freshness status endpoint + a CLI monitor that logs
  outages and produces daily recovery reports
- business-hours handling (closed screen without hitting the DB)

It is a complete, real-world example of turning edge-AI output into a
public-facing, cache-friendly web display.

## Example use cases

The same web tier is not tied to one industry. Examples of where this kind of display has been,
or can be, used:

- **Gyms and coin laundries**
- **Cafes and restaurants** in general
- **Other commercial facilities**
- **Cafeterias at schools, universities, and workplaces**, so people can see how crowded the cafeteria is

The bundled demo uses generic labels only (venue name 「デモ施設」, zones A–D). Swap the labels
and business hours to match the venue.

## Architecture

```
[camera + OpenPose edge box] ──counts / stick-figure frames──▶ PostgreSQL (upstream, not in this repo)
                                                                   │  read-only role
                                                                   ▼
                         ┌──────────────── PHP 8.3 + Apache (this repo) ────────────────┐
                         │ snapshot.inc.php  – at most one DB read per TTL (60 s),     │
                         │                     file lock, atomic snapshot files        │
                         │ refresh_snapshot.php – polled by the browser every ~60 s    │
                         │ monitor-status.php   – freshness JSON (no DB access)        │
                         │ weather-proxy.php    – cached JMA / METAR proxy             │
                         └─────────────────────────────────────────────────────────────┘
                                                                   │
                                     browser: jQuery / vanilla JS + Chart.js, no full reloads

monitor/freshness-monitor.php  (cron) ── polls monitor-status.php ── JSONL logs + daily report
```

Two display variants share the same upstream interface:

| Path | Variant |
| --- | --- |
| `web/area-cameras/` | Two cameras, people count, hourly graphs per weekday, weather |
| `web/zone-board/` | Four zones, business hours, 4-week weekday trend normalized to a fixed qualitative scale |

Upstream DB interface expected by the web tier (see `docker/postgres/01-demo-schema.sql`):
`get_congestion_info(facility_id) → (info json text, images bytea[])`, `area_history`, `cameras`,
`locations`, `pc_get_location_visiting_history(...)`, `get_count_history(...)`.

## Quick start (Docker, demo data)

```bash
cp .env.example .env      # optional; compose defaults work out of the box
docker compose up --build
open http://127.0.0.1:18080/
```

The `db` service is seeded with **synthetic** counts and generated placeholder frames.
The zone board shows a "closed" screen outside 10:00–22:00 (Asia/Tokyo) by design.

Without Docker (PHP 8.3+ with pdo_pgsql and a PostgreSQL loaded with the demo schema):

```bash
export CROWD_DB_DSN="pgsql:host=127.0.0.1;port=5432;dbname=crowd_demo" CROWD_DB_USER=crowd_web CROWD_DB_PASSWORD=demo-only-password
export ZONE_BOARD_PROTOTYPE_RUNTIME_DIR=/tmp/zone-board-runtime
php -S 127.0.0.1:18080 -t web
```

## Tests

```bash
php tests/area-cam-weather-cache-test.php
php tests/area-cam-freshness-monitor-test.php
php tests/zone-board-business-hours-test.php
php tests/zone-board-level-history-test.php
docker compose exec web php tests/area-cam-runtime-smoke-test.php   # inside the container
```

## Monitoring the data feed

```bash
php monitor/freshness-monitor.php --url https://crowd.example.com/area-cameras/monitor-status.php --log-dir ~/.monitoring/crowd
php monitor/freshness-monitor.php --report 2026-09-12 --log-dir ~/.monitoring/crowd
```

## Status / limitations

- v0.1: code as used in production, renamed and de-branded; some constants (facility IDs,
  business hours, zone types) are still in code rather than configuration
- UI copy is Japanese
- The edge side (camera, OpenPose, collector) is not included

## License

MIT — see `LICENSE`. Built by RCP-DNA / Quadmoon.
