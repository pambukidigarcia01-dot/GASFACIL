<?php
declare(strict_types=1);

namespace App\Security;

final class ApiRateLimiter
{
    public function allow(string $bucket, int $limit = 30, int $windowSeconds = 600): bool
    {
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? 'unknown', FILTER_VALIDATE_IP) ?: 'unknown';
        $safeIp = preg_replace('/[^a-zA-Z0-9:._-]/', '_', $ip) ?: 'unknown';
        $safeBucket = preg_replace('/[^a-zA-Z0-9_-]/', '_', $bucket) ?: 'api';
        $cacheFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'gasfacil_' . $safeBucket . '_' . hash('sha256', $safeIp) . '.json';

        $now = time();
        $entries = [];
        if (is_file($cacheFile)) {
            $decoded = json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($decoded)) {
                $entries = array_values(array_filter($decoded, static fn($timestamp): bool => is_int($timestamp) && $timestamp >= $now - $windowSeconds));
            }
        }
        if (count($entries) >= $limit) {
            return false;
        }
        $entries[] = $now;
        @file_put_contents($cacheFile, json_encode($entries), LOCK_EX);
        return true;
    }
}
