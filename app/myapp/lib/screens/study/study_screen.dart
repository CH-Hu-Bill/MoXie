import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../../models/word.dart';
import '../../models/task.dart';
import '../../providers/auth_provider.dart';
import '../../services/api_service.dart';
import '../../services/storage_service.dart';
import '../../theme/app_theme.dart';
import '../../widgets/hand_drawn.dart';
import 'task_detail_screen.dart';
import 'essay_detail_screen.dart';

class StudyScreen extends StatefulWidget {
  /// 2.4.4：当前 Tab 是否正在显示（非显示时不轮询 get_rev，省流量）
  final bool active;

  const StudyScreen({super.key, this.active = true});

  @override
  State<StudyScreen> createState() => StudyScreenState();
}

class StudyScreenState extends State<StudyScreen> with WidgetsBindingObserver {
  int _mainTab = 0;
  int _taskTab = 0;
  // 2.2：历史任务改为「先选日期 → 再选任务」。空=未选日期
  String _historyDate = '';
  int _kbTab = 0;

  static const List<String> _kbTypes = ['word', 'sentence', 'essay'];
  static const List<String> _kbLabels = ['单词', '句子', '作文'];

  final _api = ApiService();
  final _storage = StorageService();

  // 三个板块各自独立的数据/分页/滚动，互不影响
  final Map<String, List<Word>> _kb = {
    'word': [],
    'sentence': [],
    'essay': [],
  };
  final Map<String, int> _kbPage = {'word': 1, 'sentence': 1, 'essay': 1};
  final Map<String, bool> _kbHasMore = {
    'word': false,
    'sentence': false,
    'essay': false,
  };
  final Map<String, bool> _kbLoading = {
    'word': false,
    'sentence': false,
    'essay': false,
  };
  final Map<String, bool> _kbLoaded = {
    'word': false,
    'sentence': false,
    'essay': false,
  };
  final Map<String, ScrollController> _kbScroll = {};
  final Map<String, GlobalKey> _cardKeys = {};

  // S3：不再“每个板块只定位一次”。用户每次进学习页 / 切板块 / 切班级都重新定位，
  // 这里只记“待定位的板块”，这样轮询刷新不会把正在看的列表拽回去。
  String? _locateRequestType;

  // 各区块指纹（get_rev）：只刷新变化的那一块
  final Map<String, String> _revs = {};

  final Map<String, int> _counts = {'word': 0, 'sentence': 0, 'essay': 0};
  final Map<String, String?> _lastIds = {
    'word': null,
    'sentence': null,
    'essay': null,
  };
  String? _highlightId;
  bool _isLocating = false;

  List<Word> _wrongWords = [];
  List<Task> _pendingTasks = [];
  List<Task> _historyTasks = [];

  Timer? _refreshTimer;
  String? _lastLoadedClassId;
  bool _appResumed = true; // 2.4.5：后台时不轮询指纹，回到前台补一次比对

  @override
  void initState() {
    super.initState();
    for (final t in _kbTypes) {
      _kbScroll[t] = ScrollController();
    }
    WidgetsBinding.instance.addObserver(this);
    // 2.4.4：首次加载统一由 didChangeDependencies 触发（原先这里与它各触发一次，启动时重复请求两遍）
    // S3：每 10s 拉一次区块指纹（get_rev），只重载变化的那一块
    _refreshTimer = Timer.periodic(const Duration(seconds: 10), (_) {
      if (widget.active && _appResumed) _pollRevs();
    });
  }

  @override
  void didUpdateWidget(covariant StudyScreen oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!oldWidget.active && widget.active && _appResumed) {
      _pollRevs();
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _refreshTimer?.cancel();
    for (final c in _kbScroll.values) {
      c.dispose();
    }
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      final wasPaused = !_appResumed;
      _appResumed = true;
      if (wasPaused && widget.active) _pollRevs();
    } else {
      _appResumed = false;
    }
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final auth = context.read<AuthProvider>();
    final classId = auth.currentClassId;
    if (classId != null &&
        classId.isNotEmpty &&
        classId != _lastLoadedClassId) {
      final switched = _lastLoadedClassId != null;
      _lastLoadedClassId = classId;
      // 切班级：清空上一个班的列表/分页/指纹/高亮，避免串数据
      if (switched) _resetClassState();
      WidgetsBinding.instance.addPostFrameCallback((_) {
        _locateRequestType = _kbTypes[_kbTab];
        _loadAll(initial: true);
      });
    }
  }

  /// 切班级时把上一个班的状态全部清掉（S3：切班级清状态）
  void _resetClassState() {
    for (final t in _kbTypes) {
      _kb[t]!.clear();
      _kbPage[t] = 1;
      _kbHasMore[t] = false;
      _kbLoaded[t] = false;
      _kbLoading[t] = false;
      _counts[t] = 0;
      _lastIds[t] = null;
    }
    _revs.clear();
    _cardKeys.clear();
    _wrongWords = [];
    _pendingTasks = [];
    _historyTasks = [];
    _highlightId = null;
    _isLocating = false;
  }

  void _showLocateHint(String msg) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(
        SnackBar(
          content:
              Text(msg, style: const TextStyle(fontFamily: AppTheme.fontBody)),
          duration: const Duration(milliseconds: 1200),
          behavior: SnackBarBehavior.floating,
        ),
      );
  }

  // ── 对外：搜索命中后由 home_screen 调用 ──
  Future<void> locateWord(String type, String id, String word) async {
    final t = _kbTypes.contains(type) ? type : 'word';
    setState(() {
      _mainTab = 0;
      _kbTab = _kbTypes.indexOf(t);
      _isLocating = true;
      _highlightId = null;
    });
    _showLocateHint('正在定位…');
    final auth = context.read<AuthProvider>();
    final classId = auth.currentClassId;
    if (classId == null || classId.isEmpty) {
      _isLocating = false;
      return;
    }
    if (!_kbLoaded[t]!) {
      await _loadKb(classId, t, reset: true);
    }
    final found = await _ensureContains(classId, t, id);
    if (!mounted) return;
    if (found) {
      _locate(t, id, highlight: true);
    } else {
      _isLocating = false;
      _showLocateHint('未找到该内容');
    }
  }

  // ── 数据加载 ──

  /// 单词/句子/作文统一的缓存序列化字段（Word.fromJson 可完整还原）
  static Map<String, dynamic> _wordToMap(Word w) => {
        'id': w.id,
        'word': w.word,
        'meaning': w.meaning,
        'pos': w.pos,
        'type': w.type,
        'title': w.title,
        'mindmap': w.mindmap,
        'is_wrong': w.isWrong,
        'is_favorite': w.isFavorite,
      };

  Future<void> _loadAll({bool initial = false}) async {
    final auth = context.read<AuthProvider>();
    final classId = auth.currentClassId;
    if (classId == null || classId.isEmpty) return;

    if (initial) {
      // 2.4.4：单词 / 句子 / 作文 / 错题 / 任务 / 元数据全部先读缓存秒开，再后台静默刷新
      bool restored = false;
      for (final t in _kbTypes) {
        final cached = _storage.getCachedKb(classId, t);
        if (cached != null && cached.isNotEmpty) {
          _kb[t] = cached.map((e) => Word.fromJson(e)).toList();
          _kbLoaded[t] = true;
          restored = true;
        }
      }
      final cachedWrong = _storage.getCachedWrongWords(classId);
      if (cachedWrong != null && cachedWrong.isNotEmpty) {
        _wrongWords = cachedWrong
            .map((e) => Word.fromJson(e).copyWith(isWrong: true))
            .toList();
        restored = true;
      }
      final cachedPending = _storage.getCachedTasks(classId, 'pending');
      if (cachedPending != null && cachedPending.isNotEmpty) {
        _pendingTasks = cachedPending.map((e) => Task.fromJson(e)).toList();
        restored = true;
      }
      final cachedHistory = _storage.getCachedTasks(classId, 'history');
      if (cachedHistory != null && cachedHistory.isNotEmpty) {
        _historyTasks = cachedHistory.map((e) => Task.fromJson(e)).toList();
        restored = true;
      }
      final cachedMeta = _storage.getCachedLibraryMeta(classId);
      if (cachedMeta != null) {
        _applyMetaData(cachedMeta);
        restored = true;
      }
      if (restored && mounted) setState(() {});
    }
    _loadMeta(classId);
    _loadKb(classId, _kbTypes[_kbTab], reset: true);
    _loadWrongWords(classId);
    _loadTasks(classId);
  }

  Future<void> _loadMeta(String classId, {bool locate = true}) async {
    try {
      final res = await _api.getLibraryMeta(classId);
      if (!mounted) return;
      final data = res['data'] as Map<String, dynamic>;
      setState(() {
        _applyMetaData(data);
      });
      _storage.cacheLibraryMeta(classId, data);
      if (locate) _maybeAutoLocateCurrent();
    } catch (_) {}
  }

  void _applyMetaData(Map<String, dynamic> data) {
    final c = data['counts'];
    if (c is Map) {
      for (final t in _kbTypes) {
        _counts[t] = (c[t] as num?)?.toInt() ?? (_counts[t] ?? 0);
      }
    }
    final li = data['last_ids'];
    if (li is Map) {
      for (final t in _kbTypes) {
        _lastIds[t] = li[t]?.toString();
      }
    }
  }

  Future<void> _loadKb(String classId, String type,
      {bool reset = false}) async {
    if (_kbLoading[type] == true) return;
    setState(() => _kbLoading[type] = true);
    try {
      final page = reset ? 1 : _kbPage[type]! + 1;
      final res =
          await _api.getWords(classId, page: page, perPage: 100, type: type);
      if (!mounted) return;
      final data = res['data'] as Map<String, dynamic>;
      // 客户端再按类型兜底过滤：即便服务端较旧未按 type 过滤，也不会串板块
      final words = (data['words'] as List)
          .map((w) => Word.fromJson(w as Map<String, dynamic>))
          .where((w) => w.type == type)
          .toList();
      setState(() {
        if (reset) {
          _kb[type] = words;
          _kbPage[type] = 1;
        } else {
          final ids = {for (final w in _kb[type]!) w.id};
          for (final w in words) {
            if (!ids.contains(w.id)) {
              ids.add(w.id);
              _kb[type]!.add(w);
            }
          }
          _kbPage[type] = page;
        }
        _kbHasMore[type] = data['has_more'] ?? false;
        _kbLoaded[type] = true;
        _kbLoading[type] = false;
        _applyMetaData(data);
      });
      // 首屏加载时把 words 指纹记下来：这样第一次轮询就是"真比对"，
      // 不会再出现"启动后 10 秒内变化被当成基线吞掉"的情况。
      final rev = (data['rev'] ?? '').toString();
      if (reset && rev.isNotEmpty) _revs['words'] = rev;
      // 2.4.4：单词/句子/作文都写入缓存（之前只缓存了 word）
      _storage.cacheKb(
        classId,
        type,
        _kb[type]!.map(_wordToMap).toList(),
      );
      _maybeAutoLocateCurrent();
    } catch (e) {
      if (!mounted) return;
      final hasCache = _kb[type]!.isNotEmpty;
      setState(() => _kbLoading[type] = false);
      if (!hasCache) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('加载失败: $e')),
        );
      }
    }
  }

  /// 无感刷新：只拉第一页并按 id 合并，保留已加载的后续页与当前滚动位置。
  /// 这样新增单词会出现在顶部，但不会把用户拉回第一个区块。
  Future<void> _refreshKbFirstPage(String classId, String type) async {
    if (_kbLoading[type] == true) return;
    final controller = _kbScroll[type]!;
    final offset = controller.hasClients ? controller.offset : null;
    final res = await _api.getWords(
      classId,
      page: 1,
      perPage: 100,
      type: type,
    );
    if (!mounted) return;
    final data = res['data'] as Map<String, dynamic>;
    final incoming = (data['words'] as List)
        .map((w) => Word.fromJson(w as Map<String, dynamic>))
        .where((w) => w.type == type)
        .toList();
    final oldById = {for (final w in _kb[type]!) w.id: w};
    final seen = <String>{};
    final merged = <Word>[];
    for (final w in incoming) {
      merged.add(oldById[w.id] ?? w);
      seen.add(w.id);
    }
    for (final w in _kb[type]!) {
      if (!seen.contains(w.id)) merged.add(w);
    }
    setState(() {
      _kb[type] = merged;
      _kbHasMore[type] = data['has_more'] ?? _kbHasMore[type];
      _kbLoaded[type] = true;
      _applyMetaData(data);
    });
    _storage.cacheKb(classId, type, merged.map(_wordToMap).toList());
    if (offset != null && controller.hasClients) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted || !controller.hasClients) return;
        final max = controller.position.maxScrollExtent;
        controller.jumpTo(offset.clamp(0.0, max).toDouble());
      });
    }
  }

  /// S3 轮询：只问指纹（get_rev），哪块变了刷哪块。
  /// 首次调用只记录基线——初次加载已经拉过数据，不重复请求。
  Future<void> _pollRevs() async {
    if (!mounted) return;
    final auth = context.read<AuthProvider>();
    final classId = auth.currentClassId;
    if (classId == null || classId.isEmpty) return;
    if (_isLocating) return;
    try {
      final res = await _api.getRev(classId);
      if (!mounted) return;
      final data = res['data'];
      final rev = (data is Map ? data['rev'] : null) as Map?;
      if (rev == null) return;
      final incoming = <String, String>{
        'words': (rev['words'] ?? '').toString(),
        'tasks': (rev['tasks'] ?? '').toString(),
        'wrong': (rev['wrong'] ?? '').toString(),
        'gallery': (rev['gallery'] ?? '').toString(),
      };
      if (_revs.isEmpty) {
        // 没有任何基线（例如首屏加载没拿到 rev、或刚从连续失败中恢复）：
        // 记下基线并主动同步一次，避免停留在旧数据上。
        _revs.addAll(incoming);
        _loadTasks(classId);
        _loadWrongWords(classId);
        final t = _kbTypes[_kbTab];
        if (_kbLoading[t] != true) _loadKb(classId, t, reset: true);
        return;
      }
      final wordsChanged =
          incoming['words']!.isNotEmpty && incoming['words'] != _revs['words'];
      final tasksChanged =
          incoming['tasks']!.isNotEmpty && incoming['tasks'] != _revs['tasks'];
      final wrongChanged =
          incoming['wrong']!.isNotEmpty && incoming['wrong'] != _revs['wrong'];
      _revs.addAll(incoming);
      if (!wordsChanged && !tasksChanged && !wrongChanged) return;

      if (wrongChanged) _loadWrongWords(classId);
      if (tasksChanged) _loadTasks(classId);
      if (!wordsChanged) return;

      // words 指纹覆盖单词/句子/作文三个板块：别的板块也可能变了，
      // 先标记为过期，用户切过去时再拉最新（否则只剩计数变了、列表不动）
      final type = _kbTypes[_kbTab];
      for (final t in _kbTypes) {
        if (t != type) _kbLoaded[t] = false;
      }
      if (_kbLoading[type] == true) return; // 正在加载，下轮再补
      await _refreshKbFirstPage(classId, type);
    } catch (_) {}
  }

  Future<bool> _ensureContains(String classId, String type, String id) async {
    if (_kb[type]!.any((w) => w.id == id)) return true;
    var page = _kbPage[type]!;
    var hasMore = _kbHasMore[type]!;
    var guard = 0;
    try {
      while (hasMore && guard < 50) {
        guard++;
        page++;
        final res =
            await _api.getWords(classId, page: page, perPage: 100, type: type);
        if (!mounted) return false;
        final data = res['data'] as Map<String, dynamic>;
        final words = (data['words'] as List)
            .map((w) => Word.fromJson(w as Map<String, dynamic>))
            .where((w) => w.type == type)
            .toList();
        setState(() {
          final ids = {for (final w in _kb[type]!) w.id};
          for (final w in words) {
            if (!ids.contains(w.id)) {
              ids.add(w.id);
              _kb[type]!.add(w);
            }
          }
          _kbPage[type] = page;
          _kbHasMore[type] = data['has_more'] ?? false;
        });
        if (_kb[type]!.any((w) => w.id == id)) return true;
        hasMore = _kbHasMore[type]!;
      }
    } catch (_) {}
    return _kb[type]!.any((w) => w.id == id);
  }

  /// 扫描式定位（与旧版单词定位算法一致），作用于指定板块。
  void _locate(String type, String id, {required bool highlight}) {
    final list = _kb[type]!;
    final index = list.indexWhere((w) => w.id == id);
    if (index < 0) {
      _isLocating = false;
      return;
    }
    if (highlight) setState(() => _highlightId = id);
    final controller = _kbScroll[type]!;

    void attempt(int round) {
      if (!mounted) return;
      if (!controller.hasClients) {
        if (round < 30) {
          Future.delayed(const Duration(milliseconds: 100), () {
            if (mounted) attempt(round + 1);
          });
        } else {
          _isLocating = false;
        }
        return;
      }
      final key = _cardKeys[id];
      if (key?.currentContext != null) {
        Scrollable.ensureVisible(
          key!.currentContext!,
          alignment: 0.4,
          duration: const Duration(milliseconds: 350),
          curve: Curves.easeInOut,
        );
        _isLocating = false;
        return;
      }
      final max = controller.position.maxScrollExtent;
      if (max <= 0) {
        _isLocating = false;
        return;
      }
      final n = list.length;
      final avg = n > 0 ? max / n : 100.0;
      final est = (index * avg).clamp(0.0, max);
      double target;
      if (round == 0) {
        target = max;
      } else if (round == 1) {
        target = est;
      } else if (round <= 9) {
        final delta = (round - 1) * 500.0 * (round.isOdd ? 1 : -1);
        target = (est + delta).clamp(0.0, max);
      } else {
        _isLocating = false;
        return;
      }
      controller.jumpTo(target);
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (!mounted) return;
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) attempt(round + 1);
        });
      });
    }

    WidgetsBinding.instance.addPostFrameCallback((_) => attempt(0));
  }

  /// 只有“用户刚切到这个板块 / 刚进学习页 / 刚切班级”才自动定位；轮询刷新不抢滚动位置。
  void _maybeAutoLocateCurrent() {
    final type = _kbTypes[_kbTab];
    if (_locateRequestType != type) return;
    final id = _lastIds[type];
    if (id == null) {
      _locateRequestType = null;
      return;
    }
    if (!_kbLoaded[type]!) return; // 还没加载完，等加载完成时再触发
    _locateRequestType = null;
    final classId = context.read<AuthProvider>().currentClassId;
    // 自动定位也要给提示：卡片高亮，用户手动滑动后自动清除。
    // 目标不在已加载分页里时先补齐，否则会出现“切过去没反应、也没高亮”。
    Future.microtask(() async {
      if (_kb[type]!.any((w) => w.id == id)) {
        _locate(type, id, highlight: true);
        return;
      }
      if (classId != null &&
          classId.isNotEmpty &&
          _kbHasMore[type] == true &&
          _kbLoading[type] != true) {
        final found = await _ensureContains(classId, type, id);
        if (!mounted) return;
        if (found) {
          _locate(type, id, highlight: true);
          return;
        }
      }
      _locate(type, id, highlight: true);
    });
  }

  // ── 错题本 / 任务 ──

  static bool _sameWordList(List<Word> a, List<Word> b) {
    if (a.length != b.length) return false;
    for (var i = 0; i < a.length; i++) {
      if (a[i].id != b[i].id ||
          a[i].isWrong != b[i].isWrong ||
          a[i].word != b[i].word ||
          a[i].meaning != b[i].meaning ||
          a[i].pos != b[i].pos ||
          a[i].type != b[i].type ||
          a[i].title != b[i].title) {
        return false;
      }
    }
    return true;
  }

  static bool _sameTaskList(List<Task> a, List<Task> b) {
    if (a.length != b.length) return false;
    for (var i = 0; i < a.length; i++) {
      final x = a[i], y = b[i];
      if (x.id != y.id ||
          x.status != y.status ||
          x.date != y.date ||
          x.historyDate != y.historyDate ||
          x.isAutoCancelled != y.isAutoCancelled ||
          x.lastOpTimeText != y.lastOpTimeText ||
          x.label != y.label ||
          x.wordCount != y.wordCount) {
        return false;
      }
    }
    return true;
  }

  Future<void> _loadWrongWords(String classId) async {
    try {
      final res = await _api.getWrongWords(classId, perPage: 100);
      final data = res['data'] as Map<String, dynamic>;
      final raw = (data['words'] as List)
          .map((w) => Map<String, dynamic>.from(w as Map))
          .toList();
      final words = raw
          .map((w) => Word.fromJson(w).copyWith(isWrong: true))
          .toList();
      if (!mounted) return;
      if (!_sameWordList(_wrongWords, words)) {
        setState(() => _wrongWords = words);
      }
      _storage.cacheWrongWords(classId, raw);
    } catch (_) {}
  }

  Future<void> _loadTasks(String classId) async {
    try {
      final pendingRes = await _api.getTasks(classId, 'pending');
      final pendingData = pendingRes['data'] as Map<String, dynamic>;
      final pendingRaw = (pendingData['tasks'] as List)
          .map((t) => Map<String, dynamic>.from(t as Map))
          .toList();
      final pending =
          pendingRaw.map((t) => Task.fromJson(t)).toList();
      if (!mounted) return;
      if (!_sameTaskList(_pendingTasks, pending)) {
        setState(() => _pendingTasks = pending);
      }
      _storage.cacheTasks(classId, 'pending', pendingRaw);
      final historyRes = await _api.getTasks(classId, 'history');
      final historyData = historyRes['data'] as Map<String, dynamic>;
      final historyRaw = (historyData['tasks'] as List)
          .map((t) => Map<String, dynamic>.from(t as Map))
          .toList();
      final history = historyRaw.map((t) => Task.fromJson(t)).toList();
      if (!mounted) return;
      if (!_sameTaskList(_historyTasks, history)) {
        setState(() => _historyTasks = history);
      }
      _storage.cacheTasks(classId, 'history', historyRaw);
    } catch (_) {}
  }

  Future<void> _toggleWrong(String classId, Word word) async {
    final newWrong = !word.isWrong;
    try {
      if (word.isWrong) {
        await _api.unmarkWrong(classId, word.id);
      } else {
        await _api.markWrong(classId, word.id, true);
      }
      if (!mounted) return;
      setState(() {
        for (final t in _kbTypes) {
          _kb[t] = [
            for (final w in _kb[t]!)
              if (w.id == word.id) w.copyWith(isWrong: newWrong) else w,
          ];
        }
        if (newWrong) {
          if (!_wrongWords.any((w) => w.id == word.id)) {
            _wrongWords = [word.copyWith(isWrong: true), ..._wrongWords];
          }
        } else {
          _wrongWords = _wrongWords.where((w) => w.id != word.id).toList();
        }
      });
      await _storage.clearClassCaches(classId);
      ScaffoldMessenger.of(context)
        ..hideCurrentSnackBar()
        ..showSnackBar(
          SnackBar(
            content: Text(newWrong ? '已加入错题本' : '已移出错题本',
                style: const TextStyle(fontFamily: AppTheme.fontBody)),
            duration: const Duration(seconds: 1),
            behavior: SnackBarBehavior.floating,
          ),
        );
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('操作失败: $e')),
        );
      }
    }
  }

  Future<void> _showAddDialog(String classId) async {
    String type = _kbTypes[_kbTab];
    final contentCtrl = TextEditingController();
    final meaningCtrl = TextEditingController();
    final posCtrl = TextEditingController();
    final titleCtrl = TextEditingController();
    final formKey = GlobalKey<FormState>();
    bool aiLoading = false;

    await showHandDrawnDialog(
      context: context,
      title: '添加到知识库',
      child: StatefulBuilder(
        builder: (ctx, setLocal) {
          final isWord = type == 'word';
          final isEssay = type == 'essay';

          Widget chip(String t, String label) {
            final active = type == t;
            return GestureDetector(
              onTap: () => setLocal(() => type = t),
              child: Container(
                padding:
                    const EdgeInsets.symmetric(horizontal: 18, vertical: 8),
                decoration: BoxDecoration(
                  color: active ? AppColors.postIt : AppColors.white,
                  borderRadius: AppTheme.wobblySm,
                  border: Border.all(
                      color: AppColors.pencil, width: active ? 2.5 : 2),
                  boxShadow: AppTheme.hardShadowSm,
                ),
                child: Text(
                  label,
                  style: TextStyle(
                    fontFamily: AppTheme.fontBody,
                    fontSize: 16,
                    color: active
                        ? AppColors.pencil
                        : AppColors.pencil.withValues(alpha: 0.6),
                  ),
                ),
              ),
            );
          }

          return Form(
            key: formKey,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              mainAxisSize: MainAxisSize.min,
              children: [
                Row(
                  children: [
                    chip('word', '单词'),
                    const SizedBox(width: 8),
                    chip('sentence', '句子'),
                    const SizedBox(width: 8),
                    chip('essay', '作文'),
                  ],
                ),
                const SizedBox(height: 18),
                if (isEssay) ...[
                  HandDrawnInput(
                    controller: titleCtrl,
                    label: '标题（可选）',
                    hint: '如：My Weekend',
                  ),
                  const SizedBox(height: 14),
                ],
                HandDrawnInput(
                  controller: contentCtrl,
                  label: isWord ? '单词' : (isEssay ? '作文内容（英文）' : '句子（英文）'),
                  hint: isWord ? 'english' : 'English text ...',
                  maxLines: isWord ? 1 : (isEssay ? 5 : 3),
                  validator: (v) =>
                      v == null || v.trim().isEmpty ? '请输入内容' : null,
                ),
                const SizedBox(height: 14),
                HandDrawnInput(
                  controller: meaningCtrl,
                  label: isWord ? '释义' : '中文（直译）',
                  hint: '中文释义',
                  maxLines: isWord ? 2 : 5,
                  validator: (v) =>
                      v == null || v.trim().isEmpty ? '请输入释义' : null,
                ),
                if (isWord) ...[
                  const SizedBox(height: 14),
                  HandDrawnInput(
                    controller: posCtrl,
                    label: '词性（可选）',
                    hint: 'n. / v. / adj.',
                  ),
                ],
                const SizedBox(height: 20),
                HandDrawnButton(
                  label: aiLoading ? '生成中…' : (isWord ? 'AI 补全' : 'AI 直译'),
                  icon: Icons.auto_awesome,
                  isSecondary: true,
                  fullWidth: true,
                  onPressed: aiLoading
                      ? null
                      : () async {
                          final text = contentCtrl.text.trim();
                          if (text.isEmpty) {
                            ScaffoldMessenger.of(ctx).showSnackBar(
                              const SnackBar(content: Text('请先填写内容')),
                            );
                            return;
                          }
                          setLocal(() => aiLoading = true);
                          try {
                            final res =
                                await _api.aiWord(classId, text, type: type);
                            final data = res['data'] as Map<String, dynamic>;
                            meaningCtrl.text =
                                (data['meaning'] ?? '').toString();
                            if (isWord) {
                              posCtrl.text = (data['pos'] ?? '').toString();
                            }
                            final aiMsg =
                                (data['message'] ?? '').toString().trim();
                            if (aiMsg.isNotEmpty && ctx.mounted) {
                              ScaffoldMessenger.of(ctx).showSnackBar(
                                SnackBar(content: Text(aiMsg)),
                              );
                            }
                          } catch (e) {
                            if (ctx.mounted) {
                              ScaffoldMessenger.of(ctx).showSnackBar(
                                SnackBar(content: Text('AI 失败: $e')),
                              );
                            }
                          } finally {
                            setLocal(() => aiLoading = false);
                          }
                        },
                ),
                const SizedBox(height: 12),
                Row(
                  children: [
                    Expanded(
                      child: HandDrawnButton(
                        label: '取消',
                        isSecondary: true,
                        fullWidth: true,
                        onPressed: () => Navigator.pop(ctx),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: HandDrawnButton(
                        label: '添加',
                        fullWidth: true,
                        onPressed: () async {
                          if (!formKey.currentState!.validate()) return;
                          try {
                            await _api.addWord(
                              classId,
                              contentCtrl.text.trim(),
                              meaningCtrl.text.trim(),
                              pos: posCtrl.text.trim(),
                              type: type,
                              title: titleCtrl.text.trim(),
                            );
                            if (ctx.mounted) Navigator.pop(ctx);
                            _loadMeta(classId);
                            _loadKb(classId, type, reset: true);
                            if (mounted) {
                              ScaffoldMessenger.of(context).showSnackBar(
                                const SnackBar(content: Text('添加成功')),
                              );
                            }
                          } catch (e) {
                            if (mounted) {
                              ScaffoldMessenger.of(context).showSnackBar(
                                SnackBar(content: Text('添加失败: $e')),
                              );
                            }
                          }
                        },
                      ),
                    ),
                  ],
                ),
              ],
            ),
          );
        },
      ),
    );
  }

  Future<void> _exportWrongWords(String classId) async {
    try {
      final res = await _api.exportWrongText(classId);
      final text = res['data']['text'] as String;
      if (!mounted) return;
      _showExportDialog('错题本导出', text);
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('$e')),
        );
      }
    }
  }

  void _showExportDialog(String title, String text) {
    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        scrollable: true,
        backgroundColor: AppColors.paper,
        shape: RoundedRectangleBorder(
          borderRadius: AppTheme.wobblyRadius,
          side: const BorderSide(color: AppColors.pencil, width: 2),
        ),
        title: Text(title,
            style: TextStyle(fontFamily: AppTheme.fontHeading, fontSize: 22)),
        content: SizedBox(
          width: double.maxFinite,
          child: TextField(
            readOnly: true,
            maxLines: 15,
            controller: TextEditingController(text: text),
            decoration: const InputDecoration(border: OutlineInputBorder()),
          ),
        ),
        actions: [
          TextButton(
            onPressed: () {
              _copyToClipboard(text);
              Navigator.pop(ctx);
            },
            child: Text('复制',
                style: TextStyle(
                    fontFamily: AppTheme.fontBody, color: AppColors.blue)),
          ),
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: Text('关闭', style: TextStyle(fontFamily: AppTheme.fontBody)),
          ),
        ],
      ),
    );
  }

  void _copyToClipboard(String text) {
    // ignore: depend_on_referenced_packages
    Clipboard.setData(ClipboardData(text: text));
    if (mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
            content: Text('已复制到剪贴板'), duration: Duration(seconds: 2)),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final classId = auth.currentClassId ?? '';

    return Scaffold(
      body: PaperTexture(
        child: Column(
          children: [
            WobblyTabBar(
              tabs: const ['知识库', '错题本', '任务'],
              selectedIndex: _mainTab,
              onTap: _switchMainTab,
            ),
            Expanded(
              child: _mainTab == 0
                  ? _buildLibrary(classId)
                  : _mainTab == 1
                      ? _buildWrongWords(classId)
                      : _buildTasks(classId),
            ),
          ],
        ),
      ),
      floatingActionButton: _mainTab == 0
          ? FloatingActionButton(
              onPressed: () => _showAddDialog(classId),
              backgroundColor: AppColors.pencil,
              shape: RoundedRectangleBorder(
                borderRadius: AppTheme.wobblyRadius,
                side: const BorderSide(color: AppColors.pencil, width: 2),
              ),
              child: const Icon(Icons.add, color: AppColors.white),
            )
          : null,
    );
  }

  void _switchKbTab(int i) {
    if (i == _kbTab) return;
    setState(() {
      _kbTab = i;
      _highlightId = null;
    });
    final classId = context.read<AuthProvider>().currentClassId;
    final type = _kbTypes[i];
    _locateRequestType = type;
    if (classId != null && classId.isNotEmpty) {
      // 2.4.4：切换板块先用缓存秒开，同时后台静默刷新一次（不再只信 7 天前的缓存）
      _loadKb(classId, type, reset: true);
    }
    _maybeAutoLocateCurrent();
  }

  void _switchMainTab(int i) {
    if (i == _mainTab) return;
    setState(() => _mainTab = i);
    // S3：每次进「单词库」都重新定位到该板块最近更新处
    if (i == 0) {
      _locateRequestType = _kbTypes[_kbTab];
      _maybeAutoLocateCurrent();
    }
  }

  Widget _buildLibrary(String classId) {
    return Column(
      children: [
        WobblyTabBar(
          tabs: [
            '单词 ${_counts['word']}',
            '句子 ${_counts['sentence']}',
            '作文 ${_counts['essay']}',
          ],
          selectedIndex: _kbTab,
          onTap: _switchKbTab,
        ),
        Expanded(child: _buildKbList(classId, _kbTypes[_kbTab])),
      ],
    );
  }

  Widget _buildKbList(String classId, String type) {
    final list = _kb[type]!;
    final loading = _kbLoading[type]!;
    if (loading && list.isEmpty) {
      return const Center(
          child: CircularProgressIndicator(color: AppColors.red));
    }
    if (list.isEmpty) {
      return EmptyState(
        message: type == 'word'
            ? '还没有单词，点击右下角添加'
            : (type == 'sentence' ? '还没有句子，点击右下角添加' : '还没有作文，点击右下角添加'),
      );
    }
    return RefreshIndicator(
      onRefresh: () => _loadKb(classId, type, reset: true),
      color: AppColors.red,
      child: NotificationListener<ScrollNotification>(
        onNotification: (notif) {
          if (notif is ScrollStartNotification && notif.dragDetails != null) {
            if (_highlightId != null) {
              setState(() => _highlightId = null);
            }
            _isLocating = false;
          }
          if (notif is ScrollEndNotification &&
              notif.metrics.pixels >= notif.metrics.maxScrollExtent - 100 &&
              _kbHasMore[type]! &&
              !_kbLoading[type]!) {
            _loadKb(classId, type, reset: false);
          }
          return false;
        },
        child: ListView.builder(
          controller: _kbScroll[type],
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(16),
          itemCount: list.length + (_kbHasMore[type]! ? 1 : 0),
          itemBuilder: (ctx, i) {
            if (i >= list.length) {
              return const Padding(
                padding: EdgeInsets.all(16),
                child: Center(
                    child: CircularProgressIndicator(color: AppColors.red)),
              );
            }
            final w = list[i];
            final key = _cardKeys.putIfAbsent(w.id, () => GlobalKey());
            return Container(
              key: key,
              padding: const EdgeInsets.only(bottom: 12),
              child:
                  _buildItemCard(classId, w, highlighted: _highlightId == w.id),
            );
          },
        ),
      ),
    );
  }

  String _typeLabel(String type) =>
      type == 'sentence' ? '句子' : (type == 'essay' ? '作文' : '单词');

  /// 按知识库类型渲染对应卡片（单词/句子/作文）。
  Widget _buildItemCard(String classId, Word w,
      {bool highlighted = false, bool showRemoveButton = false}) {
    if (w.isSentence) {
      return SentenceCard(
        english: w.word,
        meaning: w.meaning,
        isWrong: w.isWrong,
        showRemoveButton: showRemoveButton,
        highlight: highlighted,
        onToggleWrong: () => _toggleWrong(classId, w),
      );
    }
    if (w.isEssay) {
      return EssayCard(
        english: w.word,
        title: w.title,
        isWrong: w.isWrong,
        showRemoveButton: showRemoveButton,
        highlight: highlighted,
        hasMindmap: w.hasMindmap,
        onToggleWrong: () => _toggleWrong(classId, w),
        onTap: () => Navigator.push(
          context,
          MaterialPageRoute(builder: (_) => EssayDetailScreen(essay: w)),
        ),
      );
    }
    return WordCard(
      word: w.word,
      meaning: w.meaning,
      pos: w.pos,
      isWrong: w.isWrong,
      showRemoveButton: showRemoveButton,
      highlight: highlighted,
      onToggleWrong: () => _toggleWrong(classId, w),
      classId: classId,
      wordId: w.id,
    );
  }

  Widget _buildWrongWords(String classId) {
    if (_wrongWords.isEmpty) {
      return RefreshIndicator(
        onRefresh: () => _loadWrongWords(classId),
        color: AppColors.red,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          children: const [
            SizedBox(height: 160),
            EmptyState(message: '错题本为空', icon: Icons.check_circle_outline),
          ],
        ),
      );
    }
    return Column(
      children: [
        Padding(
          padding: const EdgeInsets.all(16),
          child: HandDrawnButton(
            label: '复制导出文本',
            icon: Icons.copy,
            isSecondary: true,
            fullWidth: true,
            onPressed: () => _exportWrongWords(classId),
          ),
        ),
        Expanded(
          child: RefreshIndicator(
            onRefresh: () => _loadWrongWords(classId),
            color: AppColors.red,
            child: ListView.builder(
              physics: const AlwaysScrollableScrollPhysics(),
              padding: const EdgeInsets.symmetric(horizontal: 16),
              itemCount: _wrongWords.length,
              itemBuilder: (ctx, i) {
                final w = _wrongWords[i];
                return Padding(
                  padding: const EdgeInsets.only(bottom: 12),
                  child: _buildItemCard(classId, w, showRemoveButton: true),
                );
              },
            ),
          ),
        ),
      ],
    );
  }

  Widget _buildTasks(String classId) {
    return Column(
      children: [
        WobblyTabBar(
          tabs: const ['进行中', '历史'],
          selectedIndex: _taskTab,
          onTap: (i) => setState(() => _taskTab = i),
        ),
        // 历史：先选日期（按日期归并，手机窄屏用横向日期条代替桌面日历）
        if (_taskTab == 1) _buildHistoryDateStrip(),
        Expanded(
          child: _taskTab == 0
              ? _buildTaskList(classId, _pendingTasks, 'pending')
              : _buildHistoryByDate(classId),
        ),
      ],
    );
  }

  /// 历史任务涉及的全部日期（倒序）
  List<String> _historyDates() {
    final set = <String>{};
    for (final t in _historyTasks) {
      if (t.historyDate.isNotEmpty) set.add(t.historyDate);
    }
    final list = set.toList()..sort((a, b) => b.compareTo(a));
    return list;
  }

  /// 横向日期条：选中某天后，下方才列出该天的任务（与 Web 端一致）
  Widget _buildHistoryDateStrip() {
    final dates = _historyDates();
    if (dates.isEmpty) return const SizedBox.shrink();
    return SizedBox(
      height: 54,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
        itemCount: dates.length,
        separatorBuilder: (_, __) => const SizedBox(width: 8),
        itemBuilder: (ctx, i) {
          final d = dates[i];
          final selected = d == _historyDate;
          final md = d.length >= 10 ? d.substring(5) : d; // 只显示 MM-DD
          final weekdays = ['一', '二', '三', '四', '五', '六', '日'];
          String wd = '';
          try {
            final dt = DateTime.parse(d);
            wd = ' 周${weekdays[dt.weekday - 1]}';
          } catch (_) {}
          return GestureDetector(
            onTap: () => setState(() => _historyDate = selected ? '' : d),
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 14),
              alignment: Alignment.center,
              decoration: BoxDecoration(
                color: selected ? AppColors.pencil : AppColors.white,
                border: Border.all(color: AppColors.pencil, width: 2),
                borderRadius: AppTheme.wobblyRadius,
                boxShadow: selected
                    ? null
                    : const [
                        BoxShadow(
                            color: AppColors.pencil,
                            offset: Offset(2, 2),
                            blurRadius: 0)
                      ],
              ),
              child: Text(
                '$md$wd',
                style: TextStyle(
                  fontFamily: AppTheme.fontBody,
                  fontSize: 15,
                  color: selected ? AppColors.white : AppColors.pencil,
                ),
              ),
            ),
          );
        },
      ),
    );
  }

  /// 历史任务：未选日期时提示先选；选了才列任务
  Widget _buildHistoryByDate(String classId) {
    if (_historyTasks.isEmpty) {
      return const EmptyState(message: '没有历史任务', icon: Icons.task_outlined);
    }
    if (_historyDate.isEmpty) {
      return const EmptyState(
        message: '先在上方选择日期，再选择任务',
        icon: Icons.event_outlined,
      );
    }
    final list =
        _historyTasks.where((t) => t.historyDate == _historyDate).toList();
    if (list.isEmpty) {
      return const EmptyState(message: '这一天没有任务', icon: Icons.task_outlined);
    }
    return _buildTaskList(classId, list, 'history');
  }

  Widget _buildTaskList(String classId, List<Task> tasks, String type) {
    if (tasks.isEmpty) {
      return EmptyState(
        message: type == 'pending' ? '没有进行中的任务' : '没有历史任务',
        icon: Icons.task_outlined,
      );
    }
    return RefreshIndicator(
      onRefresh: () => _loadTasks(classId),
      child: ListView.builder(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(16),
        itemCount: tasks.length,
        itemBuilder: (ctx, i) {
          final t = tasks[i];
          final isHistory = type == 'history';
          final isDone = t.status == 'completed';
          final isAuto = t.isAutoCancelled;
          final IconData icon = type == 'pending'
              ? Icons.play_circle
              : (isDone
                  ? Icons.check_circle
                  : (isAuto ? Icons.event_busy : Icons.cancel));
          final Color iconColor = type == 'pending'
              ? AppColors.blue
              : (isDone
                  ? AppColors.pencil.withValues(alpha: 0.4)
                  : (isAuto
                      ? const Color(0xFFB87500)
                      : AppColors.pencil.withValues(alpha: 0.3)));
          final Color chipBg = isDone
              ? AppColors.blue.withValues(alpha: 0.12)
              : (isAuto ? const Color(0xFFFFF4E0) : AppColors.oldPaper);
          final Color chipFg = isDone
              ? AppColors.blue
              : (isAuto ? const Color(0xFFB87500) : AppColors.muted);
          return Padding(
            padding: const EdgeInsets.only(bottom: 12),
            child: HandDrawnCard(
              onTap: () async {
                await Navigator.push(
                  context,
                  MaterialPageRoute(
                    builder: (_) => TaskDetailScreen(
                      classId: classId,
                      taskId: t.id,
                      taskLabel: t.label,
                    ),
                  ),
                );
                _loadTasks(classId);
              },
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Icon(icon, size: 28, color: iconColor),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          t.label.isNotEmpty ? t.label : '未命名任务',
                          style: TextStyle(
                              fontFamily: AppTheme.fontHeading, fontSize: 20),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                      if (isHistory) ...[
                        Container(
                          padding: const EdgeInsets.symmetric(
                              horizontal: 8, vertical: 3),
                          decoration: BoxDecoration(
                            color: chipBg,
                            borderRadius: AppTheme.wobblyRadius,
                            border:
                                Border.all(color: AppColors.pencil, width: 1),
                          ),
                          child: Text(
                            t.statusLabel,
                            style: TextStyle(
                              fontFamily: AppTheme.fontBody,
                              fontSize: 11,
                              color: chipFg,
                            ),
                          ),
                        ),
                        const SizedBox(width: 6),
                      ],
                      Container(
                        padding: const EdgeInsets.symmetric(
                            horizontal: 10, vertical: 4),
                        decoration: BoxDecoration(
                          color: AppColors.postIt,
                          borderRadius: AppTheme.wobblyRadius,
                          border: Border.all(color: AppColors.pencil),
                        ),
                        child: Text(
                          '${t.wordCount}词',
                          style: TextStyle(
                              fontFamily: AppTheme.fontBody, fontSize: 14),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 8),
                  Text(
                    isHistory ? '最后操作 ${t.lastOpTimeText}' : t.date,
                    style: TextStyle(
                      fontFamily: AppTheme.fontBody,
                      fontSize: 15,
                      color: AppColors.pencil.withValues(alpha: 0.5),
                    ),
                  ),
                  if (isHistory && t.date.isNotEmpty && t.date != t.historyDate)
                    Text(
                      '任务日期 ${t.date}',
                      style: TextStyle(
                        fontFamily: AppTheme.fontBody,
                        fontSize: 13,
                        color: AppColors.pencil.withValues(alpha: 0.35),
                      ),
                    )
                  else if (!isHistory &&
                      t.updatedAt != null &&
                      t.updatedAt!.isNotEmpty)
                    Text(
                      '更新于 ${t.updatedAt}',
                      style: TextStyle(
                        fontFamily: AppTheme.fontBody,
                        fontSize: 13,
                        color: AppColors.pencil.withValues(alpha: 0.3),
                      ),
                    ),
                ],
              ),
            ),
          );
        },
      ),
    );
  }
}
