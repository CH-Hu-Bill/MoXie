<?php
/**
 * 生成一套用于自动化测试的演示数据（Windows CI / 本地回归）。
 *
 * 用法：
 *   php tests/seed_demo.php            # 仅在 data 为空时创建
 *   php tests/seed_demo.php --force    # 覆盖演示班级的数据
 *
 * 生成内容：
 *   - web/inc/config.php（不存在时，从 config.example.php 生成随机密钥）
 *   - 班级 demo001「演示班级」（口令 demo1234，自动化测试先登录再访问）
 *   - 今天的语文/数学作业 + 昨天的英语作业（覆盖作业页各视图）
 *   - 7 个单词 + 1 个已完成任务（避免其它页面空数据报错）
 *
 * 注意：只操作演示班级，不会删除真实班级；--force 也只重置 demo001。
 */

// 站点统一使用 Asia/Shanghai（见 web/inc/db.php）；CLI 默认时区可能是 UTC，
// 必须对齐，否则北京时间 00:00~08:00 期间生成的「今天」会比站点早一天，UI 回归必挂。
date_default_timezone_set('Asia/Shanghai');

$root = dirname(__DIR__);
$web  = $root . '/web';
$data = $web . '/data';
$force = in_array('--force', $argv, true);

$classId = 'demo001';
$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$dayBefore = date('Y-m-d', strtotime('-2 day'));

function jwrite(string $file, $value): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) throw new RuntimeException('json_encode failed: ' . $file);
    $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
    file_put_contents($tmp, $json . "\n");
    rename($tmp, $file);
}

// ---- config.php ----
$cfg = $web . '/inc/config.php';
if (!is_file($cfg)) {
    $tpl = file_get_contents($web . '/inc/config.example.php');
    if ($tpl === false) throw new RuntimeException('缺少 config.example.php');
    $secret = bin2hex(random_bytes(32));
    $hash = password_hash('admin12345', PASSWORD_DEFAULT);
    $out = str_replace("'replace-with-at-least-32-random-characters'", "'$secret'", $tpl);
    $out = str_replace("'admin_password_hash' => '',", "'admin_password_hash' => '$hash',", $out);
    file_put_contents($cfg, $out);
    echo "[seed] 已生成 web/inc/config.php（后台口令 admin12345）\n";
}

// ---- 班级注册表 ----
if (!is_dir($data)) mkdir($data, 0775, true);
$classesFile = $data . '/classes.json';
$classes = is_file($classesFile) ? (json_decode((string)file_get_contents($classesFile), true) ?: []) : [];
if (!isset($classes[$classId]) || $force) {
    $classes[$classId] = [
        'id' => $classId,
        'name' => '演示班级',
        'created_at' => date('Y-m-d H:i:s'),
        'password_hash' => password_hash('demo1234', PASSWORD_DEFAULT),
        'auth_version' => 1,
    ];
    jwrite($classesFile, $classes);
    echo "[seed] 班级 $classId 已就绪\n";
}

// ---- 设置（AI 视觉=yes，用于验证“手动选择优先”的判定） ----
$settingsFile = $data . '/settings.json';
$settings = is_file($settingsFile) ? (json_decode((string)file_get_contents($settingsFile), true) ?: []) : [];
$settings['volume_' . $classId] = 80;
$settings['interval_' . $classId] = 5;
$settings['repeat_' . $classId] = 1;
$settings['repeat_interval_' . $classId] = 1;
$settings['follow_repeat_' . $classId] = 1;
$settings['follow_buffer_' . $classId] = 0.5;
$settings['font_' . $classId] = '';
$settings['mindmap_' . $classId] = '1';
$settings['ai_' . $classId] = [
    'provider' => 'openai',
    'endpoint' => 'https://api.deepseek.com',
    'api_key' => 'sk-ci-placeholder',
    'model' => 'deepseek-chat',
    'vision' => 'yes',
    'vision_source' => 'manual',
    'vision_supported' => true,
];
jwrite($settingsFile, $settings);

// ---- 班级数据 ----
$cdir = $data . '/classes/' . $classId;
if (!is_dir($cdir)) mkdir($cdir, 0775, true);

$words = [
    ['id' => 'w1', 'type' => 'word', 'word' => 'apple', 'meaning' => '苹果', 'pos' => 'n.', 'created_at' => $today],
    ['id' => 'w2', 'type' => 'word', 'word' => 'extraordinary', 'meaning' => '非凡的', 'pos' => 'adj.', 'created_at' => $today],
    ['id' => 'w3', 'type' => 'word', 'word' => 'photosynthesis', 'meaning' => '光合作用', 'pos' => 'n.', 'created_at' => $today],
    ['id' => 'w4', 'type' => 'word', 'word' => 'ancient', 'meaning' => '古代的', 'pos' => 'adj.', 'created_at' => $today],
    ['id' => 'w5', 'type' => 'word', 'word' => 'celebrate', 'meaning' => '庆祝', 'pos' => 'v.', 'created_at' => $today],
    ['id' => 'w6', 'type' => 'word', 'word' => 'brave', 'meaning' => '勇敢的', 'pos' => 'adj.', 'created_at' => $today],
    ['id' => 'w7', 'type' => 'word', 'word' => 'although', 'meaning' => '虽然', 'pos' => 'conj.', 'created_at' => $today],
    ['id' => 'w8', 'type' => 'sentence', 'word' => 'The quick brown fox jumps over the lazy dog near the river bank.', 'meaning' => '敏捷的棕色狐狸跳过河边的懒狗。', 'pos' => '', 'created_at' => $today],
];
jwrite($cdir . '/words.json', $words);

jwrite($cdir . '/tasks.json', [
    't1' => [
        'id' => 't1',
        'date' => $today,
        'label' => '早读',
        'word_ids' => ['w1', 'w2', 'w3'],
        'status' => 'completed',
        'created_at' => $today . ' 08:00:00',
        'completed_at' => $today . ' 08:20:00',
        'weekend_week' => '',
    ],
    // 今天稍后创建的未完成任务（含句子）：用于验证「未完成 > 已完成」「最近 > 以前」与句子大字滚动
    't2' => [
        'id' => 't2',
        'date' => $today,
        'label' => '句子默写',
        'word_ids' => ['w8'],
        'status' => 'pending',
        'created_at' => $today . ' 15:00:00',
        'weekend_week' => '',
    ],
    // 跨天任务：昨天创建、今天完成 → 历史记录应按「最后操作日期（今天）」归属
    't3' => [
        'id' => 't3',
        'date' => $dayBefore,
        'label' => '跨天任务',
        'word_ids' => ['w4'],
        'status' => 'completed',
        'created_at' => $dayBefore . ' 16:00:00',
        'completed_at' => $yesterday . ' 09:30:00',
        'weekend_week' => '',
    ],
    // 旧版本数据：已完成但没有 completed_at → 最后操作显示「未知」
    't4' => [
        'id' => 't4',
        'date' => $yesterday,
        'label' => '旧数据完成',
        'word_ids' => ['w5'],
        'status' => 'completed',
        'created_at' => $yesterday . ' 07:30:00',
        'weekend_week' => '',
    ],
    // 旧版本数据：今天手动取消但没有 cancelled_at → 显示「已取消」+ 未知
    't5' => [
        'id' => 't5',
        'date' => $yesterday,
        'label' => '旧数据取消',
        'word_ids' => ['w6'],
        'status' => 'cancelled',
        'created_at' => $yesterday . ' 07:40:00',
        'cancelled_at' => $yesterday . ' 07:45:00',
        'weekend_week' => '',
    ],
    // 旧版本数据：早于今天且无取消时间 → 按「到日期自动取消」显示，归属任务日期
    't6' => [
        'id' => 't6',
        'date' => $yesterday,
        'label' => '旧数据自动取消',
        'word_ids' => ['w7'],
        'status' => 'cancelled',
        'created_at' => $yesterday . ' 07:50:00',
        'weekend_week' => '',
    ],
]);

// 顶部公告：用于验证「作业页顶部栏状态显示不挤占公告」
// 已有公告时不覆盖（避免影响本机正在使用的数据）
$annFile = $data . '/announcements.json';
if (!is_file($annFile) || $force) {
    jwrite($annFile, [
        'announcements' => [
            [
                'id' => 'ann_demo_1',
                'content' => '这是一条用于自动化测试的公告，应当完整显示在顶部栏，不能被右侧状态文字挤掉。',
                'color' => '#c0392b',
                'start_time' => date('Y-m-d 00:00:00'),
                'end_time' => date('Y-m-d 23:59:59', strtotime('+30 day')),
                'target_classes' => ['all'],
                'target_platforms' => ['web'],
                'mode' => 'banner',
                'allow_close' => false,
                'fullscreen_seconds' => 1,
            ],
            [
                'id' => 'ann_demo_fs',
                'content' => '自动化测试超级霸屏：点击 And now / 历史 时应出现，点击任意处跳过。',
                'color' => '#2d6cdf',
                'start_time' => date('Y-m-d 00:00:00'),
                'end_time' => date('Y-m-d 23:59:59', strtotime('+30 day')),
                'target_classes' => ['all'],
                'target_platforms' => ['web'],
                'mode' => 'fullscreen',
                'allow_close' => true,
                'fullscreen_seconds' => 1,
            ],
        ],
    ]);
}

jwrite($cdir . '/homework.json', [
    [
        'id' => 'h1',
        'date' => $today,
        'subject' => 'chinese',
        'content' => '完成第三单元测试卷，背诵《春》全文并默写一遍，家长签字。',
        'created_at' => $today . ' 09:00:00',
        'updated_at' => $today . ' 09:00:00',
        'created_by' => '网页',
    ],
    [
        'id' => 'h2',
        'date' => $today,
        'subject' => 'math',
        'content' => "课本 P42 第 3-8 题；\n练习册 12.3 全部。",
        'created_at' => $today . ' 09:05:00',
        'updated_at' => $today . ' 09:05:00',
        'created_by' => '网页',
    ],
    [
        'id' => 'h3',
        'date' => $yesterday,
        'subject' => 'english',
        'content' => 'Unit 5 Words 抄写 3 遍，准备听写。',
        'created_at' => $yesterday . ' 09:10:00',
        'updated_at' => $yesterday . ' 09:10:00',
        'created_by' => '网页',
    ],
]);

// 图集：放一张演示图，覆盖「有图」分支（空图集是另一条独立分支）
$uploads = $cdir . '/uploads';
if (!is_dir($uploads)) mkdir($uploads, 0775, true);
// 文件名必须满足上传校验规则：32 位十六进制 + 扩展名
$demoName = str_repeat('d', 32) . '.png';
$demoPng = $uploads . '/' . $demoName;
if (!is_file($demoPng) || $force) {
    file_put_contents($demoPng, base64_decode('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'));
}
// 4 条不同日期：验证瀑布流「从左到右、从上到下」按时间顺序（最近在前）排列
$gallerySeed = [];
foreach ([0, 1, 2, 3] as $gi) {
    $gallerySeed[] = [
        'id' => 'g' . ($gi + 1),
        'image' => $demoName,
        'description' => '演示图片 ' . ($gi + 1) . '（自动化测试用）',
        'uploaded_at' => date('Y-m-d', strtotime('-' . $gi . ' day')) . ' 08:30:00',
        'type' => 'image',
        'width' => 320,
        'height' => 180,
        'uploader_name' => '网页',
    ];
}
jwrite($cdir . '/gallery.json', $gallerySeed);

// 菜单日程（饿了么）：明天午/晚各一条，用于测试菜单页与展示大屏右侧菜单
$tomorrow = date('Y-m-d', strtotime('+1 day'));
jwrite($cdir . '/menu.json', [
    [
        'id' => 'menudemo000000000000001',
        'date' => $tomorrow,
        'time' => '12:00',
        'meal' => '午餐',
        'dishes' => ['米饭', '番茄炒蛋', '青椒肉丝'],
        'updated_at' => $today . ' 08:00:00',
    ],
    [
        'id' => 'menudemo000000000000002',
        'date' => $tomorrow,
        'time' => '18:00',
        'meal' => '晚餐',
        'dishes' => ['面条', '卤蛋'],
        'updated_at' => $today . ' 08:00:00',
    ],
]);

// history 不存在时给空结构，避免页面读取时走异常分支
$historyFile = $cdir . '/history.json';
if (!is_file($historyFile) || $force) jwrite($historyFile, []);

echo "[seed] 演示数据已写入：class=$classId today=$today\n";
