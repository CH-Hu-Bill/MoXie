/// API configuration template.
///
/// [baseUrl] 现在可在运行时由用户在「服务器端点」页修改（保存在 SharedPreferences），
/// 这里的值仅作为内置默认（CI 可用 `API_BASE_URL` Secret 覆盖）。
/// 因此不再是 const：`ApiConfig.baseUrl = ...`。
class ApiConfig {
  /// 2.4.4：不再内置默认地址；首次启动由用户在设置页填写并保存。
  static String baseUrl = '';

  static String get apiEndpoint => '$baseUrl/app_api.php';
  static const String appVersion = '2.4.4';
  static const String minWebVersion = '2.0.0';
}
