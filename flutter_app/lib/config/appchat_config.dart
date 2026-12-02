class AppChatConfig {
  static const String apiBaseUrl = String.fromEnvironment(
    'APPCHAT_API_BASE_URL',
    defaultValue: 'https://your-domain.com/',
  );

  static const String apiKey = String.fromEnvironment(
    'APPCHAT_API_KEY',
    defaultValue: 'CHANGE_ME_APPCHAT_API_KEY',
  );

  static const String defaultSocketHost = String.fromEnvironment(
    'APPCHAT_SOCKET_HOST',
    defaultValue: 'socket.your-domain.com',
  );

  static const int defaultSocketPort = int.fromEnvironment(
    'APPCHAT_SOCKET_PORT',
    defaultValue: 443,
  );

  static const String shareBaseUrl = String.fromEnvironment(
    'APPCHAT_SHARE_BASE_URL',
    defaultValue: 'https://your-domain.com/share',
  );

  static String normalizedApiBaseUrl() {
    return apiBaseUrl.endsWith('/') ? apiBaseUrl : '$apiBaseUrl/';
  }
}
