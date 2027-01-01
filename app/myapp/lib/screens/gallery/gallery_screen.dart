import 'dart:async';
import 'dart:io';
import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/foundation.dart';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter_image_compress/flutter_image_compress.dart';
import 'package:video_compress/video_compress.dart';
import 'package:flutter_staggered_grid_view/flutter_staggered_grid_view.dart';
import 'package:motion_photos/motion_photos.dart';
import 'package:path_provider/path_provider.dart';
import 'package:provider/provider.dart';
import 'package:visibility_detector/visibility_detector.dart';
import 'package:video_player/video_player.dart';
import '../../models/gallery_item.dart';
import '../../providers/auth_provider.dart';
import '../../services/api_service.dart';
import '../../services/media_cache.dart';
import '../../services/storage_service.dart';
import '../../theme/app_theme.dart';
import '../../widgets/hand_drawn.dart';

/// 2.4.5：图集缓存恢复时的分页位置与「还有下一页」。
/// 旧版缓存没有分页元数据时，按每页 50 条推算已加载到第几页，并优先用总条数判断是否还能继续加载。
({int page, bool hasMore}) galleryPagingFromCache({
  required int itemCount,
  int? total,
  int? cachedPage,
  bool? cachedHasMore,
}) {
  const pageSize = 50;
  final inferred = itemCount <= 0 ? 1 : (itemCount + pageSize - 1) ~/ pageSize;
  final page = (cachedPage != null && cachedPage > 0) ? cachedPage : inferred;
  final bool hasMore;
  if (total != null && total >= 0) {
    hasMore = itemCount < total;
  } else {
    hasMore = cachedHasMore ?? false;
  }
  return (page: page, hasMore: hasMore);
}

class GalleryScreen extends StatefulWidget {
  /// 从全局搜索跳转时传入：加载完成后自动定位这条图集
  final String? openItemId;

  /// 搜索页已经拿到的完整图集项：先直接展示，避免跳转后空白/等分页
  final GalleryItem? focusItem;

  /// 主页搜索切到画廊 Tab 时，通过它传递要定位的图集项
  final ValueListenable<GalleryItem?>? focusListenable;

  /// 通知外层顶部栏图集总数（放在班级名后面）
  final ValueChanged<int>? onCountChanged;

  /// 2.4.4：当前是否正在显示这个 Tab（非显示时不轮询，省流量）
  final bool active;

  const GalleryScreen({
    super.key,
    this.openItemId,
    this.focusItem,
    this.focusListenable,
    this.onCountChanged,
    this.active = true,
  });

  @override
  State<GalleryScreen> createState() => _GalleryScreenState();
}

class _GalleryScreenState extends State<GalleryScreen> with WidgetsBindingObserver {
  static const _allowedExts = [
    'jpg',
    'jpeg',
    'png',
    'webp',
    'gif',
    'mp4',
    'mov'
  ];
  final _api = ApiService();
  final _storage = StorageService();
  List<GalleryItem> _items = [];
  int _total = 0; // 服务端返回的图集总数（不受分页 50 条限制）
  bool _loading = false;
  int _page = 1;
  bool _hasMore = false;

  Timer? _refreshTimer;
  String _galleryRev = ''; // 图集区块指纹：只有变化时才重新拉取
  bool _revPolling = false;
  bool _remoteFetching = false;
  bool _appResumed = true; // 2.4.5：后台时不轮询指纹，回到前台再比对一次
  final _gridController = ScrollController();
  final Map<String, GlobalKey> _cardKeys = {};
  String? _highlightId;
  String? _focusLoadingId;
  int _focusLoadPages = 0;
  bool _firstLoadDone = false;
  bool _remoteLoadDone = false;
  GalleryItem? _externalFocusItem;

  // 排序（搜索统一走主界面搜索，这里只保留排序）
  String _order = 'desc'; // desc=最新在前
  bool _videoPreview = true; // 班级设置：图集视频是否小窗预览

  /// 排序后的展示列表
  List<GalleryItem> get _shownItems {
    final list = _items.toList();
    list.sort((a, b) => _order == 'asc'
        ? a.uploadedAt.compareTo(b.uploadedAt)
        : b.uploadedAt.compareTo(a.uploadedAt));
    return list;
  }

  Widget _buildSortButton() {
    return OutlinedButton.icon(
      onPressed: () =>
          setState(() => _order = _order == 'desc' ? 'asc' : 'desc'),
      icon: Icon(
        _order == 'desc' ? Icons.south_rounded : Icons.north_rounded,
        size: 16,
      ),
      label: Text(
        _order == 'desc' ? '最新' : '最早',
        style: AppTheme.bodyStyle.copyWith(
          fontSize: 13,
          color: AppColors.pencil,
        ),
      ),
      style: OutlinedButton.styleFrom(
        side: const BorderSide(color: AppColors.pencil, width: 2),
        shape: RoundedRectangleBorder(borderRadius: AppTheme.wobblySm),
        foregroundColor: AppColors.pencil,
        backgroundColor: AppColors.white,
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 12),
      ),
    );
  }

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    widget.focusListenable?.addListener(_onExternalFocus);
    final focus = widget.focusItem;
    if (focus != null) {
      _items = [focus];
      _openedInitialId = focus.id;
      _highlightId = focus.id;
      _firstLoadDone = true;
      _remoteLoadDone = true;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _notifyCount();
      });
    }
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      await _loadGallery();
      if (mounted) setState(() => _firstLoadDone = true);
    });
    // S3：10 秒轮询指纹，图集没变就不动列表（不再整表替换导致卡片闪动/滚动跳）
    _refreshTimer = Timer.periodic(const Duration(seconds: 10), (_) {
      if (widget.active && _appResumed) _pollRev();
    });
  }

  @override
  void didUpdateWidget(covariant GalleryScreen oldWidget) {
    super.didUpdateWidget(oldWidget);
    // 切回图集 Tab：立刻比对一次指纹（没变则零列表/图片请求）
    if (!oldWidget.active && widget.active && _appResumed) {
      _pollRev();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      final wasPaused = !_appResumed;
      _appResumed = true;
      // 回到前台补一次指纹比对（后台期间暂停轮询）
      if (wasPaused && widget.active) _pollRev();
    } else {
      _appResumed = false;
    }
  }

  /// 拉一次指纹作为基线（不拉列表/图片）
  Future<void> _primeRev(String classId) async {
    try {
      final res = await _api.getRev(classId);
      if (!mounted) return;
      final data = res['data'];
      final rev = (data is Map ? data['rev'] : null) as Map?;
      final galleryRev = (rev?['gallery'] ?? '').toString();
      if (galleryRev.isNotEmpty) {
        _galleryRev = galleryRev;
        await _storage.cacheGalleryRev(classId, galleryRev);
      }
    } catch (_) {}
  }

  Future<void> _pollRev() async {
    if (_revPolling) return;
    final auth = context.read<AuthProvider>();
    final classId = auth.currentClassId;
    if (classId == null || classId.isEmpty) return;
    _revPolling = true;
    try {
      final res = await _api.getRev(classId);
      if (!mounted) return;
      final data = res['data'];
      final rev = (data is Map ? data['rev'] : null) as Map?;
      final galleryRev = (rev?['gallery'] ?? '').toString();
      if (galleryRev.isEmpty) return;
      if (_galleryRev.isEmpty) {
        // 首次拿到基线：列表为空才需要拉一次，否则仅记录指纹
        _galleryRev = galleryRev;
        await _storage.cacheGalleryRev(classId, galleryRev);
        if (_items.isEmpty) {
          await _loadGalleryRemote(classId, reset: true);
        }
        return;
      }
      if (galleryRev == _galleryRev) return;
      // 只有指纹变化才重新拉第一页列表（图片走磁盘缓存，不会重新下载）
      final ok = await _loadGalleryRemote(classId, reset: true);
      if (ok && mounted) {
        _galleryRev = galleryRev;
        await _storage.cacheGalleryRev(classId, galleryRev);
      }
    } catch (_) {
    } finally {
      _revPolling = false;
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    widget.focusListenable?.removeListener(_onExternalFocus);
    _refreshTimer?.cancel();
    _gridController.dispose();
    super.dispose();
  }

  Future<void> _loadGallery({bool reset = true, bool force = false}) async {
    final auth = context.read<AuthProvider>();
    final classId = auth.currentClassId;
    if (classId == null || classId.isEmpty) return;

    // 2.4.5：加载更多必须真正走网络分页。
    // 2.4.4 的缓存快捷返回误拦了 reset:false，缓存存在时第二页永远拉不到，
    // 表现为「只能看到一部分图片，滑到底也加载不了、无法继续下滑」。
    if (!reset) {
      if (_loading || _remoteFetching) return;
      await _loadGalleryRemote(classId, reset: false);
      return;
    }

    final cached = _storage.getCachedGallery(classId);
    final hasCache = cached != null && cached.isNotEmpty;
    if (hasCache) {
      final cachedTotal = _storage.getCachedGalleryTotal(classId);
      final restored = _ensureFocus(
        cached.map((e) => GalleryItem.fromJson(e)).toList(),
      );
      final paging = galleryPagingFromCache(
        // 用缓存里实际的分页条数推算，避免临时加入的 focus 项把页码算大、跳过一页
        itemCount: cached.length,
        total: cachedTotal,
        cachedPage: _storage.getCachedGalleryPage(classId),
        cachedHasMore: _storage.getCachedGalleryHasMore(classId),
      );
      _galleryRev = _storage.getCachedGalleryRev(classId) ?? '';
      setState(() {
        _items = restored;
        _total = cachedTotal ?? restored.length;
        _page = paging.page;
        _hasMore = cachedTotal != null
            ? restored.length < cachedTotal
            : paging.hasMore;
        _loading = false;
        _remoteLoadDone = true;
      });
      _notifyCount();
      // 下拉刷新 / 刚上传完：强制拉一次第一页（并合并保留已加载的后续页）
      if (force) {
        final ok = await _loadGalleryRemote(classId, reset: true);
        if (ok && mounted) await _primeRev(classId);
        return;
      }
      // 先展示缓存（含续滑分页信息），再只问一次 get_rev：没变化不拉列表、不占流量
      if (_galleryRev.isNotEmpty) {
        _pollRev();
      } else {
        // 旧版缓存没有指纹：拉一次列表建立基线（之后都走指纹比对）
        _loadGalleryRemote(classId, reset: true).then((ok) {
          if (ok && mounted) _primeRev(classId);
        });
      }
      return;
    }

    setState(() => _loading = true);
    try {
      final res = await _api.getGallery(classId, page: 1);
      final data = res['data'] as Map<String, dynamic>;
      final items = (data['items'] as List)
          .map((e) => GalleryItem.fromJson(e as Map<String, dynamic>))
          .toList();
      setState(() {
        _items = _ensureFocus(items);
        _page = 1;
        _hasMore = data['has_more'] == true;
        final apiTotal = _readTotal(data);
        if (apiTotal != null) {
          _total = apiTotal;
          _hasMore = _items.length < apiTotal;
        } else {
          _total = _items.length;
        }
        if (data['video_preview'] is bool)
          _videoPreview = data['video_preview'] as bool;
        _loading = false;
        _remoteLoadDone = true;
      });
      _notifyCount();
      _storage.cacheGallery(
        classId,
        _items.map((e) => e.toCacheJson()).toList(),
        total: _total,
        page: _page,
        hasMore: _hasMore,
      );
      MediaCache.maybeEnforceLimit();
      _primeRev(classId);
    } catch (e) {
      setState(() {
        _loading = false;
        _remoteLoadDone = true;
      });
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text('加载失败: $e')));
      }
    }
  }

  /// 网络拉取图集：reset=true 刷新第一页（合并保留已加载的后续页），reset=false 追加下一页。
  /// 有缓存时用于后台静默刷新/续滑加载，失败静默忽略，保留缓存数据。
  Future<bool> _loadGalleryRemote(String classId, {bool reset = true}) async {
    if (_remoteFetching) return false;
    _remoteFetching = true;
    try {
      final oldPage = _page;
      final page = reset ? 1 : oldPage + 1;
      final res = await _api.getGallery(classId, page: page);
      final data = res['data'] as Map<String, dynamic>;
      final items = (data['items'] as List)
          .map((e) => GalleryItem.fromJson(e as Map<String, dynamic>))
          .toList();
      if (!mounted) return false;
      final keepOffset =
          reset && _gridController.hasClients ? _gridController.offset : null;
      setState(() {
        if (reset) {
          _items = _mergeItems(_ensureFocus(items));
          // 合并保留了之前已加载的后续页时，页码保持旧值，避免重复拉第 2 页
          _page = oldPage > 1 && _items.length > items.length ? oldPage : 1;
        } else {
          final existingIds = {for (final e in _items) e.id};
          for (final e in items) {
            if (!existingIds.contains(e.id)) {
              existingIds.add(e.id);
              _items.add(e);
            }
          }
          _page = page;
        }
        final apiTotal = _readTotal(data);
        if (apiTotal != null) {
          _total = apiTotal;
          // 以「已加载条数 < 服务端总数」判断还能不能继续下滑加载，分页元数据更可靠
          _hasMore = _items.length < apiTotal;
        } else {
          if (reset) _total = _items.length;
          _hasMore = data['has_more'] == true;
        }
        if (data['video_preview'] is bool)
          _videoPreview = data['video_preview'] as bool;
        _loading = false;
        _remoteLoadDone = true;
      });
      _notifyCount();
      if (keepOffset != null) {
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (!mounted || !_gridController.hasClients) return;
          final max = _gridController.position.maxScrollExtent;
          _gridController.jumpTo(keepOffset.clamp(0.0, max).toDouble());
        });
      }
      _storage.cacheGallery(
        classId,
        _items.map((e) => e.toCacheJson()).toList(),
        total: _total,
        page: _page,
        hasMore: _hasMore,
      );
      MediaCache.maybeEnforceLimit();
      return true;
    } catch (_) {
      // 静默刷新/加载更多失败：保留已有数据，下次滚动到底还能重试
      if (mounted) setState(() => _remoteLoadDone = true);
      return false;
    } finally {
      _remoteFetching = false;
    }
  }

  /// 刷新合并（S3）：按 id 复用未变化的旧对象，避免整表替换造成卡片重建/滚动跳动。
  /// 服务端顺序是「新的在前」，直接沿用；已加载的后续分页保持原顺序附在末尾。
  List<GalleryItem> _mergeItems(List<GalleryItem> incoming) {
    final oldById = {for (final e in _items) e.id: e};
    final merged = <GalleryItem>[];
    for (final item in incoming) {
      final old = oldById.remove(item.id);
      merged.add(old != null && _sameGalleryItem(old, item) ? old : item);
    }
    // 只加载过一页时以服务端为准（删掉的条目要消失）；多页时才保留没重拉的后续页
    if (_page > 1) merged.addAll(oldById.values);
    return merged;
  }

  static bool _sameGalleryItem(GalleryItem a, GalleryItem b) {
    return a.id == b.id &&
        a.imageUrl == b.imageUrl &&
        a.thumbUrl == b.thumbUrl &&
        a.description == b.description &&
        a.uploadedAt == b.uploadedAt &&
        a.isVideo == b.isVideo &&
        a.isGif == b.isGif &&
        a.isLive == b.isLive &&
        a.liveVideoUrl == b.liveVideoUrl &&
        a.width == b.width &&
        a.height == b.height &&
        a.compressing == b.compressing &&
        a.compressionStatus == b.compressionStatus;
  }

  Future<void> _pickAndUploadMedia() async {
    FilePickerResult? result;
    try {
      // 2.4.3：用 custom + allowedExtensions（Android 侧走标准的 */* + EXTRA_MIME_TYPES），
      // 旧的 FileType.media 会传非标准 MIME "image/*,video/*"，部分机型文件管理器处理异常。
      result = await FilePicker.platform.pickFiles(
        type: FileType.custom,
        allowedExtensions: _allowedExts,
        allowMultiple: true,
      );
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('打开文件选择器失败，请重试')),
        );
      }
      return;
    }
    if (result == null) return;
    final pending = <GalleryPendingFile>[];
    for (final f in result.files) {
      final path = f.path;
      if (path == null) continue;
      final ext = f.name.split('.').last.toLowerCase();
      if (!_allowedExts.contains(ext)) {
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(content: Text('已跳过不支持的文件：${f.name}')),
          );
        }
        continue;
      }
      final isVideo = ext == 'mp4' || ext == 'mov';
      final isGif = ext == 'gif';
      File? liveVideo;
      if (!isVideo && !isGif) {
        liveVideo = await _extractLiveVideo(path);
      }
      pending.add(GalleryPendingFile(
        file: File(path),
        name: f.name,
        isVideo: isVideo,
        isGif: isGif,
        liveVideo: liveVideo,
      ));
    }
    if (pending.isEmpty || !mounted) return;
    final outcome = await Navigator.push<_GalleryUploadOutcome>(
      context,
      MaterialPageRoute(
        builder: (_) => GalleryUploadReviewPage(files: pending),
      ),
    );
    if (outcome != null) {
      if (outcome.uploaded > 0) {
        _loadGallery(reset: true, force: true);
      }
      if (mounted && (outcome.cancelled > 0 || outcome.failed > 0)) {
        var msg = '已上传 ${outcome.uploaded} 个，已取消 ${outcome.cancelled} 个';
        if (outcome.failed > 0) msg += '，失败 ${outcome.failed} 个';
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(msg)),
        );
      }
    }
  }

  Future<File?> _extractLiveVideo(String path) async {
    try {
      final motion = MotionPhotos(path);
      if (!await motion.isMotionPhoto()) return null;
      final dir = await getTemporaryDirectory();
      return await motion.getMotionVideoFile(
        dir,
        fileName: 'lw_live_${DateTime.now().millisecondsSinceEpoch}.mp4',
      );
    } catch (_) {
      return null;
    }
  }

  void _viewImage(GalleryItem item) {
    // 2.4.4：详情页自己负责编辑/删除并同步磁盘缓存，这里只同步图集页内存列表
    Navigator.push(
      context,
      MaterialPageRoute(
        builder: (_) => GalleryViewerScreen(
          item: item,
          onUpdated: (updated) {
            if (!mounted) return;
            setState(() {
              _items = _items
                  .map((e) => e.id == updated.id ? updated : e)
                  .toList();
            });
          },
          onDeleted: (id) {
            if (!mounted) return;
            setState(() {
              _items.removeWhere((e) => e.id == id);
              if (_total > 0) _total--;
              _hasMore = _total > _items.length;
            });
            _notifyCount();
          },
        ),
      ),
    );
  }

  void _notifyCount() {
    // 2.4.4：优先用服务端 total；未拿到前退回当前已加载条数
    widget.onCountChanged?.call(_total > 0 ? _total : _items.length);
  }

  /// 从接口返回读取总数（服务端 get_gallery 带 total 字段）
  static int? _readTotal(Map<String, dynamic> data) {
    final t = data['total'];
    if (t is num && t >= 0) return t.toInt();
    return null;
  }

  void _clearHighlight() {
    if (_highlightId == null || !mounted) return;
    setState(() => _highlightId = null);
  }

  List<GalleryItem> _ensureFocus(List<GalleryItem> list) {
    final focus = widget.focusItem ?? _externalFocusItem;
    if (focus == null) return list;
    if (list.any((e) => e.id == focus.id)) return list;
    return [focus, ...list];
  }

  void _onExternalFocus() {
    final item = widget.focusListenable?.value;
    if (item == null) return;
    _externalFocusItem = item;
    _focusExternalItem(item);
  }

  void _focusExternalItem(GalleryItem item) {
    setState(() {
      _items = [
        item,
        ..._items.where((e) => e.id != item.id),
      ];
      _openedInitialId = item.id;
      _highlightId = item.id;
      _firstLoadDone = true;
      _remoteLoadDone = true;
    });
    _notifyCount();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      if (_gridController.hasClients) _gridController.jumpTo(0);
      final ctx = _cardKey(item.id).currentContext;
      if (ctx != null) {
        Scrollable.ensureVisible(
          ctx,
          alignment: 0.2,
          duration: const Duration(milliseconds: 300),
        );
      }
    });
  }

  /// 瀑布流卡片比例：服务端有真实宽高就用真实比例，旧数据回退到 4:3 / 16:9。
  double _itemAspect(GalleryItem item) {
    if (item.width > 0 && item.height > 0) {
      return (item.width / item.height).clamp(0.6, 1.8);
    }
    return item.isVideo ? 16 / 9 : 4 / 3;
  }

  String? _openedInitialId;
  GlobalKey _cardKey(String id) => _cardKeys.putIfAbsent(id, () => GlobalKey());

  /// 图集网格媒体：图片优先用缩略图（省流量），视频用首帧图；压缩中不拦截播放。
  Widget _buildGridMedia(GalleryItem item) {
    if (item.isVideo) {
      if (item.thumbUrl.isNotEmpty) {
        return _VideoThumbView(
          thumbUrl: item.thumbUrl,
          videoUrl: item.imageUrl,
        );
      }
      if (_videoPreview) return _VideoThumbnail(videoUrl: item.imageUrl);
      return Container(
        color: AppColors.oldPaper,
        child: const Center(
          child: Icon(Icons.videocam, size: 40, color: AppColors.muted),
        ),
      );
    }
    if (item.isGif) {
      return _GifThumbnail(imageUrl: item.imageUrl);
    }
    // 2.4.3：列表优先加载 480px 缩略图（服务端 ?thumb=1 懒生成并缓存），点开大图再加载原图
    final displayUrl = item.thumbUrl.isNotEmpty ? item.thumbUrl : item.imageUrl;
    return CachedNetworkImage(
      imageUrl: displayUrl,
      cacheKey: MediaCache.keyOf(displayUrl),
      cacheManager: MediaCache.manager,
      httpHeaders: MediaCache.authHeaders,
      fit: BoxFit.cover,
      memCacheWidth: 520,
      placeholder: (_, __) => Container(
        color: AppColors.oldPaper,
        child: const Center(
          child: CircularProgressIndicator(color: AppColors.red, strokeWidth: 2),
        ),
      ),
      errorWidget: (_, __, ___) => Container(
        color: AppColors.oldPaper,
        child: const Center(
          child: Icon(Icons.broken_image, size: 40, color: AppColors.muted),
        ),
      ),
    );
  }

  /// 从全局搜索跳转进来：自动定位并高亮目标卡片，不直接打开详情。
  void _maybeOpenInitial() {
    final id = widget.openItemId;
    if (id == null || id.isEmpty || _openedInitialId == id) return;
    if (!_firstLoadDone || !_remoteLoadDone) return;
    final idx = _items.indexWhere((e) => e.id == id);
    if (idx < 0) {
      if (_hasMore && _focusLoadingId != id && _focusLoadPages < 300) {
        _focusLoadingId = id;
        _focusLoadPages++;
        _loadGallery(reset: false).whenComplete(() {
          if (mounted && _focusLoadingId == id) _focusLoadingId = null;
        });
      } else if (!_hasMore && _focusLoadingId != '__not_found__') {
        _focusLoadingId = '__not_found__';
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('这条图集已不存在或已被删除')),
        );
      }
      return;
    }

    _openedInitialId = id;
    setState(() => _highlightId = id);
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      if (!mounted) return;
      // 逐视口向下推进，直到目标卡片真正挂载再 ensureVisible（不依赖任何行高假设）。
      // 硬超时：_scrollToCard 内部可能卡在分页加载上，不能让用户干等
      final ok = await Future.any<bool>([
        _scrollToCard(id, alignment: 0.28),
        Future<bool>.delayed(const Duration(milliseconds: 3800), () => false),
      ]);
      if (!mounted) return;
      if (!ok) {
        // 2.3.x：定位失败 → 直接打开该图片/视频详情。
        // 依次尝试：已加载列表 → 搜索页传来的完整对象（focusItem）。
        // 这样即使图集有几千条、目标还没分页加载到，也能立刻看到内容。
        final item =
            _items.where((e) => e.id == id).firstOrNull ?? widget.focusItem;
        setState(() => _highlightId = null);
        if (item != null) {
          _viewImage(item);
        } else {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(content: Text('未能定位到这条图集，可能已被删除')),
          );
        }
        return;
      }
      Future.delayed(const Duration(seconds: 3), () {
        if (mounted && _highlightId == id) setState(() => _highlightId = null);
      });
    });
  }

  /// 把指定 id 的卡片滚动到可见位置。
  ///
  /// 瀑布流里靠后的卡片未被构建时 `currentContext` 为 null，`ensureVisible` 会静默失败，
  /// 这就是「靠上能定位、靠下定位不到」的直接原因。这里用「按视口步进」逼近：
  /// 每一步向下滚约 0.85 屏，等一帧让新卡片挂载，再检查目标是否已构建。
  /// 全程不假设行高，因此对任意宽高比、任意列数都成立。
  /// 滚动定位到指定卡片。返回是否成功定位。
  /// 2.2.x 修复两点：
  ///   ① 竞态：到底后调 _loadGallery，若它正在加载会直接返回，而这里不知道，
  ///      立刻 continue 再次判定「到底」→ 瞬间耗尽步数上限 → 定位失败（靠后位置必现）。
  ///      现在先等 _loading 结束再继续。
  ///   ② 加总超时，失败时由调用方兜底为「直接打开详情」。
  Future<bool> _scrollToCard(
    String id, {
    double alignment = 0.3,
    Duration timeout = const Duration(seconds: 4),
  }) async {
    final deadline = DateTime.now().add(timeout);
    const maxSteps = 120;

    for (var step = 0; step < maxSteps; step++) {
      if (!mounted) return false;
      if (DateTime.now().isAfter(deadline)) return false;

      final ctx = _cardKey(id).currentContext;
      if (ctx != null) {
        try {
          await Scrollable.ensureVisible(
            ctx,
            alignment: alignment,
            duration: const Duration(milliseconds: 280),
          );
          return true;
        } catch (_) {
          return false;
        }
      }

      // 等正在进行的分页加载结束（否则 _loadGallery 会直接 return，什么都没加载）
      while (_loading && DateTime.now().isBefore(deadline)) {
        await Future.delayed(const Duration(milliseconds: 80));
        if (!mounted) return false;
      }

      if (!_gridController.hasClients) {
        await Future.delayed(const Duration(milliseconds: 60));
        continue;
      }
      final pos = _gridController.position;
      final atBottom = pos.pixels >= pos.maxScrollExtent - 1;
      if (atBottom) {
        if (_hasMore) {
          await _loadGallery(reset: false);
          await Future.delayed(const Duration(milliseconds: 120));
          if (!mounted) return false;
          if (_gridController.hasClients) continue;
        }
        return false; // 到底也没有 → 定位失败
      }

      final target = (pos.pixels + pos.viewportDimension * 0.85)
          .clamp(0.0, pos.maxScrollExtent)
          .toDouble();
      try {
        await _gridController.animateTo(
          target,
          duration: const Duration(milliseconds: 140),
          curve: Curves.easeOut,
        );
      } catch (_) {
        return false;
      }
      await Future.delayed(const Duration(milliseconds: 40));
    }
    return false;
  }

  @override
  Widget build(BuildContext context) {
    _maybeOpenInitial();
    return Scaffold(
      body: PaperTexture(
        child: _items.isEmpty && _loading
            ? const Center(child: CircularProgressIndicator())
            : _items.isEmpty
                ? const EmptyState(
                    message: '画廊还是空的，上传第一张图片吧', icon: Icons.photo)
                : Column(
                    children: [
                      Expanded(
                        child: RefreshIndicator(
                          onRefresh: () =>
                              _loadGallery(reset: true, force: true),
                          color: AppColors.red,
                          child: NotificationListener<ScrollNotification>(
                            onNotification: (notif) {
                              if (notif is ScrollEndNotification &&
                                  notif.metrics.pixels >=
                                      notif.metrics.maxScrollExtent - 100 &&
                                  _hasMore &&
                                  !_loading &&
                                  !_remoteFetching) {
                                _loadGallery(reset: false);
                              }
                              return false;
                            },
                            child: NotificationListener<UserScrollNotification>(
                              onNotification: (_) {
                                _clearHighlight();
                                return false;
                              },
                              child: MasonryGridView.count(
                                controller: _gridController,
                                padding: const EdgeInsets.all(12),
                                crossAxisCount: 2,
                                crossAxisSpacing: 12,
                                mainAxisSpacing: 12,
                                itemCount: _shownItems.length,
                                itemBuilder: (ctx, i) {
                                  final item = _shownItems[i];
                                  return HandDrawnCard(
                                    key: _cardKey(item.id),
                                    padding: EdgeInsets.zero,
                                    borderColor: _highlightId == item.id
                                        ? AppColors.blue
                                        : null,
                                    borderWidth:
                                        _highlightId == item.id ? 3 : 2,
                                    onTap: () {
                                      _clearHighlight();
                                      _viewImage(item);
                                    },
                                    child: Column(
                                      crossAxisAlignment:
                                          CrossAxisAlignment.stretch,
                                      children: [
                                        AspectRatio(
                                          aspectRatio: _itemAspect(item),
                                          child: Stack(
                                            fit: StackFit.expand,
                                            children: [
                                              ClipRRect(
                                                borderRadius:
                                                    const BorderRadius.only(
                                                  topLeft: Radius.circular(18),
                                                  topRight: Radius.circular(18),
                                                ),
                                                child: _buildGridMedia(item),
                                              ),
                                              if (item.isLive)
                                                Positioned(
                                                  top: 8,
                                                  right: 8,
                                                  child: _LiveBadge(),
                                                ),
                                              // 服务端处理状态标签：处理中 / 已处理（统一口径，不再区分压缩/转码）
                                              if (item.isVideo && item.compressing)
                                                const Positioned(
                                                  top: 8,
                                                  left: 8,
                                                  child: _CompressingBadge(),
                                                )
                                              else if (item.isVideo &&
                                                  item.compressionStatus == 'done')
                                                const Positioned(
                                                  top: 8,
                                                  left: 8,
                                                  child: _ProcessedBadge(),
                                                ),
                                            ],
                                          ),
                                        ),
                                        Padding(
                                          padding: const EdgeInsets.fromLTRB(
                                              8, 8, 8, 8),
                                          child: Column(
                                            crossAxisAlignment:
                                                CrossAxisAlignment.start,
                                            children: [
                                              Text(
                                                item.description.isEmpty
                                                    ? '未填写描述'
                                                    : item.description,
                                                maxLines: 3,
                                                overflow: TextOverflow.ellipsis,
                                                style:
                                                    AppTheme.bodyStyle.copyWith(
                                                  fontSize: 14,
                                                ),
                                              ),
                                              if (item.uploaderName.isNotEmpty)
                                                Padding(
                                                  padding:
                                                      const EdgeInsets.only(
                                                          top: 2),
                                                  child: Text(
                                                    item.uploaderName,
                                                    maxLines: 1,
                                                    overflow:
                                                        TextOverflow.ellipsis,
                                                    style: AppTheme.bodyStyle
                                                        .copyWith(
                                                      fontSize: 11,
                                                      color: AppColors.muted,
                                                    ),
                                                  ),
                                                ),
                                            ],
                                          ),
                                        ),
                                      ],
                                    ),
                                  );
                                },
                              ),
                            ),
                          ),
                        ),
                      ),
                    ],
                  ),
      ),
      floatingActionButton: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.end,
        children: [
          _buildSortButton(),
          const SizedBox(height: 10),
          FloatingActionButton(
            onPressed: _pickAndUploadMedia,
            backgroundColor: AppColors.accent,
            child: const Icon(Icons.add, color: Colors.white),
          ),
        ],
      ),
    );
  }
}

class _LiveBadge extends StatelessWidget {
  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: AppColors.blue,
        borderRadius: BorderRadius.circular(10),
        border: Border.all(color: Colors.white, width: 1.5),
      ),
      child: const Text(
        '实况',
        style: TextStyle(
          color: Colors.white,
          fontSize: 11,
          fontWeight: FontWeight.bold,
        ),
      ),
    );
  }
}

/// 视频后台处理中的小角标（不拦截查看/播放）
class _CompressingBadge extends StatelessWidget {
  const _CompressingBadge();

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: const Color(0xE6B87500),
        borderRadius: BorderRadius.circular(10),
        border: Border.all(color: Colors.white, width: 1.5),
      ),
      child: const Text(
        '处理中',
        style: TextStyle(
          color: Colors.white,
          fontSize: 11,
          fontWeight: FontWeight.bold,
        ),
      ),
    );
  }
}

/// 视频已由服务端处理完成的角标
class _ProcessedBadge extends StatelessWidget {
  const _ProcessedBadge();

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: const Color(0xE62D7A46),
        borderRadius: BorderRadius.circular(10),
        border: Border.all(color: Colors.white, width: 1.5),
      ),
      child: const Text(
        '已处理',
        style: TextStyle(
          color: Colors.white,
          fontSize: 11,
          fontWeight: FontWeight.bold,
        ),
      ),
    );
  }
}

class _LiveViewer extends StatelessWidget {
  final GalleryItem item;
  const _LiveViewer({required this.item});

  @override
  Widget build(BuildContext context) {
    // 没有实况视频（提取失败/旧数据）：按普通图片处理
    if (item.liveVideoUrl.isEmpty) {
      return InteractiveViewer(
        child: CachedNetworkImage(
          imageUrl: item.imageUrl,
          cacheKey: MediaCache.keyOf(item.imageUrl),
          cacheManager: MediaCache.manager,
          httpHeaders: MediaCache.authHeaders,
          fit: BoxFit.contain,
          placeholder: (_, __) => const Center(
            child: CircularProgressIndicator(color: Colors.white),
          ),
          errorWidget: (_, __, ___) => const Icon(
            Icons.broken_image,
            size: 64,
            color: AppColors.muted,
          ),
        ),
      );
    }
    // 打开实况卡片即自动播放：静态封面先占位，视频首帧出现后淡出，避免黑屏闪一下
    return _VideoViewer(
      videoUrl: item.liveVideoUrl,
      posterUrl: item.imageUrl,
      live: true,
    );
  }
}

/// 图集详情页（图集卡片、搜索结果都直接打开这里）。
/// 自带编辑描述、删除（软删除进回收站），并同步本地图集缓存；父页面可通过回调同步内存列表。
class GalleryViewerScreen extends StatefulWidget {
  final GalleryItem item;
  final ValueChanged<GalleryItem>? onUpdated;
  final ValueChanged<String>? onDeleted;

  const GalleryViewerScreen({
    super.key,
    required this.item,
    this.onUpdated,
    this.onDeleted,
  });

  @override
  State<GalleryViewerScreen> createState() => _GalleryViewerScreenState();
}

class _GalleryViewerScreenState extends State<GalleryViewerScreen> {
  final _api = ApiService();
  final _storage = StorageService();
  late GalleryItem _item;

  @override
  void initState() {
    super.initState();
    _item = widget.item;
  }

  void _toast(String msg) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(msg)));
  }

  Future<void> _updateCache(
      void Function(List<Map<String, dynamic>> list) change) async {
    final classId = context.read<AuthProvider>().currentClassId;
    if (classId == null || classId.isEmpty) return;
    final cached = _storage.getCachedGallery(classId);
    if (cached == null) return;
    final next = cached.map((e) => Map<String, dynamic>.from(e)).toList();
    final before = next.length;
    change(next);
    final cachedTotal = _storage.getCachedGalleryTotal(classId);
    int? total;
    if (cachedTotal != null && next.length < before) {
      final removed = before - next.length;
      total = cachedTotal > removed ? cachedTotal - removed : next.length;
    }
    await _storage.cacheGallery(classId, next, total: total);
  }

  Future<void> _editDescription() async {
    final controller = TextEditingController(text: _item.description);
    final result = await showDialog<String>(
      context: context,
      builder: (ctx) => AlertDialog(
        scrollable: true,
        backgroundColor: AppColors.background,
        shape: RoundedRectangleBorder(
          borderRadius: AppTheme.wobblyRadius,
          side: const BorderSide(color: AppColors.border, width: 2),
        ),
        title: Text('编辑描述', style: AppTheme.headingStyle),
        content: TextField(
          controller: controller,
          decoration: const InputDecoration(hintText: '描述这张图片...'),
          maxLines: 3,
          maxLength: 500,
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: Text('取消', style: AppTheme.bodyStyle),
          ),
          TextButton(
            onPressed: () => Navigator.pop(ctx, controller.text.trim()),
            child: Text('保存', style: AppTheme.bodyStyle),
          ),
        ],
      ),
    );
    controller.dispose();
    if (result == null || result.isEmpty || result == _item.description) return;
    if (!mounted) return;
    final classId = context.read<AuthProvider>().currentClassId;
    if (classId == null || classId.isEmpty) return;
    try {
      await _api.updateGalleryDescription(classId, _item.id, result);
      if (!mounted) return;
      final updated = GalleryItem(
        id: _item.id,
        imageUrl: _item.imageUrl,
        thumbUrl: _item.thumbUrl,
        description: result,
        uploadedAt: _item.uploadedAt,
        uploaderName: _item.uploaderName,
        isGif: _item.isGif,
        isVideo: _item.isVideo,
        isLive: _item.isLive,
        liveVideoUrl: _item.liveVideoUrl,
        width: _item.width,
        height: _item.height,
        compressing: _item.compressing,
      );
      setState(() => _item = updated);
      widget.onUpdated?.call(updated);
      await _updateCache((list) {
        for (final e in list) {
          if (e['id'] == updated.id) e['description'] = result;
        }
      });
      _toast('描述已更新');
    } catch (e) {
      _toast('更新失败: $e');
    }
  }

  /// 删除：先确认，再调接口（服务端进回收站，7 天内可在网页端恢复）
  Future<void> _deleteItem() async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        backgroundColor: AppColors.background,
        shape: RoundedRectangleBorder(
          borderRadius: AppTheme.wobblyRadius,
          side: const BorderSide(color: AppColors.border, width: 2),
        ),
        title: Text('删除这一项？', style: AppTheme.headingStyle),
        content: Text(
          '删除后会进入回收站，7 天内可以在网页端恢复。',
          style: AppTheme.bodyStyle.copyWith(fontSize: 14, height: 1.6),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: Text('取消', style: AppTheme.bodyStyle),
          ),
          TextButton(
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(
              '删除',
              style: AppTheme.bodyStyle.copyWith(color: AppColors.red),
            ),
          ),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    final classId = context.read<AuthProvider>().currentClassId;
    if (classId == null || classId.isEmpty) return;
    try {
      final id = _item.id;
      await _api.deleteGallery(classId, id);
      if (!mounted) return;
      widget.onDeleted?.call(id);
      await _updateCache((list) => list.removeWhere((e) => e['id'] == id));
      if (!mounted) return;
      _toast('已移入回收站，7 天内可在网页端恢复');
      if (Navigator.of(context).canPop()) Navigator.of(context).pop();
    } catch (e) {
      _toast('删除失败: $e');
    }
  }

  @override
  Widget build(BuildContext context) {
    final item = _item;
    return Scaffold(
      backgroundColor: Colors.black87,
      appBar: AppBar(
        backgroundColor: Colors.transparent,
        title: Text(
          item.uploadedAt,
          style: AppTheme.bodyStyle.copyWith(fontSize: 16, color: Colors.white),
        ),
        iconTheme: const IconThemeData(color: Colors.white),
        actions: [
          IconButton(
            tooltip: '编辑描述',
            icon: const Icon(Icons.edit, color: Colors.white),
            onPressed: _editDescription,
          ),
          IconButton(
            tooltip: '删除',
            icon: const Icon(Icons.delete_outline, color: Colors.white),
            onPressed: _deleteItem,
          ),
        ],
      ),
      body: SafeArea(
        child: Column(
          children: [
            Expanded(
              child: Center(
                child: item.isVideo
                    ? _VideoViewer(videoUrl: item.imageUrl)
                    : item.isLive
                        ? _LiveViewer(item: item)
                        : InteractiveViewer(
                            child: Container(
                              decoration: BoxDecoration(
                                border: Border.all(
                                  color: AppColors.border,
                                  width: 3,
                                ),
                                borderRadius: AppTheme.wobblyRadius,
                              ),
                              child: ClipRRect(
                                borderRadius: AppTheme.wobblyRadius,
                                child: item.isGif
                                    ? _GifViewer(imageUrl: item.imageUrl)
                                    : CachedNetworkImage(
                                        imageUrl: item.imageUrl,
                                        cacheKey:
                                            MediaCache.keyOf(item.imageUrl),
                                        cacheManager: MediaCache.manager,
                                        httpHeaders: MediaCache.authHeaders,
                                        fit: BoxFit.contain,
                                        placeholder: (_, __) => const Center(
                                          child: CircularProgressIndicator(
                                            color: Colors.white,
                                          ),
                                        ),
                                        errorWidget: (_, __, ___) => const Icon(
                                          Icons.broken_image,
                                          size: 64,
                                          color: AppColors.muted,
                                        ),
                                      ),
                              ),
                            ),
                          ),
              ),
            ),
            if (item.description.isNotEmpty)
              Container(
                margin: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: Colors.black54,
                  borderRadius: AppTheme.wobblyRadius,
                  border: Border.all(color: AppColors.border, width: 2),
                ),
                // 描述过长时在固定区域内自动滚动；用户可拖动打断，2 秒后恢复
                child: AutoScrollText(
                  text: item.description,
                  style: AppTheme.bodyStyle.copyWith(
                    fontSize: 16,
                    color: Colors.white,
                  ),
                  height: 70,
                  padding: const EdgeInsets.symmetric(
                    horizontal: 20,
                    vertical: 13,
                  ),
                  fadeColor: Colors.black,
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// GIF 网格缩略图：进入视口才加载并播放动图，离开视口释放内存（省流量+性能）。
/// 用 flutter_cache_manager 磁盘缓存 GIF 文件，避免反复进出视口重复下载。
class _GifThumbnail extends StatefulWidget {
  final String imageUrl;
  const _GifThumbnail({required this.imageUrl});

  @override
  State<_GifThumbnail> createState() => _GifThumbnailState();
}

class _GifThumbnailState extends State<_GifThumbnail> {
  bool _visible = false;
  File? _cachedFile;

  @override
  void didUpdateWidget(covariant _GifThumbnail oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.imageUrl != widget.imageUrl) {
      _cachedFile = null;
      _visible = false;
    }
  }

  Future<void> _ensureCache() async {
    try {
      // 先查缓存（命中不下载），未命中才下载。见 MediaCache 注释。
      final file = await MediaCache.file(widget.imageUrl);
      if (mounted && file.existsSync()) {
        setState(() => _cachedFile = file);
      }
    } catch (_) {
      // 下载失败，交给 errorBuilder 兜底
    }
  }

  @override
  Widget build(BuildContext context) {
    return VisibilityDetector(
      key: Key('gif_thumb_${widget.imageUrl}'),
      onVisibilityChanged: (info) {
        final visible = info.visibleFraction > 0.1;
        if (visible != _visible) {
          setState(() => _visible = visible);
          if (visible && _cachedFile == null) _ensureCache();
        }
      },
      child: _visible
          ? _cachedFile != null
              ? Image.file(
                  _cachedFile!,
                  fit: BoxFit.cover,
                  gaplessPlayback: true,
                  errorBuilder: (_, __, ___) => Container(
                    color: AppColors.muted,
                    child: const Center(
                      child: Icon(Icons.broken_image, size: 40),
                    ),
                  ),
                )
              : Container(
                  color: AppColors.oldPaper,
                  child: const Center(
                    child: CircularProgressIndicator(
                      color: AppColors.red,
                      strokeWidth: 2,
                    ),
                  ),
                )
          : Container(color: AppColors.oldPaper),
    );
  }
}

/// 大图查看 GIF：磁盘缓存后播放动图，支持 InteractiveViewer 缩放。
class _GifViewer extends StatefulWidget {
  final String imageUrl;
  const _GifViewer({required this.imageUrl});

  @override
  State<_GifViewer> createState() => _GifViewerState();
}

class _GifViewerState extends State<_GifViewer> {
  File? _cachedFile;
  bool _failed = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final file = await MediaCache.file(widget.imageUrl);
      if (mounted && file.existsSync()) {
        setState(() => _cachedFile = file);
      } else {
        setState(() => _failed = true);
      }
    } catch (_) {
      if (mounted) setState(() => _failed = true);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_failed) {
      return const Icon(Icons.broken_image, size: 64, color: AppColors.muted);
    }
    if (_cachedFile == null) {
      return const Center(
        child: CircularProgressIndicator(color: Colors.white),
      );
    }
    return Image.file(
      _cachedFile!,
      fit: BoxFit.contain,
      gaplessPlayback: true,
      errorBuilder: (_, __, ___) =>
          const Icon(Icons.broken_image, size: 64, color: AppColors.muted),
    );
  }
}

/// 上传菜单项
class _VideoThumbPool {
  static _VideoThumbnailState? _active;

  static void activate(_VideoThumbnailState s) {
    final prev = _active;
    if (prev != null && prev != s && prev.mounted) {
      prev._releaseNow();
    }
    _active = s;
  }

  static void release(_VideoThumbnailState s) {
    if (_active == s) _active = null;
  }

  /// 释放当前活跃的缩略图（大图播放器打开时调用，避免双解码器竞争）
  static void stopAll() {
    final prev = _active;
    _active = null;
    if (prev != null && prev.mounted) {
      prev._releaseNow();
    }
  }
}

/// 视频缩略图表面：cover 适配，尺寸为 0 时兜底用 AspectRatio（避免 SizedBox 0x0 黑屏）
class _VideoThumbSurface extends StatelessWidget {
  final VideoPlayerController controller;
  const _VideoThumbSurface({required this.controller});

  @override
  Widget build(BuildContext context) {
    final size = controller.value.size;
    if (size.width > 0 && size.height > 0) {
      return FittedBox(
        fit: BoxFit.cover,
        clipBehavior: Clip.hardEdge,
        child: SizedBox(
          width: size.width,
          height: size.height,
          child: VideoPlayer(controller),
        ),
      );
    }
    // 尺寸未知：用宽高比兜底，保证有画面
    return Center(
      child: AspectRatio(
        aspectRatio: controller.value.aspectRatio > 0
            ? controller.value.aspectRatio
            : 16 / 9,
        child: VideoPlayer(controller),
      ),
    );
  }
}

/// MP4 视频卡片缩略图：显示 ffmpeg 生成的视频首帧图（cached_network_image 缓存，秒开）。
/// 与图片卡片无感知差别，但叠加"🎬 视频"角标，明确告诉用户点进去才是真视频。
/// 网格中不再内嵌播放解码器（这是此前缩略图黑屏/卡顿的主要来源）。
class _VideoThumbView extends StatelessWidget {
  final String thumbUrl;

  /// 首帧缩略图接口返回 404（CLI 计划任务还没生成）时的兜底：
  /// 直接用视频现场抽帧，保证卡片始终是“第一帧画面”而不是灰块图标。
  final String videoUrl;

  const _VideoThumbView({required this.thumbUrl, required this.videoUrl});

  @override
  Widget build(BuildContext context) {
    return Stack(
      fit: StackFit.expand,
      children: [
        CachedNetworkImage(
          imageUrl: thumbUrl,
          cacheKey: MediaCache.keyOf(thumbUrl),
          cacheManager: MediaCache.manager,
          httpHeaders: MediaCache.authHeaders,
          fit: BoxFit.cover,
          placeholder: (_, __) => Container(
            color: AppColors.oldPaper,
            child: const Center(
              child: CircularProgressIndicator(
                color: AppColors.red,
                strokeWidth: 2,
              ),
            ),
          ),
          // 网格里只显示静态首帧；视频/实况只在点击进入查看器后播放。
          errorWidget: (_, __, ___) => Container(
            color: AppColors.muted,
            child: const Center(
              child: Icon(Icons.videocam, size: 40, color: Colors.white70),
            ),
          ),
        ),
        // 手绘风格"视频"贴纸：白纸卡片 + 抖动圆角 + 硬偏移阴影 + 红色播放三角 + 手写标题
        Positioned.fill(
          child: Center(
            child: Transform.rotate(
              angle: -0.04,
              child: Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 14,
                  vertical: 7,
                ),
                decoration: BoxDecoration(
                  color: AppColors.white,
                  borderRadius: AppTheme.wobblySm,
                  border: Border.all(color: AppColors.pencil, width: 2.5),
                  boxShadow: AppTheme.hardShadowSm,
                ),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Icon(
                      Icons.play_arrow_rounded,
                      color: AppColors.red,
                      size: 26,
                    ),
                    const SizedBox(width: 5),
                    Text(
                      '视频',
                      style: TextStyle(
                        fontFamily: AppTheme.fontHeading,
                        fontSize: 16,
                        color: AppColors.pencil,
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ],
    );
  }
}

/// MP4 网格缩略图：进入视口才初始化视频播放（静音循环），离开视口彻底释放解码器。
/// 通过全局单例保证同时只有一个视频在解码，避免多实例竞争导致卡顿/失败。
/// （无 thumb_url 的历史视频才走此降级路径；新视频卡片直接用 _VideoThumbView 首帧图）
class _VideoThumbnail extends StatefulWidget {
  final String videoUrl;
  const _VideoThumbnail({required this.videoUrl});

  @override
  State<_VideoThumbnail> createState() => _VideoThumbnailState();
}

class _VideoThumbnailState extends State<_VideoThumbnail> {
  bool _visible = false;
  VideoPlayerController? _controller;
  bool _disposed = false;

  @override
  void dispose() {
    _disposed = true;
    _VideoThumbPool.release(this);
    _controller?.dispose();
    _controller = null;
    super.dispose();
  }

  /// 立即释放控制器（被单例停掉时调用）
  void _releaseNow() {
    if (!mounted || _disposed) return;
    final c = _controller;
    _controller = null;
    c?.dispose();
    if (mounted) setState(() {});
  }

  Future<void> _initAndPlay() async {
    if (_controller != null) return;
    // 全局单例：停掉正在播放的其他缩略图
    _VideoThumbPool.activate(this);
    if (!mounted || _disposed) return;

    // 1) 缓存命中：直接播本地文件（秒开、零流量）。
    //    之前这里跳过缓存直接走网络，导致同一视频每次进视口都重新下载，
    //    同时下面的预热又整文件下一遍，等于「双路下载」——缓存越用越大却不见效。
    final cached = await MediaCache.peek(widget.videoUrl);
    if (!mounted || _disposed) return;
    if (cached != null) {
      final cf = VideoPlayerController.file(cached);
      _controller = cf;
      try {
        await cf.initialize();
        if (!mounted || _disposed) {
          cf.dispose();
          if (_controller == cf) _controller = null;
          return;
        }
        await cf.setLooping(true);
        await cf.setVolume(0);
        await cf.play();
        setState(() {});
        return;
      } catch (_) {
        cf.dispose();
        if (_controller == cf) _controller = null;
      }
    }

    // 2) 未缓存：网络流式播放（服务器支持 HEAD/Range，秒开、边下边播），
    //    播放成功后才在后台把整文件写入缓存，供下次直接读本地。
    //    注意：只在「确实没有缓存」时才预热，避免重复下载。
    VideoPlayerController? c;
    try {
      c = VideoPlayerController.networkUrl(Uri.parse(widget.videoUrl), httpHeaders: MediaCache.authHeaders);
      _controller = c;
      await c.initialize();
      if (!mounted || _disposed) {
        c.dispose();
        if (_controller == c) _controller = null;
        return;
      }
      await c.setLooping(true);
      await c.setVolume(0);
      await c.play();
      setState(() {});
      // 2.2.x：不再自动预热整文件——视频动辄几十 MB，自动缓存会让存储迅速膨胀
      //（用户实测 600MB+）。需要离线观看请点「离线保存」，走 MediaCache.saveOffline。
      return;
    } catch (_) {
      // 网络播放失败：兜底用磁盘缓存文件
      if (c != null) c.dispose();
      if (_controller == c) _controller = null;
    }

    File? fallback;
    try {
      fallback = await MediaCache.peek(widget.videoUrl) ??
          await MediaCache.file(widget.videoUrl);
    } catch (_) {
      fallback = null;
    }
    if (!mounted || _disposed) return;
    if (fallback == null || !fallback.existsSync()) {
      if (mounted) setState(() {});
      return;
    }
    final cf = VideoPlayerController.file(fallback);
    _controller = cf;
    try {
      await cf.initialize();
      if (!mounted || _disposed) {
        cf.dispose();
        if (_controller == cf) _controller = null;
        return;
      }
      await cf.setLooping(true);
      await cf.setVolume(0);
      await cf.play();
      setState(() {});
    } catch (_) {
      cf.dispose();
      if (_controller == cf) _controller = null;
      if (mounted) setState(() {});
    }
  }

  @override
  Widget build(BuildContext context) {
    return VisibilityDetector(
      key: Key('video_thumb_${widget.videoUrl}'),
      onVisibilityChanged: (info) {
        final visible = info.visibleFraction > 0.1;
        if (visible != _visible) {
          _visible = visible;
          if (visible) {
            _initAndPlay();
          } else {
            // 离开视口：彻底释放解码器，避免资源堆积
            _releaseNow();
            _VideoThumbPool.release(this);
          }
        }
      },
      child: _controller != null && _controller!.value.isInitialized
          ? Stack(
              fit: StackFit.expand,
              children: [
                _VideoThumbSurface(controller: _controller!),
                const Center(
                  child: Icon(
                    Icons.play_circle_outline,
                    color: Colors.white70,
                    size: 40,
                  ),
                ),
              ],
            )
          : Container(
              color: AppColors.oldPaper,
              child: const Center(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    SizedBox(
                      width: 22,
                      height: 22,
                      child: CircularProgressIndicator(
                        color: AppColors.red,
                        strokeWidth: 2,
                      ),
                    ),
                    SizedBox(height: 6),
                    Text(
                      '加载中…',
                      style: TextStyle(fontSize: 11, color: AppColors.muted),
                    ),
                  ],
                ),
              ),
            ),
    );
  }
}

/// 大图查看 MP4：完整播放器（播放/暂停/进度/音量开关），静音循环自动播放。
class _VideoViewer extends StatefulWidget {
  final String videoUrl;

  /// 实况照片用：先显示静态封面，视频出首帧后再淡出，避免黑屏闪一下
  final String? posterUrl;

  /// 实况样式：显示“实况”角标，点击画面可暂停/继续
  final bool live;

  const _VideoViewer({
    required this.videoUrl,
    this.posterUrl,
    this.live = false,
  });

  @override
  State<_VideoViewer> createState() => _VideoViewerState();
}

class _VideoViewerState extends State<_VideoViewer> {
  VideoPlayerController? _controller;
  bool _soundOn = false;
  bool _started = false; // 视频已出首帧：用于淡出封面
  bool _buffering = false;
  String? _error;
  bool _retrying = false;

  @override
  void initState() {
    super.initState();
    // 大图播放时停掉缩略图的解码器，避免双实例竞争
    _VideoThumbPool.stopAll();
    _init();
  }

  void _onControllerUpdate() {
    if (!mounted) return;
    final c = _controller;
    if (c == null) return;
    final v = c.value;
    var changed = false;
    if (!_started && v.isInitialized && (v.isPlaying || v.position > Duration.zero)) {
      _started = true;
      changed = true;
    }
    if (_buffering != v.isBuffering) {
      _buffering = v.isBuffering;
      changed = true;
    }
    if (v.hasError && _error == null) {
      _error = '视频解码失败，可能是编码不受支持或网络中断';
      changed = true;
    }
    if (changed) setState(() {});
  }

  void _togglePlay() {
    final c = _controller;
    if (c == null || !c.value.isInitialized) return;
    if (c.value.isPlaying) {
      c.pause();
    } else {
      c.play();
    }
    setState(() {});
  }

  Future<void> _init() async {
    if (!mounted) return;
    if (_retrying) return;
    try {
      await _initInner();
    } catch (e) {
      if (mounted) setState(() => _error = '视频加载失败，请检查网络后重试');
    }
  }

  Future<void> _retry() async {
    if (_retrying) return;
    setState(() {
      _retrying = true;
      _error = null;
      _started = false;
      _buffering = true;
    });
    try {
      try {
        await _controller?.dispose();
      } catch (_) {}
      _controller = null;
      await _initInner();
    } catch (e) {
      if (mounted) setState(() => _error = '视频加载失败，请检查网络后重试');
    } finally {
      if (mounted) setState(() => _retrying = false);
    }
  }

  Future<void> _initInner() async {
    if (!mounted) return;
    // 1) 缓存命中：直接播放本地缓存文件（秒开、省流量、离线可用）
    try {
      final hitFile = await MediaCache.peek(widget.videoUrl);
      if (hitFile != null && hitFile.existsSync() && mounted) {
        final cf = VideoPlayerController.file(hitFile);
        _controller = cf;
        cf.addListener(_onControllerUpdate);
        await cf.initialize();
        if (!mounted) {
          cf.dispose();
          return;
        }
        await cf.setLooping(true);
        await cf.setVolume(0);
        await cf.play();
        setState(() {});
        return;
      }
    } catch (_) {
      /* 无缓存，走网络流式 */
    }

    // 2) 未缓存：网络流式播放（秒开、边下边播），同时后台把整文件写入磁盘缓存，
    //    下次打开同一视频直接从缓存播放。
    VideoPlayerController? c;
    try {
      c = VideoPlayerController.networkUrl(Uri.parse(widget.videoUrl), httpHeaders: MediaCache.authHeaders);
      _controller = c;
      c.addListener(_onControllerUpdate);
      await c.initialize();
      if (!mounted) {
        c.dispose();
        return;
      }
      await c.setLooping(true);
      await c.setVolume(0);
      await c.play();
      if (mounted) setState(() => _buffering = c!.value.isBuffering);
      // 2.2.x：同上，灯箱也不自动整文件缓存
      return;
    } catch (_) {
      if (c != null) c.dispose();
      if (_controller == c) _controller = null;
    }

    if (!mounted) return;
    setState(() => _error = '视频加载失败，可能是网络异常或格式不受支持');
  }

  @override
  void dispose() {
    _controller?.dispose();
    super.dispose();
  }

  void _toggleSound() {
    final c = _controller;
    if (c == null) return;
    final on = !_soundOn;
    setState(() => _soundOn = on);
    c.setVolume(on ? 1 : 0);
    if (on) c.play();
  }

  @override
  Widget build(BuildContext context) {
    final c = _controller;
    final initialized = c != null && c.value.isInitialized;
    final poster = widget.posterUrl ?? '';
    final showPoster = poster.isNotEmpty && !_started;
    return Container(
      decoration: BoxDecoration(
        border: Border.all(color: AppColors.border, width: 3),
        borderRadius: AppTheme.wobblyRadius,
      ),
      clipBehavior: Clip.antiAlias,
      child: initialized
          ? GestureDetector(
              onTap: widget.live ? _togglePlay : null,
              behavior: HitTestBehavior.opaque,
              child: Stack(
                alignment: Alignment.center,
                children: [
                  AspectRatio(
                    aspectRatio: c.value.aspectRatio,
                    child: VideoPlayer(c),
                  ),
                  // 实况封面：首帧出现前盖在视频上，出帧后立即移除（不闪黑）
                  if (showPoster)
                    Positioned.fill(
                      child: IgnorePointer(
                        child: CachedNetworkImage(
                          imageUrl: poster,
                          cacheKey: MediaCache.keyOf(poster),
                          cacheManager: MediaCache.manager,
                          httpHeaders: MediaCache.authHeaders,
                          fit: BoxFit.contain,
                          placeholder: (_, __) => const SizedBox.shrink(),
                          errorWidget: (_, __, ___) => const SizedBox.shrink(),
                        ),
                      ),
                    ),
                  // 2.6.0：弱网缓冲提示（放一半停住时也能知道正在加载）
                  if (_buffering)
                    Positioned(
                      top: 12,
                      right: 12,
                      child: Container(
                        padding: const EdgeInsets.symmetric(
                            horizontal: 10, vertical: 6),
                        decoration: BoxDecoration(
                          color: Colors.black54,
                          borderRadius: BorderRadius.circular(12),
                        ),
                        child: const Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            SizedBox(
                              width: 14,
                              height: 14,
                              child: CircularProgressIndicator(
                                  color: Colors.white, strokeWidth: 2),
                            ),
                            SizedBox(width: 6),
                            Text('缓冲中…',
                                style: TextStyle(
                                    color: Colors.white, fontSize: 12)),
                          ],
                        ),
                      ),
                    ),
                  if (widget.live)
                    Positioned(top: 10, left: 10, child: _LiveBadge()),
                  // 底部悬浮控制条：播放/暂停 + 声音开关（点击事件不会被视频吞掉）
                  Positioned(
                    left: 0,
                    right: 0,
                    bottom: 0,
                    child: Container(
                      color: Colors.black45,
                      padding: const EdgeInsets.symmetric(
                        vertical: 4,
                        horizontal: 8,
                      ),
                      child: Row(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          IconButton(
                            onPressed: _togglePlay,
                            icon: Icon(
                              c.value.isPlaying
                                  ? Icons.pause_circle
                                  : Icons.play_circle,
                              color: Colors.white,
                              size: 36,
                            ),
                          ),
                          IconButton(
                            onPressed: _toggleSound,
                            icon: Icon(
                              _soundOn ? Icons.volume_up : Icons.volume_off,
                              color: Colors.white,
                              size: 30,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              ),
            )
          : Stack(
              alignment: Alignment.center,
              children: [
                if (poster.isNotEmpty)
                  Positioned.fill(
                    child: IgnorePointer(
                      child: CachedNetworkImage(
                        imageUrl: poster,
                        cacheKey: MediaCache.keyOf(poster),
                        cacheManager: MediaCache.manager,
                        httpHeaders: MediaCache.authHeaders,
                        fit: BoxFit.contain,
                        placeholder: (_, __) => const SizedBox.shrink(),
                        errorWidget: (_, __, ___) => const SizedBox.shrink(),
                      ),
                    ),
                  ),
                AspectRatio(
                  aspectRatio: 16 / 9,
                  child: Center(
                    child: _error != null
                        ? Column(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              const Icon(Icons.error_outline,
                                  color: Colors.white70, size: 36),
                              const SizedBox(height: 8),
                              Text(_error!,
                                  textAlign: TextAlign.center,
                                  style: const TextStyle(
                                      color: Colors.white70, fontSize: 14)),
                              const SizedBox(height: 8),
                              TextButton(
                                onPressed: _retrying ? null : _retry,
                                child: const Text('重试',
                                    style: TextStyle(color: Colors.white)),
                              ),
                            ],
                          )
                        : const Column(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              CircularProgressIndicator(color: Colors.white),
                              SizedBox(height: 10),
                              Text(
                                '视频加载中…',
                                style: TextStyle(
                                    color: Colors.white70, fontSize: 14),
                              ),
                            ],
                          ),
                  ),
                ),
              ],
            ),
    );
  }
}

class _GalleryUploadOutcome {
  final int uploaded;
  final int cancelled;
  final int failed;
  const _GalleryUploadOutcome({
    required this.uploaded,
    required this.cancelled,
    required this.failed,
  });
}

class GalleryPendingFile {
  final File file;
  final String name;
  final bool isVideo;
  final bool isGif;
  File? liveVideo;
  int originalSize = 0;
  String? thumbPath;

  // ── 2.2 压缩上传 ──
  /// 是否压缩：超过建议值默认压缩；未超限默认不压缩；GIF/实况不压缩
  bool compressOn = false;

  /// 压缩强度 60~95，默认 80（与 Web 端一致）
  int compressQuality = 80;

  /// 前端压好的文件（图片预览 / 上传时本地压好的视频）
  File? compressedFile;

  /// 生成预览时使用的强度（改了强度未点「更新预览」时用于提示）
  int previewQuality = 0;

  /// 预估压缩后体积（仅用于展示）
  int estimatedBytes = 0;

  /// 正在生成预览（本地压缩中）
  bool compressing = false;

  /// 压缩失败/无收益时的提示
  String? compressError;

  /// 2.4.4：自动预览压缩的排队 Future（上传时先等它结束，避免同一张图重复压缩两遍）
  Future<void>? previewWait;

  static const imageRecommend = 5 * 1024 * 1024; // 图片建议 5MB
  static const videoRecommend = 40 * 1024 * 1024; // 视频建议 40MB

  /// 是否支持压缩（GIF 保留动画、实况照片保持原样，不参与压缩）
  bool get supportsCompress => !isGif && liveVideo == null;

  /// 是否超过建议值
  bool get overRecommend {
    if (!supportsCompress) return false;
    return isVideo
        ? originalSize > videoRecommend
        : originalSize > imageRecommend;
  }

  GalleryPendingFile({
    required this.file,
    required this.name,
    required this.isVideo,
    required this.isGif,
    this.liveVideo,
  });
}

/// 上传前的预览页：单/多文件统一布局。
/// 压缩功能已停用：这里只做类型识别、首帧/缩略图预览、描述填写和上传。
class GalleryUploadReviewPage extends StatefulWidget {
  final List<GalleryPendingFile> files;
  const GalleryUploadReviewPage({required this.files});

  @override
  State<GalleryUploadReviewPage> createState() =>
      GalleryUploadReviewPageState();
}

class GalleryUploadReviewPageState extends State<GalleryUploadReviewPage> {
  static const _imageMax = 104857600;
  static const _gifMax = 16777216;
  static const _videoMax = 1073741824;

  final _desc = TextEditingController();
  final _api = ApiService();
  // 2.4.4：进度拆成「压缩阶段」与「上传阶段」两个独立进度，文案不再混在一起
  final _stageLabel = ValueNotifier<String>('准备上传…');
  final _compressStatus = ValueNotifier<String>('等待中');
  final _compressValue = ValueNotifier<double?>(0);
  final _uploadStatus = ValueNotifier<String>('等待中');
  final _uploadValue = ValueNotifier<double>(0);
  final _cancelling = ValueNotifier<bool>(false);
  final Map<GalleryPendingFile, Future<void>> _previewJobs = {};
  LwCancelToken? _activeCancel;
  bool _preparing = true;
  bool _uploading = false;

  /// 2.4.3：当前是否正在本地压缩视频（取消时要先取消压缩，再取消上传）
  bool _compressingVideo = false;
  bool _cancelNeedsVideoCleanup = false;

  bool get _single => widget.files.length == 1;

  @override
  void initState() {
    super.initState();
    _prepare();
  }

  @override
  void dispose() {
    _activeCancel?.cancel();
    if (_compressingVideo) {
      try {
        VideoCompress.cancelCompression();
      } catch (_) {}
    }
    _desc.dispose();
    _stageLabel.dispose();
    _compressStatus.dispose();
    _compressValue.dispose();
    _uploadStatus.dispose();
    _uploadValue.dispose();
    _cancelling.dispose();
    super.dispose();
  }

  Future<void> _prepare() async {
    for (final p in widget.files) {
      try {
        p.originalSize = await p.file.length();
      } catch (_) {}
      // 未超建议值默认「不压缩」；超过建议值默认「压缩」
      p.compressOn = p.supportsCompress && p.overRecommend;
    }
    if (mounted) setState(() => _preparing = false);
    // 超建议值的图片自动生成一次压缩预览，用户先看到压缩效果再调参数上传。
    // 2.4.3：多个大图排队逐张压，避免同时解码多张大图把内存撑爆。
    Future<void> chain = Future<void>.value();
    for (final p in widget.files) {
      if (!p.isVideo && p.supportsCompress && p.overRecommend && p.compressOn) {
        chain = chain.then((_) => _generatePreview(p));
        p.previewWait = chain;
      }
    }
  }

  int _maxFor(GalleryPendingFile p) {
    if (p.isVideo) return _videoMax;
    if (p.isGif) return _gifMax;
    return _imageMax;
  }

  String _mb(int bytes) => (bytes / 1048576).toStringAsFixed(1);

  void _toast(String text) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(text)));
  }

  void _remove(int index) {
    if (_uploading || index < 0 || index >= widget.files.length) return;
    final removed = widget.files.removeAt(index);
    if (removed.compressedFile != null) _deleteQuiet(removed.compressedFile!);
    // 列表清空：自动退出上传页，并返回正确类型的上传结果（之前传 bool 会触发类型错误导致卡死/崩溃）
    if (widget.files.isEmpty) {
      if (Navigator.of(context).canPop()) {
        Navigator.of(context).pop(
          const _GalleryUploadOutcome(uploaded: 0, cancelled: 0, failed: 0),
        );
      }
      return;
    }
    setState(() {});
  }

  /// 图片本地压缩：最长边按强度限制，输出 WebP（安卓 10+ 支持，体积远小于 JPEG）。
  /// 返回 null 表示压缩失败，调用方回退用原图，不阻断上传。
  Future<File?> _compressImage(File src, int quality) async {
    try {
      final dir = await getTemporaryDirectory();
      final target =
          '${dir.path}/lw_cmp_${DateTime.now().microsecondsSinceEpoch}.webp';
      final maxEdge = quality >= 88 ? 2560 : (quality >= 78 ? 1920 : 1600);
      final out = await FlutterImageCompress.compressAndGetFile(
        src.absolute.path,
        target,
        quality: quality,
        minWidth: maxEdge,
        minHeight: maxEdge,
        format: CompressFormat.webp,
      );
      if (out == null) return null;
      final f = File(out.path);
      final outLen = await f.length();
      final srcLen = await src.length();
      // 压完更大就别用（罕见，但存在：已高度压缩的小图）
      if (outLen >= srcLen) {
        try {
          await f.delete();
        } catch (_) {}
        return null;
      }
      return f;
    } catch (_) {
      return null;
    }
  }

  /// 视频本地压缩（系统硬编，统一输出 H.264）。
  /// 2.2.x：原先视频是传 compress=1 交服务端转码，你要求改为 APP 本地压缩。
  /// 统一 H.264 的原因：H.265 在部分浏览器/设备播不了（你在 Edge 上遇到过），
  /// 而 video_compress 底层封装系统硬编，固定输出 H.264，不存在「设备不支持 H.265」的问题。
  /// 2.4.3：支持取消——取消上传时先调 VideoCompress.cancelCompression() 立刻停掉转码。
  Future<File?> _compressVideo(
    File src,
    int quality, {
    required void Function(double percent) onProgress,
    required LwCancelToken cancelToken,
  }) async {
    Subscription? sub; // video_compress 自带的订阅类型（非 StreamSubscription）
    if (cancelToken.cancelled) return null;
    _compressingVideo = true;
    try {
      // 2.4.4：压缩进度只更新「压缩阶段」进度条（独立于上传进度）
      sub = VideoCompress.compressProgress$.subscribe((double progress) {
        if (cancelToken.cancelled) return;
        final v = progress;
        if (v > 0 && v <= 100) onProgress(v);
      });
      final videoQuality = quality >= 88
          ? VideoQuality.HighestQuality
          : (quality >= 78
              ? VideoQuality.MediumQuality
              : VideoQuality.LowQuality);
      Future<String?> runCompress({required bool minimal}) async {
        if (minimal) {
          final info = await VideoCompress.compressVideo(
            src.path,
            quality: videoQuality,
            deleteOrigin: false,
          );
          return info?.path;
        }
        final info = await VideoCompress.compressVideo(
          src.path,
          quality: videoQuality,
          deleteOrigin: false,
          frameRate: 30,
          includeAudio: true,
        );
        return info?.path;
      }
      String? path;
      try {
        path = await runCompress(minimal: false);
      } catch (_) {
        if (cancelToken.cancelled) return null;
        // 个别机型/编码对 frameRate+includeAudio 参数组合报错，退回插件默认参数再试一次
        try {
          path = await runCompress(minimal: true);
        } catch (_) {
          path = null;
        }
      }
      // 取消：cancelCompression 后 compressVideo 返回 null；万一刚好压完也直接丢弃产物
      if (cancelToken.cancelled) {
        if (path != null && path.isNotEmpty) {
          try {
            await File(path).delete();
          } catch (_) {}
        }
        return null;
      }
      if (path == null || path.isEmpty) return null;
      final f = File(path);
      if (!await f.exists()) return null;
      final outLen = await f.length();
      if (outLen <= 0) {
        try {
          await f.delete();
        } catch (_) {}
        return null;
      }
      // 2.6.1：只要本地压缩成功就使用压缩产物（即使个别视频压完略大，也避免上传原片后再让服务端二次处理；
      // 尺寸变化会显示在压缩状态文案里）。
      // 2.6.0：压缩产物位于 video_compress 插件缓存目录，上传大文件期间可能被系统/插件清理；
      // 复制到应用临时目录后再交给分片上传，避免传到一半文件失效报网络错误。
      try {
        final dir = await getTemporaryDirectory();
        final copy = File(
            '${dir.path}/lw_upload_${DateTime.now().microsecondsSinceEpoch}.mp4');
        await f.copy(copy.path);
        try {
          await f.delete();
        } catch (_) {}
        return copy;
      } catch (_) {
        return f;
      }
    } catch (_) {
      return null;
    } finally {
      _compressingVideo = false;
      try {
        sub?.unsubscribe();
      } catch (_) {}
    }
  }

  /// 弹窗里的一个阶段进度块：标签 + 状态文字 + 进度条 + 百分比
  Widget _progressBlock(
    String tag,
    ValueListenable<String> status,
    ValueListenable<double?> value,
  ) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
              decoration: BoxDecoration(
                color: AppColors.postItYellow,
                borderRadius: AppTheme.wobblySm,
                border: Border.all(color: AppColors.pencil, width: 1.5),
              ),
              child: Text(
                tag,
                style: AppTheme.headingStyle.copyWith(
                  fontSize: 12,
                  color: AppColors.pencil,
                ),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: ValueListenableBuilder<String>(
                valueListenable: status,
                builder: (_, text, __) => Text(
                  text,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: AppTheme.bodyStyle.copyWith(
                    fontSize: 13,
                    color: AppColors.pencil,
                  ),
                ),
              ),
            ),
          ],
        ),
        const SizedBox(height: 6),
        ValueListenableBuilder<double?>(
          valueListenable: value,
          builder: (_, v, __) {
            final clamped = v == null ? null : v.clamp(0.0, 1.0).toDouble();
            return Row(
              children: [
                Expanded(
                  child: LinearProgressIndicator(
                    value: clamped,
                    minHeight: 8,
                    color: AppColors.blue,
                    backgroundColor: AppColors.oldPaper,
                  ),
                ),
                const SizedBox(width: 8),
                SizedBox(
                  width: 40,
                  child: Text(
                    clamped == null
                        ? '…'
                        : '${(clamped * 100).round()}%',
                    textAlign: TextAlign.right,
                    style: AppTheme.bodyStyle.copyWith(
                      fontSize: 12,
                      color: AppColors.pencil,
                    ),
                  ),
                ),
              ],
            );
          },
        ),
      ],
    );
  }

  Future<void> _upload() async {
    if (_preparing || _uploading) return;
    if (widget.files.isEmpty) {
      if (Navigator.of(context).canPop()) {
        Navigator.of(context).pop(
          const _GalleryUploadOutcome(uploaded: 0, cancelled: 0, failed: 0),
        );
      }
      return;
    }
    if (_single && _desc.text.trim().isEmpty) {
      _toast('单文件上传请填写描述');
      return;
    }
    for (final p in widget.files) {
      final limit = _maxFor(p);
      if (p.compressedFile != null && p.compressedFile!.lengthSync() > limit) {
        _toast('「${p.name}」压缩后仍超过大小上限');
        return;
      }
      final canShrink = p.supportsCompress && p.compressOn && !p.isVideo;
      if (p.compressedFile == null && p.originalSize > limit && !canShrink) {
        _toast('「${p.name}」超过大小上限');
        return;
      }
    }
    final classId = context.read<AuthProvider>().currentClassId;
    if (classId == null || classId.isEmpty) {
      _toast('请先选择班级');
      return;
    }
    final multi = widget.files.length > 1;
    final desc = _desc.text.trim();
    final cancelToken = LwCancelToken();
    _activeCancel = cancelToken;
    _cancelling.value = false;
    setState(() => _uploading = true);
    _stageLabel.value = '准备上传…';
    _compressStatus.value = '等待中';
    _compressValue.value = 0;
    _uploadStatus.value = '等待中';
    _uploadValue.value = 0;
    showDialog(
      context: context,
      barrierDismissible: false,
      builder: (_) => PopScope(
        canPop: false,
        child: AlertDialog(
          backgroundColor: AppColors.background,
          shape: RoundedRectangleBorder(
            borderRadius: AppTheme.wobblyRadius,
            side: const BorderSide(color: AppColors.border, width: 2),
          ),
          content: SizedBox(
            width: 320,
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                ValueListenableBuilder<String>(
                  valueListenable: _stageLabel,
                  builder: (_, label, __) => Text(
                    label,
                    style: AppTheme.headingStyle.copyWith(fontSize: 17),
                  ),
                ),
                const SizedBox(height: 14),
                _progressBlock('压缩', _compressStatus, _compressValue),
                const SizedBox(height: 14),
                _progressBlock('上传', _uploadStatus, _uploadValue),
                const SizedBox(height: 4),
                ValueListenableBuilder<bool>(
                  valueListenable: _cancelling,
                  builder: (_, cancelling, __) => Align(
                    alignment: Alignment.centerRight,
                    child: TextButton(
                      onPressed: cancelling
                          ? null
                          : () {
                              _cancelling.value = true;
                              _stageLabel.value =
                                  _compressingVideo ? '正在取消压缩…' : '正在取消上传…';
                              if (_compressingVideo) {
                                _compressStatus.value = '正在取消压缩…';
                              } else {
                                _uploadStatus.value = '正在取消上传…';
                              }
                              cancelToken.cancel();
                              // 2.4.3：正在本地压缩视频时，先立刻中止转码，再由上传循环跳出
                              if (_compressingVideo) {
                                _cancelNeedsVideoCleanup = true;
                                VideoCompress.cancelCompression()
                                    .catchError((_) {});
                              }
                            },
                      child: Text(cancelling ? '正在取消…' : '取消上传'),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
    final total = widget.files.length;
    var okCount = 0;
    var failCount = 0;
    String? errorMsg;
    try {
      for (var i = 0; i < total; i++) {
        cancelToken.throwIfCancelled();
        final p = widget.files[i];
        final pos = '第 ${i + 1}/$total 个';
        _stageLabel.value = '正在处理$pos文件（共 $total 个）';
        _compressStatus.value = '准备中…';
        _compressValue.value = 0;
        _uploadStatus.value = '等待压缩完成…';
        _uploadValue.value = 0;

        // 2.4.4：预览页自动压缩还在进行时先等它结束，避免同一张图被重复压缩两遍（拖慢上传）
        final queued = _previewJobs[p] ?? p.previewWait;
        if (queued != null) {
          _compressStatus.value = '正在压缩：${p.name}';
          _compressValue.value = null; // 不确定进度
          try {
            await queued;
          } catch (_) {}
          if (!mounted) return;
        }
        if (cancelToken.cancelled) break;

        // 选了压缩：先确保用当前强度压好（没预览过或改了强度未更新预览时补压）
        File toSend = p.compressedFile ?? p.file;
        var didLocalCompress = p.isVideo &&
            p.compressedFile != null &&
            p.compressedFile!.path != p.file.path;
        final needCompress = p.compressOn &&
            p.supportsCompress &&
            (p.compressedFile == null ||
                (p.previewQuality > 0 &&
                    p.previewQuality != p.compressQuality));
        if (needCompress && p.isVideo) {
          _compressStatus.value = '正在压缩视频：${p.name}';
          _compressValue.value = 0;
          final small = await _compressVideo(
            p.file,
            p.compressQuality,
            cancelToken: cancelToken,
            onProgress: (percent) {
              final f = (percent / 100).clamp(0.0, 1.0).toDouble();
              _compressValue.value = f;
              _compressStatus.value =
                  '正在压缩视频：${p.name} · ${percent.round()}%';
            },
          );
          if (cancelToken.cancelled) {
            if (small != null) _deleteQuiet(small);
            break;
          }
          if (small != null) {
            p.compressedFile = small;
            p.previewQuality = p.compressQuality;
            toSend = small;
            didLocalCompress = true;
            final before = p.originalSize > 0 ? p.originalSize : await p.file.length();
            final after = await small.length();
            _compressStatus.value =
                '本地压缩完成：${p.name}（${_mb(before)} → ${_mb(after)} MB）';
          } else {
            _compressStatus.value = '本地压缩不可用，改为上传原片：${p.name}';
          }
          _compressValue.value = 1;
        } else if (needCompress && !p.isVideo && !p.isGif) {
          _compressStatus.value = '正在压缩图片：${p.name}';
          _compressValue.value = null; // 图片压缩库没有进度回调，用不确定进度
          final small = await _compressImage(p.file, p.compressQuality);
          if (cancelToken.cancelled) {
            if (small != null) _deleteQuiet(small);
            break;
          }
          if (small != null) {
            p.compressedFile = small;
            p.previewQuality = p.compressQuality;
            toSend = small;
            _compressStatus.value = '压缩完成：${p.name}';
          } else {
            p.compressedFile = null;
            p.previewQuality = 0;
            _compressStatus.value = '已是最优，将上传原图：${p.name}';
          }
          _compressValue.value = 1;
        } else {
          _compressValue.value = 1;
          _compressStatus.value =
              (p.supportsCompress && p.compressOn) ? '已压缩好，无需再压缩' : '无需压缩，直接上传';
        }
        cancelToken.throwIfCancelled();
        final sendSize = await toSend.length();
        // APP 视频在本机压缩后上传，不再让服务端压缩/转码
        const askVideoCompress = false;

        _uploadStatus.value = '正在上传：${p.name}';
        _uploadValue.value = 0;
        void onUp(double fraction) {
          if (!mounted) return;
          final f = fraction.clamp(0.0, 1.0).toDouble();
          _uploadValue.value = f;
          _uploadStatus.value = f >= 0.999
              ? '上传完成，正在保存…：${p.name}'
              : '正在上传：${p.name} · ${(f * 100).round()}%';
        }

        if (_api.shouldUseChunkedUpload(sendSize)) {
          // 超过服务端单次上传上限：统一走分片；实况照片由服务端从图片内嵌数据恢复 live_video
          await _api.saveGalleryChunked(
            classId,
            toSend,
            desc,
            multi: multi,
            compress: askVideoCompress,
            localProcessed: didLocalCompress,
            compressQuality: p.compressQuality,
            cancelToken: cancelToken,
            onProgress: onUp,
            onFinishing: () {
              if (mounted) {
                _uploadStatus.value = '上传完成，正在保存…：${p.name}';
              }
            },
          );
        } else if (p.liveVideo != null) {
          await _api.saveGallery(
            classId,
            toSend,
            desc,
            liveVideo: p.liveVideo,
            multi: multi,
            cancelToken: cancelToken,
            onProgress: onUp,
          );
        } else {
          await _api.saveGallery(
            classId,
            toSend,
            desc,
            multi: multi,
            compress: askVideoCompress,
            localProcessed: didLocalCompress,
            compressQuality: p.compressQuality,
            cancelToken: cancelToken,
            onProgress: onUp,
          );
        }
        okCount++;
        _uploadValue.value = 1;
        _uploadStatus.value = '上传完成：${p.name}';
        _stageLabel.value = '已完成$pos文件（共 $total 个）';
      }
    } on ApiException catch (e) {
      if (!cancelToken.cancelled) {
        failCount++;
        errorMsg = e.message.isEmpty ? '上传失败' : e.message;
      }
    } catch (_) {
      if (!cancelToken.cancelled) {
        failCount++;
        errorMsg = '网络错误，请检查网络后重试';
      }
    } finally {
      if (_cancelNeedsVideoCleanup) {
        _cancelNeedsVideoCleanup = false;
        // 取消压缩后清掉插件缓存目录里的半成品（此时上传已中止，不会误删还需上传的文件）
        try {
          await VideoCompress.deleteAllCache();
        } catch (_) {}
      }
      cancelToken.closeClient();
      if (mounted) setState(() => _uploading = false);
      _activeCancel = null;
    }
    if (!mounted) return;
    Navigator.pop(context); // 关闭进度弹窗
    if (cancelToken.cancelled) {
      var cancelledCount = total - okCount - failCount;
      if (cancelledCount < 0) cancelledCount = 0;
      Navigator.pop(
        context,
        _GalleryUploadOutcome(
          uploaded: okCount,
          cancelled: cancelledCount,
          failed: failCount,
        ),
      );
      return;
    }
    if (errorMsg != null) {
      _toast(errorMsg);
      return;
    }
    Navigator.pop(
      context,
      _GalleryUploadOutcome(uploaded: okCount, cancelled: 0, failed: 0),
    );
  }

  void _deleteQuiet(File f) {
    Future<void>(() async {
      try {
        await f.delete();
      } catch (_) {}
    });
  }

  void _clearPreview(GalleryPendingFile p) {
    final old = p.compressedFile;
    p.compressedFile = null;
    p.previewQuality = 0;
    p.compressError = null;
    if (old != null) _deleteQuiet(old);
  }

  Widget _fileCard(GalleryPendingFile p, int index) {
    // 2.4.3：与网页端（手机宽度）布局一致：
    // 文件名 → 原图 | 预览图 → 压缩/不压缩 → 压缩参数面板（网页端的右侧挪到下方）
    return _compressCard(p, index);
  }

  Widget _compressCard(GalleryPendingFile p, int index) {
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.white,
        border: Border.all(color: AppColors.pencil, width: 2),
        borderRadius: AppTheme.wobblyRadius,
        boxShadow: AppTheme.hardShadowSm,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Text.rich(
                  TextSpan(
                    children: [
                      TextSpan(
                        text: p.name,
                        style: AppTheme.bodyStyle.copyWith(
                          fontSize: 14,
                          color: AppColors.pencil,
                        ),
                      ),
                      TextSpan(
                        text: '  ·  ${_mb(p.originalSize)}MB',
                        style: AppTheme.bodyStyle.copyWith(
                          fontSize: 12,
                          color: AppColors.muted,
                        ),
                      ),
                    ],
                  ),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              const SizedBox(width: 8),
              Tooltip(
                message: '移除',
                child: GestureDetector(
                  onTap: _uploading ? null : () => _remove(index),
                  behavior: HitTestBehavior.opaque,
                  child: Container(
                    width: 28,
                    height: 28,
                    decoration: BoxDecoration(
                      color: AppColors.white,
                      shape: BoxShape.circle,
                      border: Border.all(color: AppColors.pencil, width: 2),
                    ),
                    child: const Icon(
                      Icons.close,
                      size: 16,
                      color: AppColors.pencil,
                    ),
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              Expanded(child: _cmpThumb(p, false)),
              const SizedBox(width: 10),
              Expanded(child: _cmpThumb(p, true)),
            ],
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              Expanded(
                child: _miniChoice(
                  '压缩',
                  p.compressOn && p.supportsCompress,
                  p.supportsCompress
                      ? () {
                          if (_uploading) return;
                          setState(() => p.compressOn = true);
                        }
                      : null,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: _miniChoice(
                  '不压缩',
                  !p.compressOn,
                  () {
                    if (_uploading) return;
                    setState(() {
                      p.compressOn = false;
                      _clearPreview(p);
                    });
                  },
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Container(
            padding: const EdgeInsets.fromLTRB(10, 8, 10, 10),
            decoration: BoxDecoration(
              color: AppColors.paper,
              border: Border.all(color: AppColors.softLine, width: 1.5),
              borderRadius: AppTheme.wobblySm,
            ),
            child: p.compressOn && p.supportsCompress
                ? _cmpControls(p)
                : _cmpPlaceholder(p),
          ),
          if (p.compressError != null && p.compressError!.isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(
              p.compressError!,
              style: AppTheme.bodyStyle
                  .copyWith(fontSize: 12, color: AppColors.red),
            ),
          ],
        ],
      ),
    );
  }

  /// 原图 / 预览图缩略位：点击任意一张打开单图查看（不再做放大镜图标）
  Widget _cmpThumb(GalleryPendingFile p, bool isPreview) {
    final file = isPreview ? p.compressedFile : p.file;
    final bool visualReady;
    Widget? visual;
    if (isPreview) {
      visualReady = !p.isVideo && file != null;
      if (visualReady) {
        visual = Image.file(file, fit: BoxFit.cover, cacheWidth: 360);
      }
    } else {
      visualReady = true;
      if (p.isVideo) {
        visual = _LocalVideoThumb(file: p.file);
      } else {
        visual = Image.file(p.file, fit: BoxFit.cover, cacheWidth: 360);
      }
    }

    String placeholder = '';
    if (!visualReady) {
      if (p.isVideo) {
        placeholder = p.compressOn
            ? '上传时本地压缩\n不支持提前预览'
            : '不压缩将上传原片\n不支持提前预览';
      } else if (p.isGif || p.liveVideo != null) {
        placeholder =
            isPreview ? '${p.isGif ? 'GIF 保留动画' : '实况照片保留原样'}\n不压缩' : '原图';
      } else if (isPreview) {
        if (p.compressing) {
          placeholder = '正在压缩…';
        } else {
          placeholder =
              p.compressOn ? '点下方「生成预览」\n查看压缩效果' : '选择压缩后查看预览图';
        }
      } else {
        placeholder = '原图';
      }
    }

    final label = isPreview ? '预览' : (p.isVideo ? '原片' : '原图');
    final canOpen = !p.isVideo && file != null;
    return GestureDetector(
      onTap: canOpen ? () => _openPreview(file, label) : null,
      child: Container(
        height: 120,
        decoration: BoxDecoration(
          color: AppColors.oldPaper,
          border: Border.all(color: AppColors.pencil, width: 1.5),
          borderRadius: AppTheme.wobblySm,
        ),
        clipBehavior: Clip.antiAlias,
        child: Stack(
          fit: StackFit.expand,
          children: [
            if (visual != null)
              visual
            else
              Center(
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 8),
                  child: Text(
                    placeholder,
                    textAlign: TextAlign.center,
                    style: AppTheme.bodyStyle
                        .copyWith(fontSize: 12, color: AppColors.muted),
                  ),
                ),
              ),
            if (visualReady && (isPreview ? p.compressedFile != null : true))
              Positioned(
                left: 5,
                bottom: 5,
                child: Container(
                  padding:
                      const EdgeInsets.symmetric(horizontal: 7, vertical: 1),
                  decoration: BoxDecoration(
                    color: isPreview
                        ? const Color(0xDD2D7A46)
                        : const Color(0x99000000),
                    borderRadius: BorderRadius.circular(999),
                  ),
                  child: Text(label,
                      style:
                          const TextStyle(fontSize: 10, color: Colors.white)),
                ),
              ),
          ],
        ),
      ),
    );
  }

  /// 选「压缩」时的下方参数面板：强度 + 大小 + 生成/更新预览（改强度不自动刷新预览）
  Widget _cmpControls(GalleryPendingFile p) {
    final q = p.compressQuality;
    final ratio = q >= 88 ? 0.30 : (q >= 78 ? 0.20 : 0.13);
    final stale = p.compressedFile != null &&
        p.previewQuality > 0 &&
        p.previewQuality != q;
    final estimate = stale
        ? '强度已改为 $q%，点「更新预览」刷新'
        : (p.compressedFile != null
            ? '压缩后 ${_mb(p.compressedFile!.lengthSync())}MB（实测）'
            : '预估约 ${_mb((p.originalSize * ratio).round())}MB（原 ${_mb(p.originalSize)}MB）');
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Row(
          children: [
            Text('压缩强度',
                style: AppTheme.bodyStyle
                    .copyWith(fontSize: 13, color: AppColors.muted)),
            Expanded(
              child: Slider(
                value: q.toDouble(),
                min: 60,
                max: 95,
                divisions: 7,
                activeColor: AppColors.blue,
                onChanged: _uploading
                    ? null
                    : (v) => setState(() => p.compressQuality = v.round()),
              ),
            ),
            Text('$q%',
                style: AppTheme.bodyStyle
                    .copyWith(fontSize: 13, color: AppColors.pencil)),
          ],
        ),
        const SizedBox(height: 2),
        Text(estimate,
            style: AppTheme.bodyStyle
                .copyWith(fontSize: 13, color: AppColors.blue)),
        const SizedBox(height: 6),
        if (p.isVideo)
          Text(
            '视频在上传时本地压缩为 H.264（所有设备都能播放），耗时较长请耐心等待',
            style: AppTheme.bodyStyle
                .copyWith(fontSize: 12, color: AppColors.muted),
          )
        else
          Align(
            alignment: Alignment.centerLeft,
            child: GestureDetector(
              onTap: (_uploading || p.compressing)
                  ? null
                  : () => _generatePreview(p),
              child: Container(
                padding:
                    const EdgeInsets.symmetric(horizontal: 12, vertical: 7),
                decoration: BoxDecoration(
                  color: AppColors.white,
                  border: Border.all(color: AppColors.pencil, width: 1.5),
                  borderRadius: AppTheme.wobblySm,
                  boxShadow: AppTheme.hardShadowSm,
                ),
                child: Text(
                  p.compressing
                      ? '压缩中…'
                      : (p.compressedFile != null ? '更新预览' : '生成预览'),
                  style: AppTheme.bodyStyle
                      .copyWith(fontSize: 13, color: AppColors.pencil),
                ),
              ),
            ),
          ),
      ],
    );
  }

  /// 选「不压缩」/ GIF / 实况时的下方占位提醒
  Widget _cmpPlaceholder(GalleryPendingFile p) {
    final String title;
    if (!p.supportsCompress) {
      title = p.isGif ? 'GIF 保留动画，将上传原文件' : '实况照片保留原样，将上传原文件';
    } else {
      title = '将上传原始文件';
    }
    return Center(
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 10),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(title,
                textAlign: TextAlign.center,
                style: AppTheme.bodyStyle
                    .copyWith(fontSize: 13, color: AppColors.muted)),
            const SizedBox(height: 2),
            Text('${_mb(p.originalSize)}MB',
                style: AppTheme.headingStyle
                    .copyWith(fontSize: 16, color: AppColors.pencil)),
          ],
        ),
      ),
    );
  }

  /// 点「生成预览 / 更新预览」：本地压一次并把结果放到预览位。
  /// 2.4.4：记录进行中的任务，上传前若预览还在压缩会等它结束，避免重复压缩。
  Future<void> _generatePreview(GalleryPendingFile p) async {
    if (!mounted ||
        p.isVideo ||
        !p.supportsCompress ||
        p.compressing ||
        _uploading) return;
    final job = _runGeneratePreview(p);
    _previewJobs[p] = job;
    try {
      await job;
    } finally {
      if (identical(_previewJobs[p], job)) _previewJobs.remove(p);
    }
  }

  Future<void> _runGeneratePreview(GalleryPendingFile p) async {
    setState(() {
      p.compressing = true;
      p.compressError = null;
    });
    try {
      final out = await _compressImage(p.file, p.compressQuality);
      if (!mounted) return;
      setState(() {
        p.compressing = false;
        if (out != null) {
          final old = p.compressedFile;
          p.compressedFile = out;
          p.previewQuality = p.compressQuality;
          p.compressError = null;
          if (old != null) _deleteQuiet(old);
        } else {
          p.compressedFile = null;
          p.previewQuality = 0;
          p.compressError = '已是最优，压缩后反而更大，将上传原图';
        }
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        p.compressing = false;
        p.compressError = '压缩失败：$e';
      });
    }
  }

  /// 打开单张原图 / 预览图查看（不做并排对比、不显示放大镜按钮）
  void _openPreview(File file, String label) {
    Navigator.push(
      context,
      MaterialPageRoute(
        builder: (_) => _MediaPreviewScreen(file: file, label: label),
      ),
    );
  }

  Widget _miniChoice(String label, bool active, VoidCallback? onTap) {
    final enabled = onTap != null && !_uploading;
    return GestureDetector(
      onTap: enabled ? onTap : null,
      behavior: HitTestBehavior.opaque,
      child: Opacity(
        opacity: onTap == null ? 0.45 : 1,
        child: Container(
          height: 40,
          alignment: Alignment.center,
          decoration: BoxDecoration(
            color: active ? AppColors.pencil : AppColors.white,
            border: Border.all(color: AppColors.pencil, width: 2),
            borderRadius: AppTheme.wobblySm,
          ),
          child: Text(
            label,
            style: AppTheme.headingStyle.copyWith(
              fontSize: 15,
              color: active ? AppColors.white : AppColors.pencil,
            ),
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final count = _desc.text.length;
    return Scaffold(
      appBar: AppBar(
        title: Text(_single ? '上传文件' : '上传 ${widget.files.length} 个文件'),
        backgroundColor: AppColors.background,
        foregroundColor: AppColors.pencil,
      ),
      body: PaperTexture(
        child: _preparing
            ? const Center(
                child: CircularProgressIndicator(color: AppColors.red),
              )
            : Column(
                children: [
                  Expanded(
                    child: ListView.separated(
                      key: const ValueKey('uploadReviewList'),
                      padding: const EdgeInsets.all(14),
                      itemCount: widget.files.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 14),
                      itemBuilder: (_, i) => _fileCard(widget.files[i], i),
                    ),
                  ),
                  Container(
                    padding: const EdgeInsets.fromLTRB(14, 8, 14, 12),
                    decoration: BoxDecoration(
                      color: AppColors.background,
                      border: Border(
                        top: BorderSide(color: AppColors.border, width: 2),
                      ),
                    ),
                    child: SafeArea(
                      top: false,
                      child: Row(
                        crossAxisAlignment: CrossAxisAlignment.end,
                        children: [
                          Expanded(
                            child: TextField(
                              controller: _desc,
                              maxLines: 2,
                              maxLength: 500,
                              onChanged: (_) => setState(() {}),
                              decoration: InputDecoration(
                                hintText: _single
                                    ? '描述这个文件（必填）'
                                    : '多文件描述（可不填，留空显示未填写描述）',
                                counterText: '',
                              ),
                            ),
                          ),
                          const SizedBox(width: 12),
                          Column(
                            mainAxisSize: MainAxisSize.min,
                            crossAxisAlignment: CrossAxisAlignment.end,
                            children: [
                              Text(
                                '$count/500',
                                style: AppTheme.bodyStyle.copyWith(
                                  fontSize: 11,
                                  color: AppColors.muted,
                                ),
                              ),
                              const SizedBox(height: 4),
                              HandDrawnButton(
                                label: _uploading ? '上传中…' : '上传',
                                onPressed: _uploading ? null : _upload,
                              ),
                            ],
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              ),
      ),
    );
  }
}

/// 上传预览页的本地视频首帧（暂停，不自动播放）。
class _LocalVideoThumb extends StatefulWidget {
  final File file;
  const _LocalVideoThumb({required this.file});

  @override
  State<_LocalVideoThumb> createState() => _LocalVideoThumbState();
}

class _LocalVideoThumbState extends State<_LocalVideoThumb> {
  VideoPlayerController? _controller;

  @override
  void initState() {
    super.initState();
    final c = VideoPlayerController.file(widget.file);
    _controller = c;
    c.initialize().then((_) async {
      if (!mounted) return;
      await c.setVolume(0);
      await c.seekTo(Duration.zero);
      await c.pause();
      if (mounted) setState(() {});
    }).catchError((_) {});
  }

  @override
  void dispose() {
    _controller?.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final c = _controller;
    if (c == null || !c.value.isInitialized) {
      return const Center(
        child: Icon(Icons.videocam_outlined, size: 34),
      );
    }
    return FittedBox(
      fit: BoxFit.cover,
      clipBehavior: Clip.hardEdge,
      child: SizedBox(
        width: c.value.size.width,
        height: c.value.size.height,
        child: Stack(
          alignment: Alignment.center,
          children: [
            VideoPlayer(c),
            const Icon(Icons.play_circle_outline,
                color: Colors.white, size: 30),
          ],
        ),
      ),
    );
  }
}

/// 单张原图 / 预览图查看页（可双指缩放；不做并排对比）
class _MediaPreviewScreen extends StatelessWidget {
  final File file;
  final String label;
  const _MediaPreviewScreen({required this.file, required this.label});

  static String _fmt(File f) {
    final b = f.lengthSync();
    return b < 1024 * 1024
        ? '${(b / 1024).toStringAsFixed(1)} KB'
        : '${(b / 1024 / 1024).toStringAsFixed(2)} MB';
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: Colors.black,
      appBar: AppBar(
        title: Text('$label ${_fmt(file)}'),
        backgroundColor: AppColors.paper,
        foregroundColor: AppColors.pencil,
      ),
      body: InteractiveViewer(
        minScale: 0.5,
        maxScale: 4,
        child: Center(child: Image.file(file, fit: BoxFit.contain)),
      ),
    );
  }
}
