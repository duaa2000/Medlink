/// The token pair returned by `verify-otp` and `auth/refresh`.
class AuthTokens {
  const AuthTokens({
    required this.tokenType,
    required this.accessToken,
    required this.refreshToken,
    this.expiresIn,
    this.refreshExpiresIn,
  });

  final String tokenType;
  final String accessToken;
  final String refreshToken;

  /// Access token lifetime in seconds, as reported by the server.
  final int? expiresIn;

  /// Refresh token lifetime in seconds, as reported by the server.
  final int? refreshExpiresIn;

  /// Returns `null` when the payload does not carry a usable pair, so callers
  /// never treat a partial response as a successful login.
  static AuthTokens? tryParse(Map<String, dynamic>? json) {
    if (json == null) {
      return null;
    }

    // `token` is the documented backward-compatible alias of `access_token`.
    final accessToken =
        _nonEmptyString(json['access_token']) ?? _nonEmptyString(json['token']);
    final refreshToken = _nonEmptyString(json['refresh_token']);

    if (accessToken == null || refreshToken == null) {
      return null;
    }

    return AuthTokens(
      tokenType: _nonEmptyString(json['token_type']) ?? 'Bearer',
      accessToken: accessToken,
      refreshToken: refreshToken,
      expiresIn: _asInt(json['expires_in']),
      refreshExpiresIn: _asInt(json['refresh_expires_in']),
    );
  }

  /// Token values are deliberately excluded so they cannot leak into logs.
  @override
  String toString() => 'AuthTokens(tokenType: $tokenType)';

  static String? _nonEmptyString(Object? value) {
    if (value is String && value.isNotEmpty) {
      return value;
    }

    return null;
  }

  static int? _asInt(Object? value) {
    if (value is int) {
      return value;
    }

    if (value is String) {
      return int.tryParse(value);
    }

    return null;
  }
}
