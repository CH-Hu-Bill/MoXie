<?php
/**
 * ============================================================
 * 持久限流器 (Rate Limiter)
 * ============================================================
 *
 * 基于 JSON 文件实现滑动窗口限流，支持跨请求持久化。
 * 使用 Database::update 原子写入，保证并发安全。
 *
 * 使用方式:
 *   require_once 'inc/ratelimit.php';
 *   list($allow, $retry) = RateLimiter::check('login', $ip, 10, 300);
 *   if (!$allow) {
 *       header('Retry-After: ' . $retry);
 *       appError('操作过于频繁，请' . $retry . '秒后再试', 'RATE_LIMITED', 429);
 *   }
 *
 * 数据存储: data/ratelimit.json
 *   { "bucket:hash16": {"count": int, "window_start": int}, ... }
 * ============================================================
 */

require_once __DIR__ . '/db.php';

class RateLimiter
{
    /**
     * 检查是否允许请求，并在允许时递增计数。
     *
     * @param string $bucket    限流桶名称 (如 'login', 'ai')
     * @param string $identity  限流标识 (如 IP 地址、用户ID)
     * @param int    $max       窗口内最大允许次数
     * @param int    $windowSec 窗口时长 (秒)
     * @return array [bool 是否允许, int 剩余秒数 (不允许时距重置的秒数)]
     */
    public static function check($bucket, $identity, $max, $windowSec)
    {
        $bucket = (string)$bucket;
        $identity = (string)$identity;
        $max = (int)$max;
        $windowSec = (int)$windowSec;

        if ($max <= 0 || $windowSec <= 0) {
            return [true, 0];
        }

        // 构造限流 key: bucket:sha1(identity)前16位
        $key = $bucket . ':' . substr(sha1($identity), 0, 16);
        $now = time();

        $allow = false;
        $retryAfter = 0;

        try {
            $ok = Database::update('ratelimit.json', function($data) use ($key, $max, $windowSec, $now, &$allow, &$retryAfter) {
                if (!is_array($data)) $data = [];
                $data = self::pruneExpired($data, $now, $windowSec);

                // 获取当前 key 的记录
                $record = $data[$key] ?? null;
                $windowStart = is_array($record) ? (int)($record['window_start'] ?? 0) : 0;
                $count = is_array($record) ? (int)($record['count'] ?? 0) : 0;

                // 窗口已过期则重置
                if ($windowStart === 0 || ($now - $windowStart) >= $windowSec) {
                    $windowStart = $now;
                    $count = 0;
                }

                // 检查是否允许
                if ($count < $max) {
                    $count++;
                    $allow = true;
                    $data[$key] = ['count' => $count, 'window_start' => $windowStart];
                } else {
                    $allow = false;
                    // 剩余秒数 = 窗口重置时间 - 当前时间
                    $retryAfter = max(1, ($windowStart + $windowSec) - $now);
                    // 保持原有记录不变
                    $data[$key] = ['count' => $count, 'window_start' => $windowStart];
                }

                return $data;
            });
        } catch (Throwable $e) {
            // 限流存储不可用（磁盘异常等）时放行，避免把正常用户永久锁死
            @error_log('[ListenWrite][ratelimit] ' . $e->getMessage());
            return [true, 0];
        }
        // 写入失败同样放行（否则会出现「请 1 秒后重试」死循环）
        if ($ok === false) return [true, 0];

        return [$allow, $retryAfter];
    }

    private static function pruneExpired(array $data, int $now, int $windowSec): array
    {
        $expireThreshold = $now - $windowSec * 2;
        foreach ($data as $k => $record) {
            if (!is_array($record) || (int)($record['window_start'] ?? 0) < $expireThreshold) {
                unset($data[$k]);
            }
        }
        return $data;
    }

    /**
     * 只读检查当前是否被限流（不累加计数）。用于「只在密码错误时计数」的登录流程。
     * @return array [bool 是否允许, int 剩余秒数]
     */
    public static function peek($bucket, $identity, $max, $windowSec)
    {
        $max = (int)$max; $windowSec = (int)$windowSec;
        if ($max <= 0 || $windowSec <= 0) return [true, 0];
        $key = (string)$bucket . ':' . substr(sha1((string)$identity), 0, 16);
        $now = time();
        try {
            $data = Database::read('ratelimit.json');
        } catch (Throwable $e) {
            return [true, 0];
        }
        $record = is_array($data) ? ($data[$key] ?? null) : null;
        if (!is_array($record)) return [true, 0];
        $windowStart = (int)($record['window_start'] ?? 0);
        $count = (int)($record['count'] ?? 0);
        if ($windowStart === 0 || ($now - $windowStart) >= $windowSec) return [true, 0];
        if ($count < $max) return [true, 0];
        return [false, max(1, ($windowStart + $windowSec) - $now)];
    }

    /** 记录一次失败尝试（累加计数） */
    public static function hit($bucket, $identity, $windowSec): bool
    {
        $windowSec = (int)$windowSec;
        if ($windowSec <= 0) return true;
        $key = (string)$bucket . ':' . substr(sha1((string)$identity), 0, 16);
        $now = time();
        try {
            $ok = Database::update('ratelimit.json', function ($data) use ($key, $windowSec, $now) {
                if (!is_array($data)) $data = [];
                $data = self::pruneExpired($data, $now, $windowSec);
                $record = $data[$key] ?? null;
                $windowStart = is_array($record) ? (int)($record['window_start'] ?? 0) : 0;
                $count = is_array($record) ? (int)($record['count'] ?? 0) : 0;
                if ($windowStart === 0 || ($now - $windowStart) >= $windowSec) {
                    $windowStart = $now;
                    $count = 0;
                }
                $data[$key] = ['count' => $count + 1, 'window_start' => $windowStart];
                return $data;
            });
            return $ok !== false;
        } catch (Throwable $e) {
            @error_log('[ListenWrite][ratelimit] ' . $e->getMessage());
            return false;
        }
    }
}
