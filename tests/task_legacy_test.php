<?php
/** 任务旧数据兼容回归：未知时间、自动取消识别、归属日期 */
require dirname(__DIR__) . '/web/inc/db.php';

function tlFail(string $msg): void { fwrite(STDERR, "FAIL: $msg\n"); exit(1); }
function tlEq($actual, $expected, string $msg): void {
    if ($actual !== $expected) tlFail($msg . '：期望 ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . '，实际 ' . json_encode($actual, JSON_UNESCAPED_UNICODE));
}

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$before = date('Y-m-d', strtotime('-3 day'));

// 旧已完成：无完成时间
$m = Database::taskOpMeta(['date' => $before, 'status' => 'completed']);
tlEq($m['time_known'], false, '旧 completed 不应认为有时间');
tlEq($m['op_at'], '', '旧 completed op_at 应为空');
tlEq($m['op_date'], $before, '旧 completed 归属任务日期');
tlEq(Database::taskStatusLabel(['date' => $before, 'status' => 'completed']), '已完成', 'completed 文案');

// 旧取消（早于今天、无时间）：自动取消
$legacyCancelled = ['date' => $yesterday, 'status' => 'cancelled'];
$m = Database::taskOpMeta($legacyCancelled);
tlEq($m['is_auto_cancelled'], true, '早于今天无时间的 cancelled 应识别为自动取消');
tlEq($m['time_known'], false, '旧 cancelled 不应认为有时间');
tlEq(Database::taskStatusLabel($legacyCancelled), '到日期自动取消', '旧自动取消文案');
tlEq($m['op_date'], $yesterday, '旧自动取消归属任务日期');

// 今天无时间取消：手动取消
$todayCancelled = ['date' => $today, 'status' => 'cancelled'];
$m = Database::taskOpMeta($todayCancelled);
tlEq($m['is_auto_cancelled'], false, '今天的无时间 cancelled 不应识别为自动取消');
tlEq(Database::taskStatusLabel($todayCancelled), '已取消', '今天取消文案');
tlEq($m['time_known'], false, '无时间取消时间未知');

// 2.4.0 自动取消（cancelled_at = date 23:59:59）
$auto240 = ['date' => $yesterday, 'status' => 'cancelled', 'cancelled_at' => $yesterday . ' 23:59:59'];
$m = Database::taskOpMeta($auto240);
tlEq($m['is_auto_cancelled'], true, '23:59:59 应识别为自动取消');
tlEq($m['time_known'], true, '23:59:59 时间已知');
tlEq(Database::taskStatusLabel($auto240), '到日期自动取消', '2.4.0 自动取消文案');

// 手动取消（带精确时间和 manual 标记）
$manual = ['date' => $today, 'status' => 'cancelled', 'cancelled_at' => $today . ' 10:05:00', 'cancel_reason' => 'manual'];
$m = Database::taskOpMeta($manual);
tlEq($m['is_auto_cancelled'], false, 'manual 不是自动取消');
tlEq($m['time_known'], true, 'manual 时间已知');
tlEq(Database::taskStatusLabel($manual), '已取消', '手动取消文案');

// 跨天完成：按完成日期归属
$cross = ['date' => $yesterday, 'status' => 'completed', 'completed_at' => $today . ' 09:30:00'];
$m = Database::taskOpMeta($cross);
tlEq($m['op_date'], $today, '跨天任务按完成日期归属');
tlEq($m['op_at'], $today . ' 09:30:00', '跨天任务保留操作时间');

// 导入旧数据：pending 已过期 -> 应为自动取消且时间未知
$imported = ['date' => $yesterday, 'status' => 'cancelled', 'cancel_reason' => 'expired'];
$m = Database::taskOpMeta($imported);
tlEq($m['is_auto_cancelled'], true, 'imported expired 应为自动取消');
tlEq($m['time_known'], false, 'imported expired 时间未知');

echo "✓ 任务旧数据兼容测试通过\n";
