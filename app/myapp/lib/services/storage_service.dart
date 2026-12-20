import 'dart:convert';
import 'package:shared_preferences/shared_preferences.dart';

class StorageService {
  static final StorageService _instance = StorageService._internal();
  factory StorageService() => _instance;
  StorageService._internal();

  SharedPreferences? _prefs;

  Future<void> init() async {
    _prefs = await SharedPreferences.getInstance();
  }

  SharedPreferences get _p {
    if (_prefs == null) {
      throw StateError('StorageService not initialized. Call init() first.');
    }
    return _prefs!;
  }

  // ── Server endpoint（用户自定的请求端点，运行时生效）──
  Future<void> saveServerBaseUrl(String url) =>
      _p.setString('server_base_url', url);
  String? getServerBaseUrl() => _p.getString('server_base_url');
  Future<void> clearServerBaseUrl() => _p.remove('server_base_url');

  // ── Auth ──

  Future<void> saveToken(String token) => _p.setString('auth_token', token);
  String? getToken() => _p.getString('auth_token');
  Future<void> clearToken() => _p.remove('auth_token');

  Future<void> saveUserId(String userId) => _p.setString('user_id', userId);
  String? getUserId() => _p.getString('user_id');

  Future<void> saveUserName(String name) => _p.setString('user_name', name);
  String? getUserName() => _p.getString('user_name');

  // ── Current Class ──

  Future<void> saveCurrentClassId(String classId) =>
      _p.setString('current_class_id', classId);
  String? getCurrentClassId() => _p.getString('current_class_id');
  Future<void> clearCurrentClassId() => _p.remove('current_class_id');

  Future<void> saveCurrentClassName(String name) =>
      _p.setString('current_class_name', name);
  String? getCurrentClassName() => _p.getString('current_class_name');

  // ── Cache ──

  // 缓存有效期（P0 修复，原为 5 分钟）。
  // 5 分钟太短：每次冷启动几乎必然过期 → 用户感知为「缓存根本没生效」，
  // 每次进入都等网络。改为 7 天，并配合「先显示缓存、再后台静默刷新」
  // 的策略（gallery/words 已是这个模式），既秒开又能拿到最新数据。
  // 数据一致性由显式失效兜底：删除/修改后调用 clearClassCaches()。
  static const _cacheTtl = Duration(days: 7);

  /// 清理某个班级的全部列表缓存（单词/句子/作文/错题本/任务/图集）。
  /// 删除单词/图片/错题后调用，避免下次进入仍显示已删除的项。
  Future<void> clearClassCaches(String classId) async {
    final keys = <String>[
      'cache_words_$classId',
      'cache_words_ts_$classId',
      'cache_wrong_words_$classId',
      'cache_wrong_words_ts_$classId',
      'cache_gallery_$classId',
      'cache_gallery_ts_$classId',
      'cache_gallery_total_$classId',
      'cache_gallery_page_$classId',
      'cache_gallery_has_more_$classId',
      'cache_gallery_rev_$classId',
      'cache_library_meta_$classId',
      'cache_library_meta_ts_$classId',
      'cache_tasks_${classId}_pending',
      'cache_tasks_ts_${classId}_pending',
      'cache_tasks_${classId}_history',
      'cache_tasks_ts_${classId}_history',
    ];
    for (final t in const ['word', 'sentence', 'essay']) {
      keys.add('cache_kb_${classId}_$t');
      keys.add('cache_kb_ts_${classId}_$t');
    }
    for (final key in keys) {
      await _p.remove(key);
    }
    // 史记/个人列传缓存按「班级 + 月份」分片，需按前缀批量清
    final all = _p.getKeys();
    for (final k in all) {
      if (k.startsWith('cache_history_${classId}_') ||
          k.startsWith('cache_history_ts_${classId}_') ||
          k.startsWith('cache_vlog_${classId}_') ||
          k.startsWith('cache_vlog_ts_${classId}_')) {
        await _p.remove(k);
      }
    }
  }

  Future<void> cacheWords(
      String classId, List<Map<String, dynamic>> words) async {
    await _p.setString('cache_words_$classId', jsonEncode(words));
    await _p.setInt(
        'cache_words_ts_$classId', DateTime.now().millisecondsSinceEpoch);
  }

  List<Map<String, dynamic>>? getCachedWords(String classId) {
    final ts = _p.getInt('cache_words_ts_$classId');
    if (ts != null &&
        DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(ts)) <
            _cacheTtl) {
      final raw = _p.getString('cache_words_$classId');
      if (raw == null) return null;
      try {
        return (jsonDecode(raw) as List)
            .map((e) => Map<String, dynamic>.from(e))
            .toList();
      } catch (_) {
        return null;
      }
    }
    return null;
  }

  Future<void> cacheWrongWords(
      String classId, List<Map<String, dynamic>> words) async {
    await _p.setString('cache_wrong_words_$classId', jsonEncode(words));
    await _p.setInt(
        'cache_wrong_words_ts_$classId', DateTime.now().millisecondsSinceEpoch);
  }

  List<Map<String, dynamic>>? getCachedWrongWords(String classId) {
    final ts = _p.getInt('cache_wrong_words_ts_$classId');
    if (ts != null &&
        DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(ts)) <
            _cacheTtl) {
      final raw = _p.getString('cache_wrong_words_$classId');
      if (raw == null) return null;
      try {
        return (jsonDecode(raw) as List)
            .map((e) => Map<String, dynamic>.from(e))
            .toList();
      } catch (_) {
        return null;
      }
    }
    return null;
  }

  // ── 2.4.4：知识库分类型缓存（单词 / 句子 / 作文统一入缓存，不再只缓存单词）──

  List<Map<String, dynamic>>? _readList(String key, String tsKey) {
    final ts = _p.getInt(tsKey);
    if (ts == null) return null;
    if (DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(ts)) >=
        _cacheTtl) {
      return null;
    }
    final raw = _p.getString(key);
    if (raw == null) return null;
    try {
      return (jsonDecode(raw) as List)
          .map((e) => Map<String, dynamic>.from(e))
          .toList();
    } catch (_) {
      return null;
    }
  }

  Future<void> _writeList(
      String key, String tsKey, List<Map<String, dynamic>> list) async {
    await _p.setString(key, jsonEncode(list));
    await _p.setInt(tsKey, DateTime.now().millisecondsSinceEpoch);
  }

  Future<void> cacheKb(
      String classId, String type, List<Map<String, dynamic>> items) async {
    await _writeList('cache_kb_${classId}_$type',
        'cache_kb_ts_${classId}_$type', items);
    if (type == 'word') {
      // 兼容旧版：旧 key 仅用于回退读取；新版以 cache_kb_* 为准
      await cacheWords(classId, items);
    }
  }

  List<Map<String, dynamic>>? getCachedKb(String classId, String type) {
    final list =
        _readList('cache_kb_${classId}_$type', 'cache_kb_ts_${classId}_$type');
    if (list != null) return list;
    // 旧版本只缓存过单词：升级后首次启动仍能秒开
    if (type == 'word') return getCachedWords(classId);
    return null;
  }

  Future<void> cacheTasks(
      String classId, String type, List<Map<String, dynamic>> tasks) async {
    await _writeList('cache_tasks_${classId}_$type',
        'cache_tasks_ts_${classId}_$type', tasks);
  }

  List<Map<String, dynamic>>? getCachedTasks(String classId, String type) {
    return _readList('cache_tasks_${classId}_$type',
        'cache_tasks_ts_${classId}_$type');
  }

  Future<void> cacheLibraryMeta(
      String classId, Map<String, dynamic> meta) async {
    await _p.setString('cache_library_meta_$classId', jsonEncode(meta));
    await _p.setInt('cache_library_meta_ts_$classId',
        DateTime.now().millisecondsSinceEpoch);
  }

  Map<String, dynamic>? getCachedLibraryMeta(String classId) {
    final ts = _p.getInt('cache_library_meta_ts_$classId');
    if (ts == null) return null;
    if (DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(ts)) >=
        _cacheTtl) {
      return null;
    }
    final raw = _p.getString('cache_library_meta_$classId');
    if (raw == null) return null;
    try {
      final d = jsonDecode(raw);
      return d is Map<String, dynamic> ? d : null;
    } catch (_) {
      return null;
    }
  }

  Future<void> cacheGalleryRev(String classId, String rev) async {
    await _p.setString('cache_gallery_rev_$classId', rev);
  }

  String? getCachedGalleryRev(String classId) {
    return _p.getString('cache_gallery_rev_$classId');
  }

  Future<void> cacheGallery(
      String classId, List<Map<String, dynamic>> items,
      {int? total, int? page, bool? hasMore}) async {
    await _p.setString('cache_gallery_$classId', jsonEncode(items));
    await _p.setInt(
        'cache_gallery_ts_$classId', DateTime.now().millisecondsSinceEpoch);
    // 2.4.4：图集总数（服务端 total）单独缓存，分页只加载了前 50 条也能显示真实总数
    if (total != null) {
      await _p.setInt('cache_gallery_total_$classId', total);
    }
    // 2.4.5：缓存分页位置与是否还有下一页，重启后从断点继续下滑加载，不再从第 1 页重来
    if (page != null) {
      await _p.setInt('cache_gallery_page_$classId', page);
    }
    if (hasMore != null) {
      await _p.setBool('cache_gallery_has_more_$classId', hasMore);
    }
  }

  int? getCachedGalleryTotal(String classId) {
    return _p.getInt('cache_gallery_total_$classId');
  }

  int? getCachedGalleryPage(String classId) {
    return _p.getInt('cache_gallery_page_$classId');
  }

  bool? getCachedGalleryHasMore(String classId) {
    return _p.getBool('cache_gallery_has_more_$classId');
  }

  List<Map<String, dynamic>>? getCachedGallery(String classId) {
    final ts = _p.getInt('cache_gallery_ts_$classId');
    if (ts != null &&
        DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(ts)) <
            _cacheTtl) {
      final raw = _p.getString('cache_gallery_$classId');
      if (raw == null) return null;
      try {
        return (jsonDecode(raw) as List)
            .map((e) => Map<String, dynamic>.from(e))
            .toList();
      } catch (_) {
        return null;
      }
    }
    return null;
  }

  // ── 班级史记 / 个人列传 / 授权 vlog 列表缓存 ──
  // 此前史记与个人 vlog 完全没有缓存，每次进入都要等三个接口返回，
  // 表现为「班级史记、个人vlog 缓存没生效」。这里按「班级 + 月份」分片缓存。

  Future<void> cacheHistory(
    String classId,
    String month,
    Map<String, dynamic> personal,
    Map<String, dynamic> classHistory,
    List<dynamic> vlogs,
  ) async {
    final payload = {
      'personal': personal,
      'class': classHistory,
      'vlogs': vlogs,
    };
    await _p.setString('cache_history_${classId}_$month', jsonEncode(payload));
    await _p.setInt('cache_history_ts_${classId}_$month',
        DateTime.now().millisecondsSinceEpoch);
  }

  /// 读取某月史记缓存；过期/损坏返回 null。
  Map<String, dynamic>? getCachedHistory(String classId, String month) {
    final ts = _p.getInt('cache_history_ts_${classId}_$month');
    if (ts == null ||
        DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(ts)) >
            _cacheTtl) {
      return null;
    }
    final raw = _p.getString('cache_history_${classId}_$month');
    if (raw == null) return null;
    try {
      final d = jsonDecode(raw);
      return d is Map<String, dynamic> ? d : null;
    } catch (_) {
      return null;
    }
  }

  /// 保存史记后清掉该月缓存，避免刷新时先闪回旧内容。
  Future<void> clearHistoryCache(String classId, String month) async {
    await _p.remove('cache_history_${classId}_$month');
    await _p.remove('cache_history_ts_${classId}_$month');
  }

  // ── Consent ──

  Future<void> saveConsent(bool consent) => _p.setBool('consent', consent);
  bool getConsent() => _p.getBool('consent') ?? false;

  // ── 全球发音列表缓存 ──

  /// 缓存发音列表（TTL 内直接用，避免每次点按都等网络）
  Future<void> cachePronunciations(
      String classId, String wordId, List<dynamic> items) async {
    await _p.setString(
        'cache_pron_${classId}_$wordId', jsonEncode(items));
    await _p.setInt('cache_pron_ts_${classId}_$wordId',
        DateTime.now().millisecondsSinceEpoch);
  }

  /// 读发音列表缓存；过期/损坏返回 null
  List<dynamic>? getPronunciations(String classId, String wordId) {
    final ts = _p.getInt('cache_pron_ts_${classId}_$wordId');
    if (ts == null ||
        DateTime.now().difference(DateTime.fromMillisecondsSinceEpoch(ts)) >
            _cacheTtl) {
      return null;
    }
    final raw = _p.getString('cache_pron_${classId}_$wordId');
    if (raw == null) return null;
    try {
      return jsonDecode(raw) as List<dynamic>;
    } catch (_) {
      return null;
    }
  }

  /// 上传/删除发音后清对应缓存
  Future<void> clearPronunciationCache(String classId, String wordId) async {
    await _p.remove('cache_pron_${classId}_$wordId');
    await _p.remove('cache_pron_ts_${classId}_$wordId');
  }

  // ── Clear ──

  Future<void> clearAll() async {
    await _p.clear();
  }
}
