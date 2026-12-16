import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:myapp/screens/endpoint_setup_screen.dart';
import 'package:myapp/services/storage_service.dart';

void main() {
  testWidgets('endpoint setup saves server url and enters next page',
      (tester) async {
    SharedPreferences.setMockInitialValues({});
    await StorageService().init();
    var configured = false;
    await tester.pumpWidget(MaterialApp(
      home: EndpointSetupScreen(onConfigured: () => configured = true),
    ));
    await tester.pump();
    expect(find.text('连接服务器'), findsOneWidget);
    expect(find.text('保存并进入'), findsOneWidget);
    await tester.tap(find.text('保存并进入'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 100));
    expect(configured, true);
    expect(StorageService().getServerBaseUrl(), isNotEmpty);
  });
}
