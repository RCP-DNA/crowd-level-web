<?php
declare(strict_types=1);

/** Keep the shared weather cache outside Apache's document root. */
function area_cam_weather_cache_path(): string
{
    return sys_get_temp_dir() . '/area-cam-weather-v1.json';
}

function area_cam_weather_cache_read(string $path, int $maxAgeSec): ?string
{
    clearstatcache(true, $path);
    $mtime = @filemtime($path);
    if ($mtime === false || $mtime > time() + 5 || time() - $mtime > $maxAgeSec) {
        return null;
    }
    $body = @file_get_contents($path);
    $payload = $body === false ? null : json_decode($body, true);
    return is_array($payload) && is_array($payload['display'] ?? null) ? $body : null;
}

function area_cam_weather_cache_write(string $path, string $body): void
{
    $temporary = @tempnam(dirname($path), 'area-cam-weather-');
    if ($temporary === false) {
        return;
    }
    @chmod($temporary, 0600);
    if (@file_put_contents($temporary, $body) === false || !@rename($temporary, $path)) {
        @unlink($temporary);
    }
}
