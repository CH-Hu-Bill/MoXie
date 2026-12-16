import 'package:flutter_test/flutter_test.dart';
import 'package:myapp/models/task.dart';
import 'package:myapp/models/vlog_entry.dart';

String _fmt(DateTime d) =>
    '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

void main() {
  final now = DateTime.now();
  final today = _fmt(now);
  final yesterday = _fmt(now.subtract(const Duration(days: 1)));

  test('legacy completed task without completed_at: unknown time', () {
    final t = Task.fromJson({
      'id': 't1',
      'date': yesterday,
      'status': 'completed',
      'label': '旧任务',
    });
    expect(t.lastOpTimeText, '未知');
    expect(t.statusLabel, '已完成');
    expect(t.historyDate, yesterday);
    expect(t.isAutoCancelled, false);
  });

  test('legacy cancelled task before today: auto cancelled, unknown time', () {
    final t = Task.fromJson({
      'id': 't2',
      'date': yesterday,
      'status': 'cancelled',
      'label': '过期任务',
    });
    expect(t.isAutoCancelled, true);
    expect(t.statusLabel, '到日期自动取消');
    expect(t.lastOpTimeText, '未知');
    expect(t.historyDate, yesterday);
  });

  test('cancelled today without time is manual cancelled', () {
    final t = Task.fromJson({
      'id': 't3',
      'date': today,
      'status': 'cancelled',
    });
    expect(t.isAutoCancelled, false);
    expect(t.statusLabel, '已取消');
    expect(t.lastOpTimeText, '未知');
  });

  test('explicit expired reason and 2.4.0 auto cancel time', () {
    final t1 = Task.fromJson({
      'id': 't4',
      'date': yesterday,
      'status': 'cancelled',
      'cancel_reason': 'expired',
    });
    expect(t1.isAutoCancelled, true);
    expect(t1.statusLabel, '到日期自动取消');

    final t2 = Task.fromJson({
      'id': 't5',
      'date': yesterday,
      'status': 'cancelled',
      'cancelled_at': '$yesterday 23:59:59',
    });
    expect(t2.isAutoCancelled, true);
    expect(t2.lastOpTimeText, '23:59');
    expect(t2.historyDate, yesterday);
  });

  test('cross-day completed task uses completed_at date and time', () {
    final t = Task.fromJson({
      'id': 't6',
      'date': yesterday,
      'status': 'completed',
      'completed_at': '$today 09:30:15',
      'op_date': today,
      'last_op_at': '$today 09:30:15',
    });
    expect(t.historyDate, today);
    expect(t.lastOpTimeText, '09:30');
    expect(t.statusLabel, '已完成');
  });

  test('manual cancel keeps exact time and label', () {
    final t = Task.fromJson({
      'id': 't7',
      'date': today,
      'status': 'cancelled',
      'cancel_reason': 'manual',
      'cancelled_at': '$today 10:05:00',
      'auto_cancelled': false,
      'op_date': today,
      'last_op_at': '$today 10:05:00',
    });
    expect(t.isAutoCancelled, false);
    expect(t.statusLabel, '已取消');
    expect(t.lastOpTimeText, '10:05');
  });

  test('TaskMatch legacy cancelled task auto label', () {
    final m = TaskMatch.fromJson({
      'id': 'm1',
      'date': yesterday,
      'status': 'cancelled',
      'label': '搜索旧任务',
      'matched_words': [],
    });
    expect(m.autoCancelled, true);
    expect(m.statusLabel, '到日期自动取消');
  });
}
