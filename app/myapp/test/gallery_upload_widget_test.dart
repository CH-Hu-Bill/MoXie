import 'dart:convert';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:myapp/screens/gallery/gallery_screen.dart';

void main() {
  testWidgets(
      'upload review page: unified card / default no-compress / remove button',
      (tester) async {
    final dir = Directory.systemTemp.createTempSync('lw_gallery_test_');
    final file = File('${dir.path}/photo.png')
      ..writeAsBytesSync(base64Decode(
          'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    final files = [
      GalleryPendingFile(
        file: file,
        name: 'photo.png',
        isVideo: false,
        isGif: false,
      ),
    ];
    await tester.pumpWidget(MaterialApp(
      home: GalleryUploadReviewPage(files: files),
    ));
    await tester.pump();
    await tester.runAsync(() async {
      await Future<void>.delayed(const Duration(milliseconds: 100));
    });
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 200));

    // 小图默认不压缩：预览位提示「选择压缩后查看预览图」
    expect(find.textContaining('选择压缩后查看预览图'), findsOneWidget);
    expect(find.text('生成预览'), findsNothing);
    expect(find.byTooltip('移除'), findsOneWidget);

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
}
