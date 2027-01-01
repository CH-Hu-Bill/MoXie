import 'dart:convert';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:myapp/screens/gallery/gallery_screen.dart';
import 'package:myapp/theme/app_theme.dart';

const _png1x1 =
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

Future<void> _pumpReview(
  WidgetTester tester,
  List<GalleryPendingFile> files, {
  Size size = const Size(1080, 2280),
}) async {
  tester.view.physicalSize = size;
  tester.view.devicePixelRatio = 3.0;
  addTearDown(tester.view.reset);
  final base = AppTheme.theme;
  final deco = base.inputDecorationTheme;
  // 测试环境里 OutlineInputBorder 不支持椭圆圆角（真机 release 不受影响），换成圆角避免断言
  final theme = base.copyWith(
    inputDecorationTheme: deco.copyWith(
      border: const OutlineInputBorder(
          borderRadius: BorderRadius.all(Radius.circular(12))),
      enabledBorder: const OutlineInputBorder(
          borderRadius: BorderRadius.all(Radius.circular(12))),
      focusedBorder: const OutlineInputBorder(
          borderRadius: BorderRadius.all(Radius.circular(12))),
    ),
  );
  await tester.pumpWidget(MaterialApp(
    theme: theme,
    home: GalleryUploadReviewPage(files: files),
  ));
  await tester.pump();
  for (var i = 0; i < 10; i++) {
    await tester.runAsync(() async {
      await Future<void>.delayed(const Duration(milliseconds: 100));
    });
    await tester.pump();
    if (find.byType(TextField).evaluate().isNotEmpty) break;
  }
}

List<GalleryPendingFile> _makeFiles(Directory dir, List<String> names) {
  return names.map((name) {
    final f = File('${dir.path}/$name')..writeAsBytesSync(base64Decode(_png1x1));
    return GalleryPendingFile(
      file: f,
      name: name,
      isVideo: false,
      isGif: false,
    );
  }).toList();
}

void main() {
  testWidgets(
      'upload review page: unified card / default no-compress / remove button',
      (tester) async {
    final dir = Directory.systemTemp.createTempSync('lw_gallery_test_');
    final files = _makeFiles(dir, ['photo.png']);
    await _pumpReview(tester, files);

    // 小图默认不压缩：预览位提示「选择压缩后查看预览图」
    expect(find.textContaining('选择压缩后查看预览图'), findsOneWidget);
    expect(find.text('生成预览'), findsNothing);
    expect(find.byTooltip('移除'), findsOneWidget);
    expect(find.text('压缩'), findsOneWidget);
    expect(find.text('不压缩'), findsOneWidget);

    // 切换压缩 -> 出现生成预览
    await tester.tap(find.text('压缩'));
    await tester.pump();
    expect(find.text('生成预览'), findsOneWidget);

    // 改回不压缩 -> 提示恢复
    await tester.tap(find.text('不压缩'));
    await tester.pump();
    expect(find.textContaining('选择压缩后查看预览图'), findsOneWidget);

    addTearDown(() {
      try {
        dir.deleteSync(recursive: true);
      } catch (_) {}
    });
  });

  testWidgets('upload review page: multiple files are all listed, finite scroll',
      (tester) async {
    final dir = Directory.systemTemp.createTempSync('lw_gallery_multi_');
    final files = _makeFiles(dir, ['first.png', 'second.png', 'third.png']);
    await _pumpReview(tester, files);

    // 多文件：标题/提示/校验都按多文件处理
    expect(find.text('上传 3 个文件'), findsOneWidget);
    final descField = tester.widget<TextField>(find.byType(TextField));
    expect(descField.decoration?.hintText ?? '', contains('多文件描述'));
    expect(find.textContaining('first.png'), findsOneWidget);
    expect(find.text('压缩'), findsWidgets);
    expect(find.text('不压缩'), findsWidgets);

    // 列表高度有限（不会出现无限滚动，导致只看到首个文件）
    final listFinder = find.byKey(const ValueKey('uploadReviewList'));
    final scrollable =
        find.descendant(of: listFinder, matching: find.byType(Scrollable));
    final pos = tester.state<ScrollableState>(scrollable).position;
    expect(pos.maxScrollExtent.isFinite, isTrue);
    expect(pos.maxScrollExtent, lessThan(5000));

    // 滚到底能看到最后一个文件
    await tester.drag(listFinder, const Offset(0, -1500));
    await tester.pumpAndSettle();
    expect(find.textContaining('third.png'), findsOneWidget);

    addTearDown(() {
      try {
        dir.deleteSync(recursive: true);
      } catch (_) {}
    });
  });
  testWidgets('upload review page: large video card shows clear choices and controls',
      (tester) async {
    final dir = Directory.systemTemp.createTempSync('lw_gallery_video_');
    // 稀疏文件：声明为 62.5MB，触发超建议值默认压缩
    final vf = File('${dir.path}/movie.mp4');
    final raf = vf.openSync(mode: FileMode.write);
    raf.setPositionSync(62 * 1024 * 1024 + 512 * 1024);
    raf.writeByteSync(0);
    raf.closeSync();
    final files = <GalleryPendingFile>[
      GalleryPendingFile(
        file: vf,
        name: '【微软模拟飞行2024】4K-120FPS.mp4',
        isVideo: true,
        isGif: false,
      ),
    ];
    await _pumpReview(tester, files);

    // 卡片标题、压缩/不压缩、强度面板（在下方）都要存在且可读
    expect(find.text('压缩'), findsOneWidget);
    expect(find.text('不压缩'), findsOneWidget);
    expect(find.text('压缩强度'), findsOneWidget);
    expect(find.textContaining('预估约'), findsOneWidget);
    expect(find.textContaining('视频在上传时本地压缩为 H.264'), findsOneWidget);
    expect(find.byTooltip('移除'), findsOneWidget);

    addTearDown(() {
      try {
        dir.deleteSync(recursive: true);
      } catch (_) {}
    });
  });

  testWidgets('upload review page: removing last file auto exits without crash',
      (tester) async {
    final dir = Directory.systemTemp.createTempSync('lw_gallery_empty_');
    final files = _makeFiles(dir, ['only.png']);
    final base = AppTheme.theme;
    final deco = base.inputDecorationTheme;
    final theme = base.copyWith(
      inputDecorationTheme: deco.copyWith(
        border: const OutlineInputBorder(
            borderRadius: BorderRadius.all(Radius.circular(12))),
        enabledBorder: const OutlineInputBorder(
            borderRadius: BorderRadius.all(Radius.circular(12))),
        focusedBorder: const OutlineInputBorder(
            borderRadius: BorderRadius.all(Radius.circular(12))),
      ),
    );
    Object? poppedResult;
    await tester.pumpWidget(MaterialApp(
      theme: theme,
      home: Builder(
        builder: (context) => Scaffold(
          body: Center(
            child: TextButton(
              onPressed: () async {
                poppedResult = await Navigator.push(
                  context,
                  MaterialPageRoute(
                    builder: (_) => GalleryUploadReviewPage(files: files),
                  ),
                );
              },
              child: const Text('open-review'),
            ),
          ),
        ),
      ),
    ));
    await tester.tap(find.text('open-review'));
    await tester.pump();
    for (var i = 0; i < 15; i++) {
      await tester.runAsync(() async {
        await Future<void>.delayed(const Duration(milliseconds: 80));
      });
      await tester.pump();
      if (find.byType(TextField).evaluate().isNotEmpty) break;
    }
    await tester.pump(const Duration(milliseconds: 350));
    expect(find.byType(GalleryUploadReviewPage), findsOneWidget);
    await tester.tap(find.byTooltip('移除'));
    await tester.pump();
    // 等待路由退出动画完成（页面准备阶段有持续转圈动画，不能用 pumpAndSettle）
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pump();
    // 文件清空后自动退出上传页，且返回的不是 bool（之前类型不匹配会崩溃/卡死）
    expect(find.byType(GalleryUploadReviewPage), findsNothing);
    expect(find.text('open-review'), findsOneWidget);
    expect(tester.takeException(), isNull);
    expect(poppedResult, isNotNull);
    expect(poppedResult is bool, isFalse);

    addTearDown(() {
      try {
        dir.deleteSync(recursive: true);
      } catch (_) {}
    });
  });
}
