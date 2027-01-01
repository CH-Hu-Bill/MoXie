<?php
/**
 * 性能基准（先测量再优化）— 仅用 PHP cURL 扩展，Windows / Linux CI 与本地均可运行。
 *
 * 用法：
 *   php tests/perf_benchmark.php http://127.0.0.1:8770 demo001 demo1234
 *
 * 模型：每个并发 worker 代表一台独立设备（独立登录会话），按顺序访问全部关键接口，循环若干轮；
 * 共 c 个 worker 并发，可观察单进程 PHP 内置服务器在 c 台设备同时访问时的排队情况。
 *
 * 环境变量：
 *   LW_PERF_CONCURRENCY=1,8,24      并发档位
 *   LW_PERF_ROUNDS=4                每个 worker 的轮次（每轮请求全部接口一次）
 *   LW_PERF_REPORT=perf-report.json 输出 JSON 文件路径
 */

$base = rtrim((string)($argv[1] ?? getenv('LW_BASE_URL') ?: 'http://127.0.0.1:8770'), '/');
$cid  = (string)($argv[2] ?? 'demo001');
$pass = (string)($argv[3] ?? 'demo1234');
$concurrencyList = array_values(array_filter(array_map('intval', explode(',', (string)(getenv('LW_PERF_CONCURRENCY') ?: '1,8,24'))), function ($v) { return $v > 0; }));
$rounds = max(1, (int)(getenv('LW_PERF_ROUNDS') ?: 4));
$reportFile = (string)(getenv('LW_PERF_REPORT') ?: '');

if (!function_exists('curl_multi_init')) {
    fwrite(STDERR, "PHP curl extension is required\n");
    exit(2);
}

/** 每个 worker 独立登录，模拟多台设备各自持有会话 */
function perfLogin(string $base, string $cid, string $pass): string
{
    $jar = tempnam(sys_get_temp_dir(), 'lwperf_jar_');
    $ch = curl_init($base . '/index.php?id=' . rawurlencode($cid));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'ListenWrite-Perf/1.0',
    ]);
    $html = (string)curl_exec($ch);
    curl_close($ch);
    if (!preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m)) {
        fwrite(STDERR, "perfLogin: CSRF token not found (base={$base}, class={$cid})\n");
        exit(2);
    }
    $csrf = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    $ch = curl_init($base . '/index.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'action' => 'verify_class_password',
            'class_id' => $cid,
            'password' => $pass,
            'csrf_token' => $csrf,
        ]),
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'ListenWrite-Perf/1.0',
    ]);
    $res = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = json_decode($res, true);
    if ($code !== 200 || !is_array($d) || empty($d['success'])) {
        fwrite(STDERR, "perfLogin: class login failed (HTTP {$code}): " . substr($res, 0, 200) . "\n");
        exit(2);
    }
    return $jar;
}

function perfEndpoints(string $base, string $cid): array
{
    $q = rawurlencode($cid);
    return [
        'index'         => '/index.php',
        'main'          => '/main.php?id=' . $q,
        'words'         => '/words.php?id=' . $q,
        'task'          => '/task.php?id=' . $q,
        'gallery_page'  => '/gallery.php?id=' . $q,
        'gallery_json'  => '/gallery.php?id=' . $q . '&json=1',
        'history'       => '/history.php?id=' . $q,
        'history_book'  => '/history_book.php?id=' . $q,
        'menu'          => '/menu.php?id=' . $q,
        'settings'      => '/settings.php?id=' . $q,
        'homework'      => '/homework.php?id=' . $q,
        'display_page'  => '/display.php?id=' . $q,
        'display_json'  => '/display.php?id=' . $q . '&json=1',
        'css_common'    => '/common.css',
        'js_common'     => '/common.js',
        'font_woff2'    => '/fonts/ZCOOLKuaiLe-Regular.woff2',
    ];
}

function perfPercentile(array $sorted, float $p): float
{
    if (!$sorted) return 0.0;
    $idx = (int)floor((count($sorted) - 1) * $p);
    return (float)$sorted[max(0, min(count($sorted) - 1, $idx))];
}

/**
 * @param string[] $jars 每台设备独立的 Cookie 文件（数量 >= $concurrency）
 */
function perfRunLevel(string $base, string $cid, array $jars, int $concurrency, int $rounds, array $endpoints): array
{
    $names = array_keys($endpoints);
    $perWorker = $rounds * count($names);
    $total = $concurrency * $perWorker;
    $latencies = [];
    $samples = [];
    $errors = [];
    $startedAt = microtime(true);

    $mh = curl_multi_init();
    $handles = []; // spl_object_id => [handle, worker, name, t0]
    $nextIndex = array_fill(0, $concurrency, 0); // 每个 worker 下一个要请求的序号（0..perWorker-1）
    $jar = $jars; // 只读使用

    $dispatch = function (int $worker) use (&$handles, &$nextIndex, $mh, $base, $endpoints, $names, $perWorker, $jar) {
        if ($nextIndex[$worker] >= $perWorker) return;
        $seq = $nextIndex[$worker]++;
        $name = $names[$seq % count($names)];
        $ch = curl_init($base . $endpoints[$name]);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEFILE => $jar[$worker],
            CURLOPT_COOKIEJAR => $jar[$worker],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'ListenWrite-Perf/1.0',
            CURLOPT_HTTPHEADER => ['Accept-Encoding: gzip'],
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[spl_object_id($ch)] = [$ch, $worker, $name, microtime(true)];
    };

    for ($w = 0; $w < $concurrency; $w++) $dispatch($w);
    $done = 0;

    do {
        curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 0.2);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $id = spl_object_id($ch);
            if (!isset($handles[$id])) continue;
            [$h, $worker, $name, $t0] = $handles[$id];
            unset($handles[$id]);
            $ms = (microtime(true) - $t0) * 1000.0;
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $body = (string)curl_multi_getcontent($ch);
            // 已登录访问 index.php 会 302 跳转到 main.php，属于正常响应
            $okCode = ($code === 200) || ($name === 'index' && ($code === 302 || $code === 303));
            if (!$okCode) {
                $key = $name . ' HTTP ' . $code;
                $errors[$key] = ($errors[$key] ?? 0) + 1;
            }
            $latencies[$name][] = $ms;
            $samples[] = $ms;
            $done++;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $dispatch($worker);
        }
    } while ($running > 0 || $done < $total);
    curl_multi_close($mh);

    $elapsed = max(0.0001, microtime(true) - $startedAt);
    sort($samples);
    $perEndpoint = [];
    foreach ($names as $name) {
        $arr = $latencies[$name] ?? [];
        if (!$arr) continue;
        sort($arr);
        $perEndpoint[$name] = [
            'count' => count($arr),
            'avg_ms' => round(array_sum($arr) / count($arr), 1),
            'p95_ms' => round(perfPercentile($arr, 0.95), 1),
            'max_ms' => round(max($arr), 1),
        ];
    }
    return [
        'concurrency' => $concurrency,
        'requests' => $done,
        'errors' => $errors,
        'elapsed_s' => round($elapsed, 3),
        'qps' => round($done / $elapsed, 1),
        'p50_ms' => round(perfPercentile($samples, 0.50), 1),
        'p95_ms' => round(perfPercentile($samples, 0.95), 1),
        'p99_ms' => round(perfPercentile($samples, 0.99), 1),
        'max_ms' => round($samples ? max($samples) : 0.0, 1),
        'endpoints' => $perEndpoint,
    ];
}

$t0 = microtime(true);
$maxC = max($concurrencyList);
// 只登录一次（避免触发班级口令登录频率限制），再为每台“设备”复制不含 PHPSESSID 的 Cookie，
// 首个请求由服务端各自分配独立会话，后续请求复用（等价于多台设备各自登录后的状态）。
$baseJar = perfLogin($base, $cid, $pass);
$jarLines = array_values(array_filter(file($baseJar, FILE_IGNORE_NEW_LINES) ?: [], function ($line) {
    if ($line === '') return false;
    if ($line[0] === '#' && strncmp($line, '#HttpOnly_', 10) !== 0) return true; // 保留文件头注释
    $raw = strncmp($line, '#HttpOnly_', 10) === 0 ? substr($line, 10) : $line;
    $cols = explode("\t", $raw);
    return !(isset($cols[5]) && $cols[5] === 'PHPSESSID');
}));
$jars = [];
for ($i = 0; $i < $maxC; $i++) {
    $workerJar = tempnam(sys_get_temp_dir(), 'lwperf_w_');
    file_put_contents($workerJar, implode("\n", $jarLines) . "\n");
    $jars[] = $workerJar;
}
@unlink($baseJar);
$endpoints = perfEndpoints($base, $cid);

$report = [
    'generated_at' => date('c'),
    'base' => $base,
    'class_id' => $cid,
    'php_version' => PHP_VERSION,
    'os' => PHP_OS_FAMILY,
    'endpoint_count' => count($endpoints),
    'levels' => [],
];

// 预热（单 worker 跑一小段，避免首次 opcache/文件缓存差异）
perfRunLevel($base, $cid, [$jars[0]], 1, 1, array_slice($endpoints, 0, 4, true));

foreach ($concurrencyList as $c) {
    $report['levels'][] = perfRunLevel($base, $cid, $jars, $c, $rounds, $endpoints);
}

$report['total_s'] = round(microtime(true) - $t0, 2);
$json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
if ($reportFile !== '') @file_put_contents($reportFile, $json . "\n");

echo "ListenWrite perf benchmark  PHP " . PHP_VERSION . " / " . PHP_OS_FAMILY . "\n";
echo "base={$base} class={$cid} endpoints=" . count($endpoints) . " rounds={$rounds}\n";
foreach ($report['levels'] as $lv) {
    echo sprintf(
        "  concurrency=%-3d requests=%-4d qps=%-7.1f p50=%-7.1fms p95=%-7.1fms p99=%-7.1fms max=%-7.1fms errors=%d\n",
        $lv['concurrency'], $lv['requests'], $lv['qps'], $lv['p50_ms'], $lv['p95_ms'], $lv['p99_ms'], $lv['max_ms'], array_sum($lv['errors'])
    );
    if (!empty($lv['errors'])) {
        echo '    errors: ' . json_encode($lv['errors'], JSON_UNESCAPED_UNICODE) . "\n";
    }
}
$last = end($report['levels']);
if ($last && !empty($last['endpoints'])) {
    echo "  slowest endpoints at concurrency={$last['concurrency']} (by p95):\n";
    $eps = $last['endpoints'];
    uasort($eps, function ($a, $b) { return $b['p95_ms'] <=> $a['p95_ms']; });
    $i = 0;
    foreach ($eps as $n => $v) {
        if ($i++ >= 6) break;
        echo sprintf("    %-14s p95=%-7.1fms avg=%-7.1fms max=%-7.1fms (n=%d)\n", $n, $v['p95_ms'], $v['avg_ms'], $v['max_ms'], $v['count']);
    }
}
if (getenv('GITHUB_STEP_SUMMARY')) {
    $md = "### Perf benchmark (" . PHP_OS_FAMILY . " / PHP " . PHP_VERSION . ")\n\n";
    $md .= "| concurrency | requests | QPS | p50 (ms) | p95 (ms) | p99 (ms) | max (ms) | errors |\n|---:|---:|---:|---:|---:|---:|---:|---:|\n";
    foreach ($report['levels'] as $lv) {
        $md .= "| {$lv['concurrency']} | {$lv['requests']} | {$lv['qps']} | {$lv['p50_ms']} | {$lv['p95_ms']} | {$lv['p99_ms']} | {$lv['max_ms']} | " . array_sum($lv['errors']) . " |\n";
    }
    $md .= "\n<details><summary>Slowest endpoints at max concurrency</summary>\n\n| endpoint | avg ms | p95 ms | max ms |\n|---|---:|---:|---:|\n";
    $eps = $last['endpoints'] ?? [];
    uasort($eps, function ($a, $b) { return $b['p95_ms'] <=> $a['p95_ms']; });
    foreach ($eps as $n => $v) $md .= "| {$n} | {$v['avg_ms']} | {$v['p95_ms']} | {$v['max_ms']} |\n";
    $md .= "\n</details>\n";
    @file_put_contents(getenv('GITHUB_STEP_SUMMARY'), $md, FILE_APPEND);
}
echo "\n(JSON report" . ($reportFile !== '' ? " saved to {$reportFile}" : '') . ")\n";
foreach ($jars as $j) @unlink($j);
exit(0);
