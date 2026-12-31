import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import '../../providers/auth_provider.dart';
import '../../config/api_config.dart';
import '../../theme/app_theme.dart';
import '../../widgets/hand_drawn.dart';
import '../class_selection_screen.dart';
import '../endpoint_setup_screen.dart';
import '../historian_screen.dart';
import '../../services/media_cache.dart';
import '../../services/storage_service.dart';

class ProfileScreen extends StatefulWidget {
  const ProfileScreen({super.key});

  @override
  State<ProfileScreen> createState() => _ProfileScreenState();
}

class _ProfileScreenState extends State<ProfileScreen> {
  bool _checkingUpdate = false;
  Map<String, dynamic>? _versionInfo;

  @override
  void initState() {
    super.initState();
    _checkVersion();
    _refreshCacheStats();
    // 2.5.0：进入「我的」时刷新一次职务（管理员可能刚指定史官）
    Future.microtask(() {
      if (mounted) context.read<AuthProvider>().refreshProfile();
    });
  }

  String _cacheText = '点击查看占用';

  Future<void> _refreshCacheStats() async {
    final st = await MediaCache.stats();
    if (!mounted) return;
    setState(() {
      _cacheText = '${MediaCache.fmtBytes(st.bytes)} · ${st.count} 个文件'
          '（上限 ${MediaCache.fmtBytes(MediaCache.maxBytes)}）';
    });
  }

  /// 缓存管理：显示占用，提供「清理到上限内」与「全部清空」
  Future<void> _showCacheDialog() async {
    await _refreshCacheStats();
    if (!mounted) return;
    showDialog<void>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('缓存管理'),
        content: Text(
          '图片与视频缓存会自动清理到上限内；视频默认不整份缓存，'
          '只有点「离线保存」才会占用空间。\n\n当前：$_cacheText',
        ),
        actions: [
          TextButton(
            onPressed: () async {
              Navigator.of(ctx).pop();
              final removed = await MediaCache.enforceLimit();
              await _refreshCacheStats();
              if (!mounted) return;
              ScaffoldMessenger.of(context).showSnackBar(
                SnackBar(content: Text(removed > 0 ? '已清理 $removed 个旧文件' : '无需清理')),
              );
            },
            child: const Text('清理到上限内'),
          ),
          TextButton(
            onPressed: () async {
              Navigator.of(ctx).pop();
              await MediaCache.clear();
              await _refreshCacheStats();
              if (!mounted) return;
              ScaffoldMessenger.of(context).showSnackBar(
                const SnackBar(content: Text('缓存已清空')),
              );
            },
            child: const Text('全部清空'),
          ),
          TextButton(
            onPressed: () => Navigator.of(ctx).pop(),
            child: const Text('关闭'),
          ),
        ],
      ),
    );
  }

  /// 2.4.4：在设置里直接修改请求网址（不用再清数据重来）
  Future<void> _editServerUrl() async {
    final before = ApiConfig.baseUrl;
    final auth = context.read<AuthProvider>();
    final classId = auth.currentClassId;
    await Navigator.push(
      context,
      MaterialPageRoute(
        builder: (_) => EndpointSetupScreen(
          editing: true,
          onConfigured: () {
            if (mounted) Navigator.of(context).pop();
          },
        ),
      ),
    );
    if (!mounted) return;
    setState(() {});
    if (ApiConfig.baseUrl != before) {
      // 换了服务器：清掉旧班级缓存并退出登录，回到登录页重新登录新服务器
      if (classId != null && classId.isNotEmpty) {
        await StorageService().clearClassCaches(classId);
      }
      if (!mounted) return;
      await auth.logout();
      return;
    }
  }

  Future<void> _checkVersion() async {
    setState(() => _checkingUpdate = true);
    final auth = context.read<AuthProvider>();
    final info = await auth.checkVersion();
    setState(() {
      _versionInfo = info;
      _checkingUpdate = false;
    });
    if (info != null && info['force_update'] == true && mounted) {
      final url = '${ApiConfig.baseUrl}/download_app.php';
      showDialog(
        context: context,
        barrierDismissible: false,
        builder: (ctx) => PopScope(
          canPop: false,
          child: AlertDialog(
            backgroundColor: AppColors.background,
            shape: RoundedRectangleBorder(
              borderRadius: AppTheme.wobblyRadius,
              side: const BorderSide(color: AppColors.border, width: 2),
            ),
            title: Text('需要更新 APP', style: AppTheme.headingStyle),
            content: Text(
              '当前版本 ${ApiConfig.appVersion} 低于最低支持版本，请更新到 ${info['latest']} 后继续使用。',
              style: AppTheme.bodyStyle,
            ),
            actions: [
              TextButton(
                onPressed: () {
                  Clipboard.setData(ClipboardData(text: url));
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    const SnackBar(content: Text('下载地址已复制，请在浏览器打开')),
                  );
                },
                child: Text('复制下载地址', style: AppTheme.bodyStyle),
              ),
            ],
          ),
        ),
      );
      return;
    }
    if (info != null && info['has_update'] == true && mounted) {
      showDialog(
        context: context,
        builder: (ctx) => AlertDialog(
          scrollable: true,
          backgroundColor: AppColors.background,
          shape: RoundedRectangleBorder(
            borderRadius: AppTheme.wobblyRadius,
            side: const BorderSide(color: AppColors.border, width: 2),
          ),
          title: Text('发现新版本', style: AppTheme.headingStyle),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                '新版本 ${info['latest']} 可用',
                style: AppTheme.bodyStyle.copyWith(fontSize: 16, fontWeight: FontWeight.bold),
              ),
              if ((info['notes'] ?? '') is String && (info['notes'] as String).isNotEmpty) ...[
                const SizedBox(height: 10),
                Container(
                  padding: const EdgeInsets.all(10),
                  decoration: BoxDecoration(
                    color: AppColors.postItYellow,
                    borderRadius: AppTheme.wobblyRadius,
                    border: Border.all(color: AppColors.border, width: 1.5),
                  ),
                  child: Text(
                    '更新内容：\n${info['notes']}',
                    style: AppTheme.bodyStyle.copyWith(fontSize: 14),
                  ),
                ),
              ],
              const SizedBox(height: 12),
              Text('请前往 GitHub 下载更新。', style: AppTheme.bodyStyle.copyWith(fontSize: 14)),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx),
              child: Text('知道了', style: AppTheme.bodyStyle),
            ),
          ],
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final user = auth.user;
    return Scaffold(
      body: PaperTexture(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            HandDrawnCard(
              backgroundColor: AppColors.postItYellow,
              child: Row(
                children: [
                  Container(
                    width: 56,
                    height: 56,
                    decoration: BoxDecoration(
                      color: AppColors.cardWhite,
                      borderRadius: AppTheme.wobblyRadius,
                      border: Border.all(color: AppColors.border, width: 2),
                    ),
                    child: const Icon(Icons.person, size: 36),
                  ),
                  const SizedBox(width: 16),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          user?.name ?? '未知用户',
                          style: AppTheme.headingStyle.copyWith(fontSize: 24),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                        const SizedBox(height: 4),
                        Text(
                          '当前班级：${auth.currentClassName ?? '未选择'}',
                          style: AppTheme.bodyStyle.copyWith(fontSize: 15),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 24),
            _buildSection('班级管理', [
              _buildItem(
                icon: Icons.swap_horiz,
                title: '切换班级',
                subtitle: auth.currentClassName ?? '未选择',
                onTap: () {
                  Navigator.push(
                    context,
                    MaterialPageRoute(
                      builder: (_) =>
                          const ClassSelectionScreen(fromHome: true),
                    ),
                  );
                },
              ),
              ...auth.myClasses.map((c) {
                    final isCurrent = c['class_id'] == auth.currentClassId;
                    return _buildItem(
                      icon: Icons.class_,
                      title: c['class_name']!,
                      subtitle: isCurrent ? '当前班级' : '点击切换',
                      onTap: isCurrent
                          ? null
                          : () => auth.setCurrentClass(
                              c['class_id']!, c['class_name']!),
                    );
                  }),
            ]),
            const SizedBox(height: 16),
            _buildSection('职务', [
              _buildItem(
                icon: Icons.badge_outlined,
                title: '职务',
                subtitle: auth.isHistorian
                    ? '史官 · 可编辑 ${auth.historianClasses.length} 个班级今日史记'
                    : '尚未被指定为史官',
                titleColor: auth.isHistorian
                    ? AppColors.pencil
                    : AppColors.pencil.withValues(alpha: 0.35),
                onTap: auth.isHistorian
                    ? () {
                        Navigator.push(
                          context,
                          MaterialPageRoute(
                              builder: (_) => const HistorianScreen()),
                        ).then((_) {
                          if (mounted) {
                            context.read<AuthProvider>().refreshProfile();
                          }
                        });
                      }
                    : null,
              ),
            ]),
            const SizedBox(height: 16),
            _buildSection('Vlog 授权', [
              _buildToggleItem(
                icon: Icons.visibility,
                title: '公开我的 Vlog',
                subtitle: '授权后其他用户和班级成员可以查看你的个人史记',
                value: user?.consent ?? false,
                onChanged: (val) => auth.setGlobalConsent(val),
              ),
            ]),
            const SizedBox(height: 16),
            _buildSection('连接', [
              _buildItem(
                icon: Icons.link,
                title: '请求网址',
                subtitle:
                    ApiConfig.baseUrl.isEmpty ? '未设置' : ApiConfig.baseUrl,
                onTap: _editServerUrl,
              ),
            ]),
            const SizedBox(height: 16),
            _buildSection('关于', [
              _buildItem(
                icon: Icons.system_update,
                title: '检查更新',
                subtitle: _checkingUpdate
                    ? '检查中...'
                    : _versionInfo != null
                        ? (_versionInfo!['has_update'] == true
                            ? '发现新版本 ${_versionInfo!['latest']}'
                            : '已是最新版本')
                        : '点击检查',
                onTap: _checkVersion,
              ),
              _buildItem(
                icon: Icons.storage_outlined,
                title: '缓存管理',
                subtitle: _cacheText,
                onTap: _showCacheDialog,
              ),
              _buildItem(
                icon: Icons.info_outline,
                title: '版本',
                subtitle: ApiConfig.appVersion,
              ),
            ]),
            const SizedBox(height: 16),
            _buildSection('账号', [
              _buildItem(
                icon: Icons.logout,
                title: '退出登录',
                titleColor: AppColors.accent,
                onTap: () => _confirmLogout(),
              ),
              _buildItem(
                icon: Icons.delete_forever,
                title: '注销账号',
                titleColor: AppColors.accent,
                onTap: () => _confirmDelete(),
              ),
            ]),
            const SizedBox(height: 32),
            Center(
              child: Text(
                'ListenWrite · 默写史记',
                style: AppTheme.bodyStyle.copyWith(
                  fontSize: 14,
                  color: AppColors.foreground.withValues(alpha: 0.3),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildSection(String title, List<Widget> children) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        StickyNote(text: title),
        const SizedBox(height: 8),
        HandDrawnCard(
          padding: const EdgeInsets.symmetric(vertical: 4),
          child: Column(children: children),
        ),
      ],
    );
  }

  Widget _buildItem({
    required IconData icon,
    required String title,
    String? subtitle,
    Color? titleColor,
    VoidCallback? onTap,
  }) {
    return InkWell(
      onTap: onTap,
      borderRadius: AppTheme.wobblyRadius,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 14),
        child: Row(
          children: [
            Icon(icon, size: 24, color: titleColor ?? AppColors.foreground),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    title,
                    style: AppTheme.bodyStyle.copyWith(
                      fontSize: 17,
                      fontWeight: FontWeight.bold,
                      color: titleColor ?? AppColors.foreground,
                    ),
                  ),
                  if (subtitle != null)
                    Text(
                      subtitle,
                      style: AppTheme.bodyStyle.copyWith(
                        fontSize: 14,
                        color: AppColors.foreground.withValues(alpha: 0.5),
                      ),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                ],
              ),
            ),
            if (onTap != null)
              const Icon(Icons.chevron_right,
                  color: AppColors.foreground, size: 20),
          ],
        ),
      ),
    );
  }

  Widget _buildToggleItem({
    required IconData icon,
    required String title,
    required String subtitle,
    required bool value,
    required ValueChanged<bool> onChanged,
  }) {
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 14),
      child: Row(
        children: [
          Icon(icon, size: 24),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title,
                    style: AppTheme.bodyStyle.copyWith(
                        fontSize: 17, fontWeight: FontWeight.bold)),
                Text(subtitle,
                    style: AppTheme.bodyStyle.copyWith(
                        fontSize: 14,
                        color: AppColors.foreground.withValues(alpha: 0.5))),
              ],
            ),
          ),
          Switch(
            value: value,
            onChanged: onChanged,
            activeColor: AppColors.accent,
          ),
        ],
      ),
    );
  }

  void _confirmLogout() {
    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        scrollable: true,
        backgroundColor: AppColors.background,
        shape: RoundedRectangleBorder(
          borderRadius: AppTheme.wobblyRadius,
          side: const BorderSide(color: AppColors.border, width: 2),
        ),
        title: Text('退出登录', style: AppTheme.headingStyle),
        content: Text('确定要退出登录吗？',
            style: AppTheme.bodyStyle.copyWith(fontSize: 16)),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: Text('取消', style: AppTheme.bodyStyle),
          ),
          TextButton(
            onPressed: () {
              Navigator.pop(ctx);
              context.read<AuthProvider>().logout();
            },
            child: Text('退出', style: AppTheme.bodyStyle),
          ),
        ],
      ),
    );
  }

  void _confirmDelete() {
    showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        scrollable: true,
        backgroundColor: AppColors.background,
        shape: RoundedRectangleBorder(
          borderRadius: AppTheme.wobblyRadius,
          side: const BorderSide(color: AppColors.border, width: 2),
        ),
        title: Text('注销账号',
            style: AppTheme.headingStyle.copyWith(color: AppColors.accent)),
        content: Text(
          '注销后账号数据将永久删除，无法恢复。确定要注销吗？',
          style: AppTheme.bodyStyle.copyWith(fontSize: 16),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: Text('取消', style: AppTheme.bodyStyle),
          ),
          TextButton(
            onPressed: () {
              Navigator.pop(ctx);
              context.read<AuthProvider>().deleteAccount();
            },
            child: Text('确定注销',
                style: AppTheme.bodyStyle.copyWith(color: AppColors.accent)),
          ),
        ],
      ),
    );
  }
}
