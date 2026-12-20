import 'package:flutter_test/flutter_test.dart';
import 'package:myapp/screens/gallery/gallery_screen.dart';

void main() {
  test('old cache without paging metadata infers page and hasMore', () {
    // 旧缓存：只有第一页 50 条，服务端总数 137 -> 还能继续下滑加载
    final first = galleryPagingFromCache(itemCount: 50, total: 137);
    expect(first.page, 1);
    expect(first.hasMore, true);

    // 旧缓存已有 2 页 100 条，总数 137 -> 从第 2 页继续往后加载第 3 页
    final second = galleryPagingFromCache(itemCount: 100, total: 137);
    expect(second.page, 2);
    expect(second.hasMore, true);

    // 已全部加载完 -> 不再显示可加载
    final done = galleryPagingFromCache(itemCount: 137, total: 137);
    expect(done.page, 3);
    expect(done.hasMore, false);
  });

  test('cached paging metadata wins when total is unavailable', () {
    final p = galleryPagingFromCache(
      itemCount: 50,
      cachedPage: 4,
      cachedHasMore: true,
    );
    expect(p.page, 4);
    expect(p.hasMore, true);
    final last = galleryPagingFromCache(
      itemCount: 50,
      cachedPage: 4,
      cachedHasMore: false,
    );
    expect(last.page, 4);
    expect(last.hasMore, false);
  });

  test('total takes precedence over stale hasMore metadata', () {
    // 删图后 total 变小，即使缓存里 hasMore 还是 true，也以真实总数判断
    final p = galleryPagingFromCache(
      itemCount: 50,
      total: 50,
      cachedPage: 1,
      cachedHasMore: true,
    );
    expect(p.page, 1);
    expect(p.hasMore, false);
  });
}
