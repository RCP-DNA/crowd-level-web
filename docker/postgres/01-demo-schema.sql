-- Demo database for crowd-level-web.
-- SYNTHETIC DATA ONLY. It imitates the read-only interface that the edge/collector side
-- (camera + OpenPose people counting) exposes to the web tier.
--
--   facility 100 : "zone board"   – 4 zones (run / weight / crct / str), 30-min history
--   facility 101 : "area cameras" – 2 cameras (cam-1 / cam-2), hourly visiting history

CREATE TABLE demo_images (slot integer PRIMARY KEY, jpeg bytea NOT NULL);
INSERT INTO demo_images VALUES
  (1, pg_read_binary_file('/docker-entrypoint-initdb.d/camera1.jpg')),
  (2, pg_read_binary_file('/docker-entrypoint-initdb.d/camera2.jpg')),
  (3, pg_read_binary_file('/docker-entrypoint-initdb.d/camera3.jpg')),
  (4, pg_read_binary_file('/docker-entrypoint-initdb.d/camera4.jpg'));

-- Typical daily curve (0..1) used to fabricate plausible counts.
CREATE FUNCTION demo_curve(h double precision, dow integer) RETURNS double precision
LANGUAGE sql IMMUTABLE AS $$
  SELECT greatest(0.05,
           0.55 * exp(-((h - 12) ^ 2) / 8.0)
         + 0.75 * exp(-((h - 19) ^ 2) / 6.0))
         * CASE WHEN dow IN (0, 6) THEN 1.25 ELSE 1.0 END
$$;

-- ---------- facility 100 : zone board ----------
CREATE TABLE cameras (
  store_id integer NOT NULL,
  camera_id integer NOT NULL,
  group_tag text NOT NULL,
  PRIMARY KEY (store_id, camera_id)
);
INSERT INTO cameras VALUES (100,1,'run'),(100,2,'weight'),(100,3,'crct'),(100,4,'str');

CREATE TABLE area_history (
  store_id integer NOT NULL,
  camera_id integer NOT NULL,
  period timestamp without time zone NOT NULL,
  person_count integer NOT NULL,
  sample_count integer NOT NULL
);
INSERT INTO area_history
SELECT 100, c.camera_id, p.period,
       round(60 * demo_curve(extract(hour FROM p.period) + extract(minute FROM p.period) / 60.0,
                             extract(dow FROM p.period)::int) * (0.6 + 0.2 * c.camera_id))::int,
       60
FROM cameras c
CROSS JOIN generate_series(date_trunc('day', timezone('Asia/Tokyo', now())) - interval '35 days',
                           date_trunc('day', timezone('Asia/Tokyo', now())),
                           interval '30 minutes') AS p(period)
WHERE extract(hour FROM p.period) BETWEEN 10 AND 21;

-- ---------- facility 101 : area cameras ----------
CREATE TABLE locations (
  store_id integer NOT NULL,
  location_name text NOT NULL,
  congestion_levels integer[] NOT NULL
);
INSERT INTO locations VALUES (101, 'demo-location', ARRAY[1]);

CREATE FUNCTION pc_get_location_visiting_history(integer, text, tsrange, text, text)
RETURNS TABLE(x integer, num integer, monitoring_area text, location text)
LANGUAGE sql STABLE AS $$
  SELECT h, round(25 * demo_curve(h, coalesce(nullif(split_part($5, '=', 2), '')::int, 1))
                  * CASE WHEN $4 = 'cam-2' THEN 0.7 ELSE 1.0 END)::int,
         $4, 'demo-location'
  FROM generate_series(0, 23) AS h
$$;

CREATE FUNCTION aggregate_by_type(integer[], text, text[]) RETURNS numeric
LANGUAGE sql IMMUTABLE AS $$ SELECT coalesce(avg(v), 0)::numeric FROM unnest($1) AS v $$;

CREATE FUNCTION pc_normalize_stage(numeric, smallint) RETURNS numeric
LANGUAGE sql IMMUTABLE AS $$ SELECT round($1, 1) $$;

CREATE FUNCTION get_count_history(integer, text, text, smallint, integer, text) RETURNS text
LANGUAGE sql STABLE AS $$
  SELECT CAST(array_to_json(array_agg(jsonb_build_array(lpad(x::text, 2, '0'), num) ORDER BY x)) AS text)
  FROM pc_get_location_visiting_history($1, $3, tsrange(now()::timestamp - interval '21 days', now()::timestamp), $2, $6)
$$;

-- ---------- current snapshot (both facilities) ----------
CREATE FUNCTION get_congestion_info(integer) RETURNS record
LANGUAGE plpgsql STABLE AS $$
DECLARE
  t   timestamp := timezone('Asia/Tokyo', now());
  h   double precision := extract(hour FROM t) + extract(minute FROM t) / 60.0;
  c   double precision := demo_curve(h, extract(dow FROM t)::int);
  ts  text := to_char(t, 'YYYY-MM-DD"T"HH24:MI:SS');
  r   record;
BEGIN
  IF $1 = 100 THEN
    SELECT (SELECT json_agg(json_build_object(
              'time', ts || '+09:00', 'type', z.type,
              'level', least(2, floor(c * 2.4 + z.slot * 0.2))::int, 'image_index', z.slot)
            ORDER BY z.slot)::text
            FROM (VALUES ('run',0),('weight',1),('crct',2),('str',3)) AS z(type, slot)),
           ARRAY(SELECT jpeg FROM demo_images ORDER BY slot)
    INTO r;
  ELSE
    SELECT json_build_array(
             json_build_object('time', ts, 'type', 'cam-1', 'level', least(2, floor(c * 2.4))::int,
                               'image_index', 0, 'locked_down', false, 'people_number', round(c * 12)::int),
             json_build_object('time', ts, 'type', 'cam-2', 'level', least(2, floor(c * 1.8))::int,
                               'image_index', 1, 'locked_down', false, 'people_number', round(c * 8)::int))::text,
           ARRAY(SELECT jpeg FROM demo_images WHERE slot <= 2 ORDER BY slot)
    INTO r;
  END IF;
  RETURN r;
END
$$;

-- Read-only role used by the web tier (demo password only; change for real deployments).
CREATE ROLE crowd_web LOGIN PASSWORD 'demo-only-password';
GRANT SELECT ON ALL TABLES IN SCHEMA public TO crowd_web;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO crowd_web;
