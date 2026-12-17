import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:myapp/services/storage_service.dart';

void main() {
  test('gallery total is cached separately from paged items', () async {
    SharedPreferences.setMockInitialValues({});
    await StorageService().init();
    final storage = StorageService();

    // 只加载了第一页 50 条，但服务端总数是 137
    final page = List<Map<String, dynamic>>.generate(
      50,
      (i) => {'id': 'g$i', 'image_url': 'x.jpg', 'uploaded_at': '2026-12-17'},
    );
    await storage.cacheGallery('demo001', page, total: 137);

    expect(storage.getCachedGallery('demo001')!.length, 50);
    expect(storage.getCachedGalleryTotal('demo001'), 137);

    await storage.clearClassCaches('demo001');
    expect(storage.getCachedGallery('demo001'), isNull);
    expect(storage.getCachedGalleryTotal('demo001'), isNull);
  });
}
