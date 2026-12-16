import 'package:flutter_test/flutter_test.dart';
import 'package:myapp/services/api_service.dart';

void main() {
  test('LwCancelToken cancel marks cancelled and throws CANCELLED', () {
    final token = LwCancelToken();
    expect(token.cancelled, false);
    token.throwIfCancelled(); // 未取消不抛异常
    token.cancel();
    expect(token.cancelled, true);
    expect(
      () => token.throwIfCancelled(),
      throwsA(isA<ApiException>().having((e) => e.code, 'code', 'CANCELLED')),
    );
  });
}
