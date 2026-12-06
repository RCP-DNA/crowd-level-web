<?php
declare(strict_types=1);

require_once __DIR__ . '/../web/area-cameras/weather-cache.inc.php';

$path = sys_get_temp_dir() . '/area-cam-weather-test-' . getmypid() . '.json';
$body = json_encode(['display' => ['temp_c' => 12]], JSON_THROW_ON_ERROR);
try {
    area_cam_weather_cache_write($path, $body);
    if (area_cam_weather_cache_read($path, 60) !== $body) {
        throw new RuntimeException('Fresh weather cache was not read.');
    }
    touch($path, time() - 121);
    if (area_cam_weather_cache_read($path, 120) !== null) {
        throw new RuntimeException('Expired weather cache was accepted.');
    }
    file_put_contents($path, '{bad-json');
    if (area_cam_weather_cache_read($path, 60) !== null) {
        throw new RuntimeException('Invalid weather cache was accepted.');
    }
    echo "weather-cache-ok\n";
} finally {
    @unlink($path);
}
