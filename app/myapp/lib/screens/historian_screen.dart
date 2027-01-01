import 'dart:io';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import '../services/api_service.dart';
import '../theme/app_theme.dart';
import '../widgets/hand_drawn.dart';
import '../widgets/rich_text_editor.dart';

/// 2.5.0 史官入口：列出被管理员指定为史官的班级，可编辑各班级「今天」的班级史记。
class HistorianScreen extends StatefulWidget {
  const HistorianScreen({super.key});

  @override
  State<HistorianScreen> createState() => _HistorianScreenState();
}

class _HistorianScreenState extends State<HistorianScreen> {
  final _api = ApiService();
  bool _loading = true;
  String? _error;
  List<Map<String, String>> _classes = [];

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final res = await _api.getHistorianClasses();
      final list = ((res['data']?['classes'] ?? []) as List<dynamic>)
          .map((e) => Map<String, String>.from(e as Map))
          .toList();
      if (!mounted) return;
      setState(() => _classes = list);
    } catch (e) {
      if (!mounted) return;
      setState(() => _error = e.toString());
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.background,
      appBar: AppBar(
        backgroundColor: AppColors.background,
        foregroundColor: AppColors.pencil,
        elevation: 0,
        title: Text('职务 · 史官',
            style: TextStyle(fontFamily: AppTheme.fontHeading, fontSize: 22)),
      ),
      body: PaperTexture(
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : _error != null
                ? Center(
                    child: Padding(
                      padding: const EdgeInsets.all(24),
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text('加载失败：$_error',
                              style: AppTheme.bodyStyle,
                              textAlign: TextAlign.center),
                          const SizedBox(height: 12),
                          HandDrawnButton(label: '重试', onPressed: _load),
                        ],
                      ),
                    ),
                  )
                : ListView(
                    padding: const EdgeInsets.all(16),
                    children: [
                      Text(
                        '你是以下班级的史官，可编辑对应班级今天的班级史记：',
                        style: AppTheme.bodyStyle.copyWith(fontSize: 15),
                      ),
                      const SizedBox(height: 12),
                      if (_classes.isEmpty)
                        const EmptyState(
                          icon: Icons.menu_book_outlined,
                          message: '暂无可编辑的班级\n请联系管理员在后台为你指定史官职务',
                        )
                      else
                        ..._classes.map((c) => Padding(
                              padding: const EdgeInsets.only(bottom: 12),
                              child: HandDrawnCard(
                                onTap: () {
                                  Navigator.push(
                                    context,
                                    MaterialPageRoute(
                                      builder: (_) => _HistorianEditor(
                                        classId: c['class_id']!,
                                        className: c['class_name'] ?? c['class_id']!,
                                      ),
                                    ),
                                  );
                                },
                                child: Row(
                                  children: [
                                    const Icon(Icons.history_edu,
                                        size: 30, color: AppColors.secondaryAccent),
                                    const SizedBox(width: 12),
                                    Expanded(
                                      child: Column(
                                        crossAxisAlignment: CrossAxisAlignment.start,
                                        children: [
                                          Text(c['class_name'] ?? c['class_id']!,
                                              style: AppTheme.headingStyle
                                                  .copyWith(fontSize: 20)),
                                          const SizedBox(height: 2),
                                          Text('编辑今天的班级史记',
                                              style: AppTheme.bodyStyle.copyWith(
                                                  fontSize: 14,
                                                  color: AppColors.pencil
                                                      .withValues(alpha: 0.6))),
                                        ],
                                      ),
                                    ),
                                    const Icon(Icons.edit_outlined,
                                        color: AppColors.pencil),
                                  ],
                                ),
                              ),
                            )),
                    ],
                  ),
      ),
    );
  }
}

class _HistorianEditor extends StatefulWidget {
  final String classId;
  final String className;
  const _HistorianEditor({required this.classId, required this.className});

  @override
  State<_HistorianEditor> createState() => _HistorianEditorState();
}

class _HistorianEditorState extends State<_HistorianEditor> {
  final _api = ApiService();
  final _richKey = GlobalKey<RichTextEditorState>();
  final _titleCtrl = TextEditingController();
  final _locationCtrl = TextEditingController();
  final _tagsCtrl = TextEditingController();
  bool _loading = true;
  bool _saving = false;
  String? _error;
  String _initialHtml = '';
  String _mood = '😊';
  String _weather = '☀️';
  late String _today;

  static const _moods = ['😊', '🥰', '😌', '😢', '😤', '🤩', '😴'];
  static const _weathers = ['☀️', '⛅', '☁️', '🌧️', '⛈️', '🌨️', '🌬️'];

  @override
  void initState() {
    super.initState();
    final now = DateTime.now();
    _today =
        '${now.year}-${now.month.toString().padLeft(2, '0')}-${now.day.toString().padLeft(2, '0')}';
    _load();
  }

  @override
  void dispose() {
    _titleCtrl.dispose();
    _locationCtrl.dispose();
    _tagsCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final month = _today.substring(0, 7);
      final res =
          await _api.getClassHistory(widget.classId, month: month);
      final rawData = res['data'];
      final data = rawData is Map
          ? rawData.map((k, v) => MapEntry(k.toString(), v))
          : <String, dynamic>{};
      final rawEntry = data[_today];
      final entry = rawEntry is Map
          ? rawEntry.map((k, v) => MapEntry(k.toString(), v))
          : null;
      if (entry != null) {
        _initialHtml =
            _api.resolveHtmlImageUrls((entry['content'] ?? '').toString());
        _titleCtrl.text = (entry['title'] ?? '').toString();
        _locationCtrl.text = (entry['location'] ?? '').toString();
        final tags = entry['tags'];
        _tagsCtrl.text = tags is List ? tags.join('，') : '';
        _mood = (entry['mood'] ?? '😊').toString();
        _weather = (entry['weather'] ?? '☀️').toString();
        if (!_moods.contains(_mood)) _mood = '😊';
        if (!_weathers.contains(_weather)) _weather = '☀️';
      }
    } catch (e) {
      _error = e.toString();
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<String?> _pickAndUploadImage() async {
    final picker = ImagePicker();
    final image = await picker.pickImage(
      source: ImageSource.gallery,
      maxWidth: 1920,
      maxHeight: 1920,
    );
    if (image == null) return null;
    try {
      final res =
          await _api.uploadImage(widget.classId, File(image.path), image.name);
      final url = res['data']['url'] as String;
      return _api.resolveImageUrl(url);
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('图片上传失败: $e')),
        );
      }
      return null;
    }
  }

  Future<void> _save() async {
    if (_saving) return;
    setState(() => _saving = true);
    try {
      final content = _richKey.currentState?.getHtml() ?? '';
      final delta = _richKey.currentState?.getDelta() ?? '';
      final tags = _tagsCtrl.text
          .split(RegExp(r'[,，]'))
          .map((e) => e.trim())
          .where((e) => e.isNotEmpty)
          .toList();
      await _api.saveClassHistory(widget.classId, {
        'date': _today,
        'content': content,
        'delta': delta,
        'title': _titleCtrl.text.trim(),
        'mood': _mood,
        'weather': _weather,
        'location': _locationCtrl.text.trim(),
        'tags': tags,
      });
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('保存成功')),
      );
      Navigator.pop(context, true);
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('保存失败：$e')),
      );
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.background,
      appBar: AppBar(
        backgroundColor: AppColors.background,
        foregroundColor: AppColors.pencil,
        elevation: 0,
        title: Text('${widget.className} · 今日史记',
            style: TextStyle(fontFamily: AppTheme.fontHeading, fontSize: 20)),
      ),
      body: PaperTexture(
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : _error != null
                ? Center(
                    child: Padding(
                      padding: const EdgeInsets.all(24),
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text('加载失败：$_error',
                              style: AppTheme.bodyStyle,
                              textAlign: TextAlign.center),
                          const SizedBox(height: 12),
                          HandDrawnButton(label: '重试', onPressed: _load),
                        ],
                      ),
                    ),
                  )
                : ListView(
                    padding: const EdgeInsets.fromLTRB(16, 8, 16, 32),
                    children: [
                      StickyNote(text: '$_today · ${widget.className}'),
                      const SizedBox(height: 12),
                      HandDrawnInput(
                          label: '标题', hint: '给今天起个标题', controller: _titleCtrl),
                      const SizedBox(height: 12),
                      Container(
                        padding: const EdgeInsets.symmetric(
                            horizontal: 12, vertical: 8),
                        decoration: BoxDecoration(
                          color: AppColors.paper,
                          borderRadius: AppTheme.wobblyRadius,
                          border: Border.all(
                              color: AppColors.pencil.withValues(alpha: 0.3),
                              width: 1.5),
                        ),
                        child: Wrap(
                          spacing: 16,
                          runSpacing: 8,
                          crossAxisAlignment: WrapCrossAlignment.center,
                          children: [
                            DropdownButton<String>(
                              value: _mood,
                              underline: const SizedBox.shrink(),
                              items: _moods
                                  .map((m) => DropdownMenuItem(
                                      value: m, child: Text('心情 $m')))
                                  .toList(),
                              onChanged: (v) =>
                                  setState(() => _mood = v ?? '😊'),
                            ),
                            DropdownButton<String>(
                              value: _weather,
                              underline: const SizedBox.shrink(),
                              items: _weathers
                                  .map((m) => DropdownMenuItem(
                                      value: m, child: Text('天气 $m')))
                                  .toList(),
                              onChanged: (v) =>
                                  setState(() => _weather = v ?? '☀️'),
                            ),
                            SizedBox(
                              width: 130,
                              child: TextField(
                                controller: _locationCtrl,
                                decoration: const InputDecoration(
                                  isDense: true,
                                  hintText: '📍 地点',
                                  contentPadding: EdgeInsets.symmetric(
                                      horizontal: 8, vertical: 8),
                                  border: OutlineInputBorder(),
                                ),
                                style: TextStyle(
                                    fontFamily: AppTheme.fontBody, fontSize: 14),
                              ),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 12),
                      HandDrawnInput(
                          label: '标签', hint: '用逗号分隔', controller: _tagsCtrl),
                      const SizedBox(height: 14),
                      RichTextEditor(
                        key: _richKey,
                        initialHtml: _initialHtml,
                        minHeight: 380,
                        onImageInsert: _pickAndUploadImage,
                      ),
                      const SizedBox(height: 16),
                      HandDrawnButton(
                        label: _saving ? '保存中...' : '保存今日班级史记',
                        fullWidth: true,
                        fontSize: 20,
                        onPressed: _saving ? null : _save,
                      ),
                    ],
                  ),
      ),
    );
  }
}
