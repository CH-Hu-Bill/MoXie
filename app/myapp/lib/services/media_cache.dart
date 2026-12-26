import 'dart:convert';
import 'dart:io';

import 'package:flutter_cache_manager/flutter_cache_manager.dart';
import 'package:path_provider/path_provider.dart';

import 'storage_service.dart';

/// 媒体缓存工具：把「同一份文件的不同访问地址」归一到同一个缓存 key。
///
/// 背景（P0 缓存失效根因）：
///   服务端 `app_api.php` 用 `lwBaseUrl()`（即 `$_SERVER['HTTP_HOST']`）拼绝对
///   URL 返回给 APP，形如 `http://192.168.1.10:8000/upload.php?class_id=X&file=Y`。
///   一旦用户换了访问方式（域名 / 内网 IP / 端口），同一个文件的 URL 就变了。
///   `flutter_cache_manager` 以 **URL 字符串** 作为缓存 key，于是：
///     - 旧缓存永远命中不到（缓存"存了但没生效"）；
///     - 每换一次地址就重新下载一份（"缓存越用越大"）。
///
/// 做法：
///   缓存 key 只用「路径 + 查询参数」（丢弃 scheme/host/port）。
///   同一份文件在任何访问地址下都落到同一个 key，缓存自然复用。
///   文件名本身是 32 位随机 hex（服务端保证内容不可变），因此不会串数据。
class MediaCache {
  MediaCache._();

  /// 统一缓存管理器：显式配置容量与有效期，避免默认 200 条过早淘汰。
  /// 2.4.6 严格班级闭环：媒体请求附带当前登录令牌（同时服务端链接已带 HMAC 签名，兼容旧版 APP）
  static Map<String, String> get authHeaders {
    final token = StorageService().getToken();
    if (token == null || token.isEmpty) return const {};
    return {'Authorization': 'Bearer $token'};
  }

  static final CacheManager manager = CacheManager(
    Config(
      'lwMediaCache',
      stalePeriod: const Duration(days: 30),
      maxNrOfCacheObjects: 600,
      repo: JsonCacheInfoRepository(databaseName: 'lwMediaCache'),
      fileService: HttpFileService(),
    ),
  );

  /// 缓存总大小上限（字节）。flutter_cache_manager 只按「条数」淘汰，
  /// 视频/大图会迅速把体积顶到几百 MB（用户实测 600MB+），所以这里再加一道字节上限。
  static const int maxBytes = 300 * 1024 * 1024; // 300MB

  /// 缓存目录（与 CacheManager 的 Config key 同名）
  static Future<Directory> _dir() async {
    final tmp = await getTemporaryDirectory();
    return Directory('${tmp.path}/lwMediaCache');
  }

  /// 缓存统计：条目数 + 总字节
  static Future<({int count, int bytes})> stats() async {
    try {
      final d = await _dir();
      if (!await d.exists()) return (count: 0, bytes: 0);
      int count = 0, bytes = 0;
      await for (final e in d.list()) {
        if (e is File) {
          count++;
          try {
            bytes += await e.length();
          } catch (_) {}
        }
      }
      return (count: count, bytes: bytes);
    } catch (_) {
      return (count: 0, bytes: 0);
    }
  }

  /// 超出上限时按「最久未使用」淘汰，直到回到上限以内。返回删除的文件数。
  ///
  /// 2.4.3：之前直接 unlink 文件，会留下失效的缓存索引（命中后拿到不存在的文件 →
  /// 图片裂开/重新下载）。现在按索引（lwMediaCache.json）用 key 调 removeFile，
  /// 索引和文件一起清，缓存命中率才稳定，也避免旧缓存占满存储。
  static Future<int> enforceLimit({int? limitBytes}) async {
    final limit = limitBytes ?? maxBytes;
    try {
      final d = await _dir();
      if (!await d.exists()) return 0;
      final support = await getApplicationSupportDirectory();
      final idx = File('${support.path}/lwMediaCache.json');
      if (!await idx.exists()) return 0;
      final raw = await idx.readAsString();
      final decoded = jsonDecode(raw);
      if (decoded is! List) return 0;
      final entries = <({String key, File file, int len, int touched})>[];
      int total = 0;
      for (final e in decoded) {
        if (e is! Map) continue;
        final key = (e['key'] ?? e['url'] ?? '').toString();
        final rel = (e['relativePath'] ?? '').toString();
        if (key.isEmpty || rel.isEmpty) continue;
        final f = File('${d.path}/$rel');
        try {
          if (!await f.exists()) continue;
          final len = await f.length();
          total += len;
          entries.add((
            key: key,
            file: f,
            len: len,
            touched: e['touched'] is int ? e['touched'] as int : 0,
          ));
        } catch (_) {}
      }
      if (total <= limit) return 0;
      entries.sort((a, b) => a.touched.compareTo(b.touched)); // 最久未用的在前
      int removed = 0;
      for (final e in entries) {
        if (total <= limit) break;
        try {
          await manager.removeFile(e.key);
          if (await e.file.exists()) await e.file.delete();
          total -= e.len;
          removed++;
        } catch (_) {}
      }
      return removed;
    } catch (_) {
      return 0;
    }
  }

  static DateTime? _lastLimitCheck;

  /// 节流的容量检查：图集加载后调用即可，无需阻塞 UI。
  static void maybeEnforceLimit() {
    final now = DateTime.now();
    if (_lastLimitCheck != null &&
        now.difference(_lastLimitCheck!) < const Duration(minutes: 30)) {
      return;
    }
    _lastLimitCheck = now;
    enforceLimit();
  }

  /// 清空缓存（文件 + 索引）
  static Future<void> clear() async {
    _lastLimitCheck = null;
    try {
      await manager.emptyCache();
    } catch (_) {}
    try {
      final d = await _dir();
      if (await d.exists()) {
        await for (final e in d.list()) {
          try {
            await e.delete(recursive: true);
          } catch (_) {}
        }
      }
    } catch (_) {}
  }

  /// 人类可读的大小
  static String fmtBytes(int bytes) {
    if (bytes < 1024) return '$bytes B';
    if (bytes < 1024 * 1024) return '${(bytes / 1024).toStringAsFixed(1)} KB';
    if (bytes < 1024 * 1024 * 1024) {
      return '${(bytes / 1024 / 1024).toStringAsFixed(1)} MB';
    }
    return '${(bytes / 1024 / 1024 / 1024).toStringAsFixed(2)} GB';
  }

  /// 把绝对 URL 归一成稳定的缓存 key。
  ///
  /// `http://a:8000/upload.php?class_id=X&file=Y` → `/upload.php?class_id=X&file=Y`
  /// 已经是相对路径 / 非 http(s) 的一律原样返回。
  static String keyOf(String url) {
    final uri = Uri.tryParse(url);
    if (uri == null || !uri.hasScheme) return url;
    if (uri.scheme != 'http' && uri.scheme != 'https') return url;
    final path = uri.path.isEmpty ? '/' : uri.path;
    return uri.hasQuery ? '$path?${uri.query}' : path;
  }

  /// 只读缓存（不触发下载）。命中返回 File，未命中返回 null。
  static Future<File?> peek(String url) async {
    try {
      final info = await manager.getFileFromCache(keyOf(url));
      final f = info?.file;
      if (f != null && f.existsSync()) return f;
    } catch (_) {}
    return null;
  }

  /// 取文件：命中缓存直接返回本地文件，未命中才下载并写入缓存。
  static Future<File> file(String url) => manager.getSingleFile(
        url,
        key: keyOf(url),
      );

  /// 显式「离线保存」：把整个文件写入缓存（视频体积大，不自动预热）。
  /// 2.2.x：原先缩略图/灯箱播放时都会自动 warm 整个视频，
  /// 几十条视频就能把存储顶到 600MB+（用户实测）。现在只在用户主动点「离线保存」时缓存。
  static Future<File?> saveOffline(String url) async {
    try {
      final f = await manager.getSingleFile(url, key: keyOf(url));
      // 写入后顺手做一次上限检查，避免越用越大
      enforceLimit();
      return f;
    } catch (_) {
      return null;
    }
  }
}
