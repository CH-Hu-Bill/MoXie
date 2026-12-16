import 'gallery_item.dart';

class VlogEntry {
  final String date;
  final String content;
  final String delta;
  final String title;
  final String mood;
  final String weather;
  final String location;
  final List<String> tags;
  final String updatedAt;

  VlogEntry({
    required this.date,
    this.content = '',
    this.delta = '',
    this.title = '',
    this.mood = '😊',
    this.weather = '☀️',
    this.location = '',
    this.tags = const [],
    this.updatedAt = '',
  });

  factory VlogEntry.fromJson(String dateKey, Map<String, dynamic> json) {
    return VlogEntry(
      date: dateKey,
      content: json['content'] ?? '',
      delta: json['delta'] ?? '',
      title: json['title'] ?? '',
      mood: json['mood'] ?? '😊',
      weather: json['weather'] ?? '☀️',
      location: json['location'] ?? '',
      tags: List<String>.from(json['tags'] ?? []),
      updatedAt: json['updated_at'] ?? '',
    );
  }

  Map<String, dynamic> toFormData() {
    return {
      'date': date,
      'content': content,
      'delta': delta,
      'title': title,
      'mood': mood,
      'weather': weather,
      'location': location,
      'tags': tags,
    };
  }
}

class SearchResult {
  final List<WordMatch> words;
  final List<TaskMatch> pendingTasks;
  final List<TaskMatch> historyTasks;
  final List<GalleryItem> gallery;
  final int total;

  SearchResult({
    this.words = const [],
    this.pendingTasks = const [],
    this.historyTasks = const [],
    this.gallery = const [],
    this.total = 0,
  });

  factory SearchResult.fromJson(Map<String, dynamic> json) {
    return SearchResult(
      words: ((json['words']?['items']) as List<dynamic>?)
              ?.map((w) => WordMatch.fromJson(w as Map<String, dynamic>))
              .toList() ??
          [],
      pendingTasks: ((json['pending_tasks']?['items']) as List<dynamic>?)
              ?.map((t) => TaskMatch.fromJson(t as Map<String, dynamic>))
              .toList() ??
          [],
      historyTasks: ((json['history_tasks']?['items']) as List<dynamic>?)
              ?.map((t) => TaskMatch.fromJson(t as Map<String, dynamic>))
              .toList() ??
          [],
      gallery: ((json['gallery']?['items']) as List<dynamic>?)
              ?.map((g) => GalleryItem.fromJson(g as Map<String, dynamic>))
              .toList() ??
          [],
      total: json['total'] ?? 0,
    );
  }
}

class WordMatch {
  final String id;
  final String word;
  final String meaning;
  final String pos;
  final String type;
  final String title;
  final bool isWrong;

  WordMatch({
    required this.id,
    required this.word,
    required this.meaning,
    this.pos = '',
    this.type = 'word',
    this.title = '',
    this.isWrong = false,
  });

  factory WordMatch.fromJson(Map<String, dynamic> json) {
    final rawType = (json['type'] ?? 'word').toString();
    return WordMatch(
      id: json['id'] ?? json['word_id'] ?? '',
      word: json['word'] ?? '',
      meaning: json['meaning'] ?? '',
      pos: json['pos'] ?? '',
      type: (rawType == 'sentence' || rawType == 'essay') ? rawType : 'word',
      title: (json['title'] ?? '').toString(),
      isWrong: json['is_wrong'] == true,
    );
  }
}

class TaskMatch {
  final String id;
  final String date;
  final String label;
  final String status;
  final String statusLabel;
  final bool autoCancelled;
  final String opDate;
  final String lastOpAt;
  final List<WordMatch> matchedWords;

  TaskMatch({
    required this.id,
    required this.date,
    this.label = '',
    this.status = '',
    this.statusLabel = '',
    this.autoCancelled = false,
    this.opDate = '',
    this.lastOpAt = '',
    this.matchedWords = const [],
  });

  factory TaskMatch.fromJson(Map<String, dynamic> json) {
    final status = (json['status'] ?? '').toString();
    final date = (json['date'] ?? '').toString();
    final cancelledAt = (json['cancelled_at'] ?? '').toString();
    final reason = (json['cancel_reason'] ?? '').toString().toLowerCase();
    var auto = json['auto_cancelled'] == true;
    if (!auto && status == 'cancelled') {
      if (reason == 'expired' || reason == 'auto' || reason == 'timeout') {
        auto = true;
      } else if (cancelledAt.isNotEmpty &&
          date.isNotEmpty &&
          cancelledAt.startsWith(date) &&
          cancelledAt.endsWith('23:59:59')) {
        auto = true;
      } else if (cancelledAt.isEmpty) {
        final now = DateTime.now();
        final today =
            '${now.year.toString().padLeft(4, '0')}-${now.month.toString().padLeft(2, '0')}-${now.day.toString().padLeft(2, '0')}';
        if (date.isNotEmpty && date.compareTo(today) < 0) auto = true;
      }
    }
    final fallbackLabel = status == 'completed'
        ? '已完成'
        : (status == 'cancelled' ? (auto ? '到日期自动取消' : '已取消') : '进行中');
    return TaskMatch(
      id: json['id'] ?? '',
      date: date,
      label: json['label'] ?? '',
      status: status,
      statusLabel: (json['status_label'] ?? '').toString().isNotEmpty
          ? json['status_label'].toString()
          : fallbackLabel,
      autoCancelled: auto,
      opDate: (json['op_date'] ?? '').toString(),
      lastOpAt: (json['last_op_at'] ?? '').toString(),
      matchedWords: (json['matched_words'] as List<dynamic>?)
              ?.map((w) => WordMatch.fromJson(w as Map<String, dynamic>))
              .toList() ??
          [],
    );
  }
}
