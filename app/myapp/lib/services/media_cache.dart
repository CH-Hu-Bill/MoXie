import 'dart:io';

import 'package:flutter_cache_manager/flutter_cache_manager.dart';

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
  /// 视频单文件可达上百 MB，这里按「对象数」而非「字节」控制，
  /// 200 → 600 条 + 30 天，配合 URL 归一后才能真正复用。
  static final CacheManager manager = CacheManager(
    Config(
      'lwMediaCache',
      stalePeriod: const Duration(days: 30),
      maxNrOfCacheObjects: 600,
      repo: JsonCacheInfoRepository(databaseName: 'lwMediaCache'),
      fileService: HttpFileService(),
    ),
  );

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

  /// 后台预热（不阻塞 UI）。已缓存时直接返回，不会重复下载。
  static void warm(String url) {
    manager.getSingleFile(url, key: keyOf(url)).then((_) {}).catchError((_) {});
  }
}
