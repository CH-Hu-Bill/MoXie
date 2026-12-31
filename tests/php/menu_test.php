<?php
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/../../web/inc/db.php';
require __DIR__ . '/../../web/inc/security.php';
require __DIR__ . '/../../web/inc/menu.php';

// normalize
$it = menuNormalizeItem(['date' => '2026-12-31', 'time' => '8:5', 'meal' => '午餐', 'dishes' => "米饭\n番茄炒蛋 | 米饭"]);
checkSame('2026-12-31', $it['date'], 'date');
checkSame('', $it['time'], 'invalid time cleared');
checkSame(['米饭', '番茄炒蛋'], $it['dishes'], 'dishes split/dedupe');
$it2 = menuNormalizeItem(['date' => '2026-12-31', 'time' => '12:05', 'dishes' => '面条']);
checkSame('12:05', $it2['time'], 'time normalized');

// nearest upcoming
$now = strtotime('2026-12-31 11:00:00');
$items = [
    ['id' => 'a', 'date' => '2026-12-31', 'time' => '10:00', 'meal' => '早', 'dishes' => ['x']],
    ['id' => 'b', 'date' => '2026-12-31', 'time' => '12:00', 'meal' => '午', 'dishes' => ['y']],
    ['id' => 'c', 'date' => '2027-01-01', 'time' => '08:00', 'meal' => '早', 'dishes' => ['z']],
    ['id' => 'd', 'date' => '2026-12-31', 'time' => '', 'meal' => '', 'dishes' => ['no time']],
];
$near = menuNearestUpcoming($items, $now);
check($near !== null && $near['id'] === 'b', 'nearest upcoming');

// csv parse
[$csvItems, $errs] = menuParseCsv("日期,时间,餐次,菜品\n2026-12-31,12:00,午餐,米饭|鱼\nbad-date,10:00,,x\n");
checkSame(1, count($csvItems), 'csv valid rows');
checkSame(1, count($errs), 'csv error rows');
checkSame('鱼', $csvItems[0]['dishes'][1], 'csv dishes');

// weekday
checkSame('四', menuWeekdayCn('2026-12-31'), 'weekday');

done();
