import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:myapp/config/api_config.dart';
import 'package:myapp/screens/endpoint_setup_screen.dart';
import 'package:myapp/services/storage_service.dart';

void main() {
  testWidgets('endpoint setup starts empty and requires a url',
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

    // 2.4.4：首次进入输入框为空，不再预填默认网址
    final field = tester.widget<TextField>(find.byType(TextField));
    expect(field.controller!.text, isEmpty);

    // 空地址不能保存
    await tester.tap(find.text('保存并进入'));
    await tester.pump();
    expect(configured, false);
    expect(find.text('请输入服务器地址'), findsOneWidget);

    await tester.enterText(find.byType(TextField), '192.168.1.5:8000');
    await tester.tap(find.text('保存并进入'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 100));
    expect(configured, true);
    expect(StorageService().getServerBaseUrl(), 'http://192.168.1.5:8000');
    expect(ApiConfig.baseUrl, 'http://192.168.1.5:8000');
  });

  testWidgets('endpoint setup editing mode shows current url with save button',
      (tester) async {
    SharedPreferences.setMockInitialValues({
      'server_base_url': 'http://10.0.0.8:8000',
    });
    await StorageService().init();
    ApiConfig.baseUrl = 'http://10.0.0.8:8000';
    var configured = false;
    await tester.pumpWidget(MaterialApp(
      home: EndpointSetupScreen(
        editing: true,
        onConfigured: () => configured = true,
      ),
    ));
    await tester.pump();
    expect(find.text('修改请求网址'), findsOneWidget);
    expect(find.text('保存'), findsOneWidget);
    final field = tester.widget<TextField>(find.byType(TextField));
    expect(field.controller!.text, 'http://10.0.0.8:8000');
    await tester.tap(find.text('保存'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 100));
    expect(configured, true);
  });

}
