<?php
// Simple file-based rate limiter (works with the multi-tenant setup, no database needed)
const RL_DIR = '/var/lib/risemotive-ratelimit';

function rl_client_ip(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function rl_file(string $key): string {
    $dir = (is_dir(RL_DIR) && is_writable(RL_DIR)) ? RL_DIR : sys_get_temp_dir() . '/rm_ratelimit';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    return $dir . '/' . hash('sha256', $key) . '.json';
}

function rl_load($fh, int $window): array {
    rewind($fh);
    $times = json_decode(stream_get_contents($fh) ?: '[]', true);
    if (!is_array($times)) { return []; }
    $cut = time() - $window;
    return array_values(array_filter($times, fn($t) => is_int($t) && $t > $cut));
}

// Returns 0 if allowed, otherwise the number of seconds the person must wait.
function rl_retry_after(string $key, int $max, int $window): int {
    $fh = @fopen(rl_file($key), 'c+');
    if (!$fh) { return 0; }
    flock($fh, LOCK_EX);
    $times = rl_load($fh, $window);
    flock($fh, LOCK_UN);
    fclose($fh);
    if (count($times) < $max) { return 0; }
    sort($times);
    return max(1, $times[count($times) - $max] + $window - time());
}

function rl_fail(string $key, int $window): void {
    $fh = @fopen(rl_file($key), 'c+');
    if (!$fh) { return; }
    flock($fh, LOCK_EX);
    $times = rl_load($fh, $window);
    $times[] = time();
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($times));
    flock($fh, LOCK_UN);
    fclose($fh);
    if (random_int(1, 100) === 1) { rl_cleanup(); }
}

function rl_clear(string $key): void { @unlink(rl_file($key)); }

// Deletes old attempt files (runs on about 1% of failures)
function rl_cleanup(): void {
    $dir = dirname(rl_file('x'));
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        if (filemtime($f) < time() - 90000) { @unlink($f); }
    }
}

// IPs that must never be blocked (put your own office/home IP here)
const RL_WHITELIST = ['127.0.0.1', '::1', '102.22.168.35'];

function rl_count(string $key, int $window): int {
    $fh = @fopen(rl_file($key), 'c+');
    if (!$fh) { return 0; }
    flock($fh, LOCK_EX);
    $n = count(rl_load($fh, $window));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $n;
}

function rl_block_file(string $ip): string {
    $dir = dirname(rl_file('x')) . '/blocks';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    return $dir . '/' . hash('sha256', $ip) . '.json';
}

function rl_block_ip(string $ip, int $seconds): void {
    if (in_array($ip, RL_WHITELIST, true)) { return; }
    @file_put_contents(rl_block_file($ip), json_encode(['ip' => $ip, 'until' => time() + $seconds]), LOCK_EX);
    error_log('RM_LOGIN_BLOCK ip=' . $ip);
}

function rl_is_blocked(string $ip): bool {
    $f = rl_block_file($ip);
    if (!is_file($f)) { return false; }
    $d = json_decode((string) @file_get_contents($f), true);
    if (!is_array($d) || ($d['until'] ?? 0) < time()) { @unlink($f); return false; }
    return true;
}

function rl_enforce_block(): void {
    $ip = rl_client_ip();
    if (!in_array($ip, RL_WHITELIST, true) && rl_is_blocked($ip)) {
        http_response_code(403);
        exit('Access denied.');
    }
}