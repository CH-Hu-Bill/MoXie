import 'word.dart';

class Task {
  final String id;
  final String date;
  final String label;
  final String status;
  final int wordCount;
  final String? weekendWeek;
  final String? createdAt;
  final String? updatedAt;
  final String? completedAt;
  final String? cancelledAt;
  final String? cancelReason;
  final bool autoCancelled;
  final String? opDate;
  final String? lastOpAt;
  final List<Word> words;

  Task({
    required this.id,
    required this.date,
    this.label = '',
    this.status = '',
    this.wordCount = 0,
    this.weekendWeek,
    this.createdAt,
    this.updatedAt,
    this.completedAt,
    this.cancelledAt,
    this.cancelReason,
    this.autoCancelled = false,
    this.opDate,
    this.lastOpAt,
    this.words = const [],
  });

  factory Task.fromJson(Map<String, dynamic> json) {
    final status = (json['status'] ?? '').toString();
    final date = (json['date'] ?? '').toString();
    final completedAt = (json['completed_at'] ?? '').toString();
    final cancelledAt = (json['cancelled_at'] ?? '').toString();
    final cancelReason = (json['cancel_reason'] ?? '').toString();
    var auto = json['auto_cancelled'] == true;
    if (!auto && status == 'cancelled') {
      final r = cancelReason.toLowerCase();
      if (r == 'expired' ||
          r == 'auto' ||
          r == 'auto_cancelled' ||
          r == 'auto-cancel' ||
          r == 'timeout') {
        auto = true;
      } else if (cancelledAt.isNotEmpty &&
          date.isNotEmpty &&
          cancelledAt.startsWith(date) &&
          cancelledAt.endsWith('23:59:59')) {
        auto = true;
      } else if (cancelledAt.isEmpty &&
          date.isNotEmpty &&
          date.compareTo(_todayStr()) < 0) {
        // 兼容老服务端：旧版自动取消没有时间，早于今天按自动取消处理
        auto = true;
      }
    }
    return Task(
      id: json['id'] ?? '',
      date: date,
      label: json['label'] ?? '',
      status: status,
      wordCount: json['word_count'] ?? 0,
      weekendWeek: json['weekend_week']?.toString(),
      createdAt: json['created_at']?.toString(),
      updatedAt: json['updated_at']?.toString(),
      completedAt: completedAt.isEmpty ? null : completedAt,
      cancelledAt: cancelledAt.isEmpty ? null : cancelledAt,
      cancelReason: cancelReason.isEmpty ? null : cancelReason,
      autoCancelled: auto,
      opDate: json['op_date']?.toString(),
      lastOpAt: json['last_op_at']?.toString(),
      words: (json['words'] as List<dynamic>?)
              ?.map((w) => Word.fromJson(w as Map<String, dynamic>))
              .toList() ??
          [],
    );
  }

  /// 历史任务归属日期：按最后操作日期（旧数据/未返回时回退任务日期）
  String get historyDate =>
      (opDate != null && opDate!.isNotEmpty) ? opDate! : date;

  bool get isAutoCancelled {
    if (status != 'cancelled') return false;
    return autoCancelled;
  }

  String get statusLabel {
    if (status == 'pending') return '进行中';
    if (status == 'completed') return '已完成';
    if (status == 'cancelled') {
      return isAutoCancelled ? '到日期自动取消' : '已取消';
    }
    return status.isEmpty ? '未知' : status;
  }

  /// 最后操作时间 HH:mm；旧数据没有精确时间时返回「未知」
  String get lastOpTimeText {
    var raw = (lastOpAt != null && lastOpAt!.isNotEmpty) ? lastOpAt! : '';
    if (raw.isEmpty) {
      if (status == 'completed') raw = completedAt ?? '';
      if (status == 'cancelled') raw = cancelledAt ?? '';
    }
    final m = RegExp(r'^\d{4}-\d{2}-\d{2}[ T](\d{2}:\d{2})').firstMatch(raw);
    return m != null ? m.group(1)! : '未知';
  }
}

String _todayStr() {
  final n = DateTime.now();
  return '${n.year.toString().padLeft(4, '0')}-${n.month.toString().padLeft(2, '0')}-${n.day.toString().padLeft(2, '0')}';
}
