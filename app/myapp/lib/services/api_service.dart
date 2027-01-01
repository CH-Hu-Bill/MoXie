import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math';
import 'dart:ui' show VoidCallback;
import 'package:http/http.dart' as http;
import '../config/api_config.dart';

/// 上传取消令牌：取消时关闭当前请求的 http.Client，并让分片循环尽快停止。
/// 2.4.4：同一令牌复用同一个 Client（分片上传共用一条 keep-alive 连接，减少握手耗时）
class LwCancelToken {
  bool cancelled = false;
  http.Client? _client;

  void throwIfCancelled() {
    if (cancelled) {
      throw ApiException('已取消上传', code: 'CANCELLED');
    }
  }

  http.Client ensureClient() => _client ??= http.Client();

  /// 关闭当前连接（超时/上传结束/取消时调用）；不标记取消
  void closeClient() {
    final c = _client;
    _client = null;
    if (c != null) {
      try {
        c.close();
      } catch (_) {}
    }
  }

  void cancel() {
    cancelled = true;
    closeClient();
  }
}

/// 带发送进度的 multipart 请求：统计已经写出的字节数，用于「上传进度」百分比。
class LwProgressMultipartRequest extends http.MultipartRequest {
  final void Function(int sent, int total)? onProgress;

  LwProgressMultipartRequest(super.method, super.url, {this.onProgress});

  @override
  http.ByteStream finalize() {
    final total = contentLength;
    final inner = super.finalize();
    final cb = onProgress;
    if (cb == null || total <= 0) return inner;
    var sent = 0;
    final stream = inner.transform(
      StreamTransformer<List<int>, List<int>>.fromHandlers(
        handleData: (chunk, sink) {
          sent += chunk.length;
          cb(sent > total ? total : sent, total);
          sink.add(chunk);
        },
      ),
    );
    return http.ByteStream(stream);
  }
}

class ApiException implements Exception {
  final String message;
  final String? code;
  final int statusCode;

  ApiException(this.message, {this.code, this.statusCode = 400});

  @override
  String toString() => message;
}

class ApiService {
  static final ApiService _instance = ApiService._internal();
  factory ApiService() => _instance;
  ApiService._internal();

  String? _token;
  VoidCallback? onClassAuthExpired;

  /// 服务端按 php.ini 计算的安全上传上限（get_rev/get_gallery 响应自动带回）
  int _uploadChunkBytes = 1536 * 1024;
  int _singleUploadBytes = 1536 * 1024;

  void setToken(String? token) => _token = token;
  String? get token => _token;

  /// 超过该大小就走分片上传（避免默认 PHP 2M/8M 限制导致“缺少 action 参数”）
  bool shouldUseChunkedUpload(int bytes) => bytes > _singleUploadBytes;
  int get uploadChunkBytes => _uploadChunkBytes;

  void _captureUploadLimits(dynamic data) {
    if (data is! Map) return;
    final limits = data['upload_limits'];
    if (limits is! Map) return;
    final chunk = limits['chunk'];
    final single = limits['single'];
    if (chunk is num && chunk >= 64 * 1024) {
      _uploadChunkBytes = chunk.toInt();
    }
    if (single is num && single >= 64 * 1024) {
      _singleUploadBytes = single.toInt();
    }
  }

  String get _baseUrl => ApiConfig.baseUrl;

  Future<Map<String, dynamic>> _post(String action,
      {Map<String, String>? fields,
      Map<String, dynamic>? body,
      LwCancelToken? cancelToken,
      Duration timeout = const Duration(seconds: 30)}) async {
    final uri = Uri.parse(ApiConfig.apiEndpoint);
    final request = http.MultipartRequest('POST', uri);

    request.fields['action'] = action;
    if (fields != null) {
      fields.forEach((key, value) {
        request.fields[key] = value;
      });
    }
    if (body != null) {
      body.forEach((key, value) {
        if (value is List) {
          request.fields[key] = jsonEncode(value);
        } else {
          request.fields[key] = value.toString();
        }
      });
    }
    if (_token != null) {
      request.headers['Authorization'] = 'Bearer $_token';
    }

    final response = await _sendRequest(
      request,
      timeout,
      '请求超时，请检查网络连接',
      cancelToken: cancelToken,
    );
    return _handleResponse(response);
  }

  /// 普通请求共用一个长连接 Client（省去每次重新握手/TLS 协商，轮询更省流量）
  static final http.Client _sharedClient = http.Client();

  Future<http.Response> _sendRequest(
    http.BaseRequest request,
    Duration timeout,
    String timeoutMessage, {
    LwCancelToken? cancelToken,
  }) async {
    cancelToken?.throwIfCancelled();
    final client =
        cancelToken != null ? cancelToken.ensureClient() : _sharedClient;
    try {
      final streamedResponse = await client.send(request).timeout(
        timeout,
        onTimeout: () {
          // 上传令牌：超时即关闭连接，下一次请求会重新建连；普通请求的共享 Client 不关闭
          if (cancelToken != null) cancelToken.closeClient();
          throw ApiException(timeoutMessage);
        },
      );
      final response = await http.Response.fromStream(streamedResponse);
      cancelToken?.throwIfCancelled();
      return response;
    } catch (e) {
      if (cancelToken?.cancelled == true) {
        throw ApiException('已取消上传', code: 'CANCELLED');
      }
      if (e is ApiException) rethrow;
      rethrow;
    }
  }

  Future<Map<String, dynamic>> _postWithFile(
    String action,
    Map<String, String> fields,
    String fileField,
    File file,
    String filename, {
    LwCancelToken? cancelToken,
  }) async {
    final uri = Uri.parse(ApiConfig.apiEndpoint);
    final request = http.MultipartRequest('POST', uri);

    request.fields['action'] = action;
    fields.forEach((key, value) {
      request.fields[key] = value;
    });
    if (_token != null) {
      request.headers['Authorization'] = 'Bearer $_token';
    }
    request.files.add(await http.MultipartFile.fromPath(fileField, file.path,
        filename: filename));

    final response = await _sendRequest(
      request,
      const Duration(seconds: 60),
      '上传超时，请重试',
      cancelToken: cancelToken,
    );
    return _handleResponse(response);
  }

  Future<Map<String, dynamic>> _postWithFiles(
    String action,
    Map<String, String> fields,
    Map<String, File> files, {
    LwCancelToken? cancelToken,
    void Function(int sent, int total)? onProgress,
  }) async {
    final uri = Uri.parse(ApiConfig.apiEndpoint);
    final request =
        LwProgressMultipartRequest('POST', uri, onProgress: onProgress);

    request.fields['action'] = action;
    fields.forEach((key, value) {
      request.fields[key] = value;
    });
    if (_token != null) {
      request.headers['Authorization'] = 'Bearer $_token';
    }
    for (final entry in files.entries) {
      final path = entry.value.path;
      final segments = entry.value.uri.pathSegments;
      final filename = segments.isNotEmpty
          ? segments.last
          : '${entry.key}_${DateTime.now().millisecondsSinceEpoch}';
      request.files.add(await http.MultipartFile.fromPath(
        entry.key,
        path,
        filename: filename,
      ));
    }

    final response = await _sendRequest(
      request,
      const Duration(seconds: 300),
      '上传超时，请重试',
      cancelToken: cancelToken,
    );
    return _handleResponse(response);
  }

  /// 发送一个内存中的分片（图集 1GB 分片上传专用）。
  Future<Map<String, dynamic>> _postMultipartBytes(
    String action,
    Map<String, String> fields,
    String fileField,
    List<int> bytes,
    String filename, {
    LwCancelToken? cancelToken,
  }) async {
    final uri = Uri.parse(ApiConfig.apiEndpoint);
    final request = http.MultipartRequest('POST', uri);
    request.fields['action'] = action;
    fields.forEach((key, value) => request.fields[key] = value);
    if (_token != null) request.headers['Authorization'] = 'Bearer $_token';
    request.files.add(http.MultipartFile.fromBytes(
      fileField,
      bytes,
      filename: filename,
    ));
    final response = await _sendRequest(
      request,
      const Duration(seconds: 120),
      '分片上传超时，请重试',
      cancelToken: cancelToken,
    );
    return _handleResponse(response);
  }

  Map<String, dynamic> _handleResponse(http.Response response) {
    if (response.body.isEmpty) {
      throw ApiException('服务器返回空响应', statusCode: response.statusCode);
    }
    Map<String, dynamic> json;
    try {
      json = jsonDecode(response.body) as Map<String, dynamic>;
    } catch (_) {
      throw ApiException('服务器响应格式错误', statusCode: response.statusCode);
    }
    if (json['success'] != true) {
      final code = json['code']?.toString();
      if (code == 'CLASS_AUTH_EXPIRED' ||
          code == 'CLASS_NOT_BOUND' ||
          code == 'CLASS_DELETED') {
        onClassAuthExpired?.call();
      }
      throw ApiException(
        json['error']?.toString() ?? '请求失败',
        code: code,
        statusCode: response.statusCode,
      );
    }
    _captureUploadLimits(json['data']);
    return json;
  }

  String get _normalizedBaseUrl => _baseUrl.replaceAll(RegExp(r'/+$'), '');

  String resolveImageUrl(String relativeUrl) {
    final url = relativeUrl.trim();
    if (url.startsWith('http://') ||
        url.startsWith('https://') ||
        url.startsWith('data:')) {
      return url;
    }
    return '$_normalizedBaseUrl/${url.replaceFirst(RegExp(r'^/+'), '')}';
  }

  /// 把 HTML 中 <img src> 的相对地址补全为服务器绝对地址（APP 渲染史记图片用）。
  String resolveHtmlImageUrls(String html) {
    if (html.isEmpty) return html;
    try {
      return html.replaceAllMapped(
        RegExp(r'''(<img\b[^>]*?\bsrc=)(["'])([^"']+)\2''',
            caseSensitive: false),
        (m) {
          final quote = m.group(2)!;
          return '${m.group(1)}$quote${resolveImageUrl(m.group(3)!)}$quote';
        },
      );
    } catch (_) {
      return html;
    }
  }

  /// 补全 Quill Delta JSON 中图片/视频嵌入的相对地址（APP 编辑历史史记时使用）。
  String resolveDeltaImageUrls(String delta) {
    if (delta.isEmpty) return delta;
    try {
      final decoded = jsonDecode(delta);
      if (decoded is! List) return delta;
      var changed = false;
      for (final op in decoded) {
        if (op is! Map) continue;
        final insert = op['insert'];
        if (insert is Map) {
          for (final key in const ['image', 'video']) {
            final val = insert[key];
            if (val is String && val.isNotEmpty) {
              final resolved = resolveImageUrl(val);
              if (resolved != val) {
                insert[key] = resolved;
                changed = true;
              }
            }
          }
        }
      }
      return changed ? jsonEncode(decoded) : delta;
    } catch (_) {
      return delta;
    }
  }

  // ── Auth ──

  Future<Map<String, dynamic>> login(String username, String password) {
    return _post('login', fields: {
      'username': username,
      'password': password,
    });
  }

  Future<Map<String, dynamic>> register(String username, String password) {
    return _post('register', fields: {
      'username': username,
      'password': password,
    });
  }

  Future<Map<String, dynamic>> autoLogin() {
    return _post('auto_login');
  }

  Future<void> logout() {
    return _post('logout');
  }

  Future<void> deleteAccount() {
    return _post('delete_account');
  }

  // ── Classes ──

  Future<List<dynamic>> getClasses() async {
    final res = await _post('get_classes');
    return res['data'] as List<dynamic>;
  }

  Future<Map<String, dynamic>> getMyClasses() {
    return _post('get_my_classes');
  }

  Future<Map<String, dynamic>> checkClass(String classId) {
    return _post('check_class', fields: {'class_id': classId});
  }

  Future<Map<String, dynamic>> bindClass(String classId, String password) {
    return _post('bind_class', fields: {
      'class_id': classId,
      'password': password,
    });
  }

  Future<void> unbindClass(String classId) {
    return _post('unbind_class', fields: {'class_id': classId});
  }

  // ── Profile ──

  Future<Map<String, dynamic>> getProfile() {
    return _post('get_profile');
  }

  Future<Map<String, dynamic>> setGlobalConsent(bool allow) {
    return _post('set_global_consent', fields: {
      'consent': allow ? '1' : '0',
    });
  }

  Future<Map<String, dynamic>> setConsent(String classId, bool allow) {
    return _post('set_consent', fields: {
      'class_id': classId,
      'consent': allow ? '1' : '0',
    });
  }

  Future<Map<String, dynamic>> getConsent(String classId) {
    return _post('get_consent', fields: {'class_id': classId});
  }

  // ── Version ──

  Future<Map<String, dynamic>> checkVersion() {
    return _post('check_version', fields: {
      'current_version': ApiConfig.appVersion,
    });
  }

  Future<Map<String, dynamic>> getAnnouncements(String classId,
      {String platform = 'app'}) {
    return _post('get_announcements', fields: {
      'class_id': classId,
      'platform': platform,
    });
  }

  // ── Words ──

  Future<Map<String, dynamic>> getWords(String classId,
      {int page = 1, int perPage = 20, String? type}) {
    return _post('get_words', fields: {
      'class_id': classId,
      'page': page.toString(),
      'per_page': perPage.toString(),
      if (type != null && type.isNotEmpty) 'type': type,
    });
  }

  /// 知识库元信息：各类型数量 + 各类型定位 id + 内容指纹（用于后台刷新判断）
  Future<Map<String, dynamic>> getLibraryMeta(String classId) {
    return _post('get_library_meta', fields: {'class_id': classId});
  }

  /// 区块指纹（S3）：10 秒轮询用，只返回 words/tasks/wrong/gallery 四个摘要，
  /// 不拉业务数据。客户端比对后才刷新变化的那一块。
  Future<Map<String, dynamic>> getRev(String classId) {
    return _post('get_rev', fields: {'class_id': classId});
  }

  Future<Map<String, dynamic>> searchWord(String classId, String query) {
    return _post('search_word', fields: {
      'class_id': classId,
      'query': query,
    });
  }

  Future<Map<String, dynamic>> addWord(
    String classId,
    String word,
    String meaning, {
    String pos = '',
    String type = 'word',
    String title = '',
  }) {
    return _post('add_word', fields: {
      'class_id': classId,
      'word': word,
      'meaning': meaning,
      'pos': pos,
      'type': type,
      if (title.isNotEmpty) 'title': title,
    });
  }

  /// AI 生成释义（word）或直译（sentence/essay）
  Future<Map<String, dynamic>> aiWord(
    String classId,
    String word, {
    String type = 'word',
  }) {
    return _post('ai_word', fields: {
      'class_id': classId,
      'word': word,
      'type': type,
    });
  }

  Future<Map<String, dynamic>> markWrong(
      String classId, String wordId, bool wrong) {
    return _post('mark_wrong', fields: {
      'class_id': classId,
      'word_id': wordId,
      'wrong': wrong ? '1' : '0',
    });
  }

  Future<Map<String, dynamic>> unmarkWrong(String classId, String wordId) {
    return _post('unmark_wrong', fields: {
      'class_id': classId,
      'word_id': wordId,
    });
  }

  Future<Map<String, dynamic>> toggleFavorite(String classId, String wordId) {
    return _post('toggle_favorite', fields: {
      'class_id': classId,
      'word_id': wordId,
    });
  }

  Future<Map<String, dynamic>> getFavorites(String classId,
      {int page = 1, int perPage = 100}) {
    return _post('get_favorites', fields: {
      'class_id': classId,
      'page': page.toString(),
      'per_page': perPage.toString(),
    });
  }

  // ── Wrong Words ──

  Future<Map<String, dynamic>> getWrongWords(String classId,
      {int page = 1, int perPage = 100}) {
    return _post('get_wrong_words', fields: {
      'class_id': classId,
      'page': page.toString(),
      'per_page': perPage.toString(),
    });
  }

  Future<Map<String, dynamic>> exportWrongText(String classId) {
    return _post('export_wrong_text', fields: {'class_id': classId});
  }

  // ── Tasks ──

  Future<Map<String, dynamic>> getTasks(String classId, String type,
      {int page = 1, int perPage = 50}) {
    return _post('get_tasks', fields: {
      'class_id': classId,
      'type': type,
      'page': page.toString(),
      'per_page': perPage.toString(),
    });
  }

  Future<Map<String, dynamic>> getTaskDetail(String classId, String taskId) {
    return _post('get_task_detail', fields: {
      'class_id': classId,
      'task_id': taskId,
    });
  }

  Future<Map<String, dynamic>> completeTask(String classId, String taskId) {
    return _post('complete_task', fields: {
      'class_id': classId,
      'task_id': taskId,
    });
  }

  Future<Map<String, dynamic>> cancelTask(String classId, String taskId) {
    return _post('cancel_task', fields: {
      'class_id': classId,
      'task_id': taskId,
    });
  }

  Future<Map<String, dynamic>> exportTaskText(String classId, String taskId) {
    return _post('export_task_text', fields: {
      'class_id': classId,
      'task_id': taskId,
    });
  }

  // ── Search ──

  Future<Map<String, dynamic>> searchAll(String classId, String query) {
    return _post('search_all', fields: {
      'class_id': classId,
      'query': query,
    });
  }

  // ── Vlog / History ──

  Future<Map<String, dynamic>> getPersonalHistory(String classId,
      {String? month}) {
    return _post('get_personal_history', fields: {
      'class_id': classId,
      if (month != null) 'month': month,
    });
  }

  Future<Map<String, dynamic>> savePersonalHistory(
      String classId, Map<String, dynamic> entry) {
    final fields = <String, String>{
      'class_id': classId,
      'date': entry['date'] as String,
      'content': entry['content'] as String,
      'delta': entry['delta'] as String? ?? '',
      'title': entry['title'] as String? ?? '',
      'mood': entry['mood'] as String? ?? '😊',
      'weather': entry['weather'] as String? ?? '☀️',
      'location': entry['location'] as String? ?? '',
      'tags': jsonEncode(entry['tags'] ?? []),
    };
    return _post('save_personal_history', fields: fields);
  }

  Future<Map<String, dynamic>> getClassHistory(String classId,
      {String? month}) {
    return _post('get_class_history', fields: {
      'class_id': classId,
      if (month != null) 'month': month,
    });
  }

  Future<Map<String, dynamic>> getHistorianClasses() {
    return _post('get_historian_classes');
  }

  Future<Map<String, dynamic>> saveClassHistory(
      String classId, Map<String, dynamic> entry) {
    final fields = <String, String>{
      'class_id': classId,
      'date': entry['date'] as String,
      'content': entry['content'] as String,
      'delta': entry['delta'] as String? ?? '',
      'title': entry['title'] as String? ?? '',
      'mood': entry['mood'] as String? ?? '😊',
      'weather': entry['weather'] as String? ?? '☀️',
      'location': entry['location'] as String? ?? '',
      'tags': jsonEncode(entry['tags'] ?? []),
    };
    return _post('save_class_history', fields: fields);
  }

  Future<Map<String, dynamic>> getAuthorizedVlogs(String classId,
      {String? month}) {
    return _post('get_authorized_vlogs', fields: {
      'class_id': classId,
      if (month != null) 'month': month,
    });
  }

  Future<Map<String, dynamic>> uploadImage(
      String classId, File file, String filename) {
    return _postWithFile(
      'upload_image',
      {'class_id': classId},
      'file',
      file,
      filename,
    );
  }

  // ── Gallery ──

  Future<Map<String, dynamic>> getGallery(String classId,
      {int page = 1, int perPage = 50}) {
    return _post('get_gallery', fields: {
      'class_id': classId,
      'page': page.toString(),
      'per_page': perPage.toString(),
    });
  }

  Future<Map<String, dynamic>> saveGallery(
    String classId,
    File image,
    String description, {
    File? liveVideo,
    bool multi = false,
    bool compress = false,
    bool localProcessed = false,
    int compressQuality = 80,
    LwCancelToken? cancelToken,
    void Function(double fraction)? onProgress,
  }) {
    final fields = <String, String>{
      'class_id': classId,
      'description': description,
      if (multi) 'multi': '1',
      // APP 端视频/图片默认在手机本地压缩后再上传；只有显式要求服务端处理时才传 compress=1
      if (compress) 'compress': '1',
      if (compress) 'compress_quality': compressQuality.toString(),
      // 已在本地压缩完成：通知服务端跳过重复转码/压缩
      if (localProcessed) 'local_processed': '1',
    };
    final files = <String, File>{'image': image};
    if (liveVideo != null) {
      fields['is_live'] = '1';
      files['live_video'] = liveVideo;
    }
    return _postWithFiles(
      'save_gallery',
      fields,
      files,
      cancelToken: cancelToken,
      onProgress: onProgress == null
          ? null
          : (sent, total) {
              if (total > 0 && sent > 0) {
                onProgress((sent / total).clamp(0.0, 1.0).toDouble());
              }
            },
    );
  }

  /// 分片上传图集文件（分片大小由服务端按 php.ini 自适应，正式部署 8MB；默认 PHP 约 1.9MB；3 路并发，支持到 1GB）。
  /// 2.6.0：串行分片在弱网/内网穿透下跑不满带宽；改为 3 路并发 + 单片失败重试。
  Future<Map<String, dynamic>> saveGalleryChunked(
    String classId,
    File file,
    String description, {
    bool multi = false,
    bool compress = false,
    bool localProcessed = false,
    int compressQuality = 80,
    void Function(double progress)? onProgress,
    VoidCallback? onFinishing,
    LwCancelToken? cancelToken,
  }) async {
    final chunkSize = _uploadChunkBytes;
    const maxWorkers = 3;
    final length = await file.length();
    if (length <= 0) throw ApiException('文件为空');
    final total = (length + chunkSize - 1) ~/ chunkSize;
    final rnd = Random.secure();
    final uid =
        List.generate(32, (_) => rnd.nextInt(16).toRadixString(16)).join();
    final done = List<double>.filled(total, 0);
    var nextIndex = 0;
    var failed = false;
    void report() {
      if (onProgress == null) return;
      var sum = 0.0;
      for (final v in done) sum += v;
      onProgress((sum / total).clamp(0.0, 1.0));
    }

    Future<void> worker() async {
      RandomAccessFile? raf;
      try {
        while (true) {
          cancelToken?.throwIfCancelled();
          if (failed) break;
          final i = nextIndex++;
          if (i >= total) break;
          final offset = i * chunkSize;
          final len = min(chunkSize, length - offset);
          List<int>? bytes;
          Object? lastError;
          for (var attempt = 0; attempt < 3; attempt++) {
            cancelToken?.throwIfCancelled();
            try {
              raf ??= await file.open();
              if (bytes == null) {
                await raf.setPosition(offset);
                bytes = await raf.read(len);
              }
              if (bytes.isEmpty) throw ApiException('读取文件失败');
              await _postMultipartBytes(
                'upload_gallery_chunk',
                {
                  'class_id': classId,
                  'upload_id': uid,
                  'index': i.toString(),
                  'total': total.toString(),
                },
                'chunk',
                bytes,
                'part',
                cancelToken: cancelToken,
              );
              done[i] = 1;
              report();
              lastError = null;
              break;
            } catch (e) {
              lastError = e;
              if (cancelToken?.cancelled == true) rethrow;
              try {
                await raf?.close();
              } catch (_) {}
              raf = null;
              if (attempt >= 2) rethrow;
              await Future.delayed(Duration(milliseconds: 400 * (attempt + 1)));
            }
          }
          if (lastError != null) throw lastError;
        }
      } catch (e) {
        failed = true;
        rethrow;
      } finally {
        try {
          await raf?.close();
        } catch (_) {}
      }
    }

    try {
      final workerCount = min(maxWorkers, total);
      final futures = List.generate(workerCount, (_) => worker());
      await Future.wait(futures);
      cancelToken?.throwIfCancelled();
      onFinishing?.call();
      return await _post(
        'upload_gallery_finish',
        fields: {
          'class_id': classId,
          'upload_id': uid,
          'total': total.toString(),
          'description': description,
          if (multi) 'multi': '1',
          if (compress) 'compress': '1',
          if (compress) 'compress_quality': compressQuality.toString(),
          if (localProcessed) 'local_processed': '1',
        },
        cancelToken: cancelToken,
        timeout: const Duration(seconds: 180),
      );
    } catch (e) {
      // 取消或失败都撤回服务端已上传的分片（大视频取消时要求撤回已上传部分）
      try {
        await _post('upload_gallery_cancel', fields: {
          'class_id': classId,
          'upload_id': uid,
        });
      } catch (_) {}
      rethrow;
    }
  }

  Future<void> deleteGallery(String classId, String id) {
    return _post('delete_gallery', fields: {
      'class_id': classId,
      'id': id,
    });
  }

  Future<void> updateGalleryDescription(
      String classId, String id, String description) {
    return _post('update_gallery', fields: {
      'class_id': classId,
      'id': id,
      'description': description,
    });
  }

  // ── 全球发音 ──

  /// 拉取某单词的全球发音列表
  Future<List<dynamic>> getPronunciations(String classId, String wordId) async {
    final res = await _post('get_pronunciations',
        fields: {'class_id': classId, 'word_id': wordId});
    return (res['data']?['items'] as List<dynamic>?) ?? [];
  }

  /// 上传自己的发音录音（M4A），同一单词重复上传自动覆盖
  Future<Map<String, dynamic>> uploadPronunciation(
      String classId, String wordId, File file, String filename) {
    return _postWithFile(
      'upload_pronunciation',
      {'class_id': classId, 'word_id': wordId},
      'audio',
      file,
      filename,
    );
  }

  /// 删除自己的发音
  Future<void> deletePronunciation(String classId, String wordId) {
    return _post('delete_pronunciation',
        fields: {'class_id': classId, 'word_id': wordId});
  }
}
