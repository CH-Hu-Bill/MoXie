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

// 现在之后最近：今天更晚的一餐应优先于明天/更晚日期
$now2 = strtotime('2027-01-01 13:00:00');
$itemsToday = [
    ['id' => 'past', 'date' => '2027-01-01', 'time' => '12:00', 'meal' => '午', 'dishes' => ['a']],
    ['id' => 'later-today', 'date' => '2027-01-01', 'time' => '18:00', 'meal' => '晚', 'dishes' => ['b']],
    ['id' => 'tomorrow', 'date' => '2027-01-02', 'time' => '08:00', 'meal' => '早', 'dishes' => ['c']],
];
$near2 = menuNearestUpcoming($itemsToday, $now2);
check($near2 !== null && $near2['id'] === 'later-today', 'nearest after now should include today later');
$near3 = menuNearestUpcoming($itemsToday, strtotime('2027-01-01 19:00:00'));
check($near3 !== null && $near3['id'] === 'tomorrow', 'past today should skip to next day');
check(menuValidId('menudemo000000000000001'), 'legacy demo menu id valid');
check(menuValidId('303f8858a6ca4e2071610eb0'), 'hex menu id valid');
check(!menuValidId('bad/id'), 'slash id invalid');

// csv parse
[$csvItems, $errs] = menuParseCsv("日期,时间,餐次,菜品\n2026-12-31,12:00,午餐,米饭|鱼\nbad-date,10:00,,x\n");
checkSame(1, count($csvItems), 'csv valid rows');
checkSame(1, count($errs), 'csv error rows');
checkSame('鱼', $csvItems[0]['dishes'][1], 'csv dishes');

// weekday
checkSame('四', menuWeekdayCn('2026-12-31'), 'weekday');


// 唯一时间槽去重：同日期+同时间（时间空按餐次）
$items = [
    ['id' => 'a', 'date' => '2027-01-01', 'time' => '12:00', 'meal' => '午餐', 'dishes' => ['x']],
    ['id' => 'b', 'date' => '2027-01-01', 'time' => '', 'meal' => '晚餐', 'dishes' => ['y']],
];
check(menuFindDuplicate($items, ['date' => '2027-01-01', 'time' => '12:00', 'meal' => '', 'dishes' => ['z']]) !== null, '同日期同时间应判重');
check(menuFindDuplicate($items, ['date' => '2027-01-01', 'time' => '18:00', 'meal' => '', 'dishes' => ['z']]) === null, '同日期不同时间允许');
check(menuFindDuplicate($items, ['date' => '2027-01-01', 'time' => '', 'meal' => '晚餐', 'dishes' => ['z']]) !== null, '时间空时同日期同餐次应判重');
check(menuFindDuplicate($items, ['date' => '2027-01-01', 'time' => '', 'meal' => '午餐', 'dishes' => ['z']]) === null, '时间空时同日期不同餐次允许');
check(menuFindDuplicate($items, ['date' => '2027-01-01', 'time' => '12:00', 'meal' => '', 'dishes' => ['z']], 'a') === null, '编辑自身时不应判重');
checkSame('2027-01-01|t:12:00', menuSlotKey(['date' => '2027-01-01', 'time' => '12:00', 'meal' => '午餐']), 'slot key time');
checkSame('2027-01-01|m:晚餐', menuSlotKey(['date' => '2027-01-01', 'time' => '', 'meal' => '晚餐']), 'slot key meal');

done();
