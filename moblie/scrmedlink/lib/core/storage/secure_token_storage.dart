import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../../models/auth_tokens.dart';

/// Platform secure storage for the patient token pair.
///
/// The refresh token is read only by the shared API client when calling
/// `POST /api/auth/refresh`; it is never attached to ordinary requests and
/// never logged.
class SecureTokenStorage {
  SecureTokenStorage({FlutterSecureStorage? storage})
      : _storage = storage ??
            const FlutterSecureStorage(
              aOptions: AndroidOptions(encryptedSharedPreferences: true),
              iOptions: IOSOptions(
                accessibility: KeychainAccessibility.first_unlock_this_device,
              ),
            );

  static const String _accessTokenKey = 'medlink.patient.access_token';
  static const String _refreshTokenKey = 'medlink.patient.refresh_token';

  final FlutterSecureStorage _storage;

  Future<String?> readAccessToken() => _read(_accessTokenKey);

  Future<String?> readRefreshToken() => _read(_refreshTokenKey);

  /// Persists both tokens. A partially written pair is cleared instead of kept,
  /// so a failed write can never leave a usable refresh token behind.
  Future<void> save(AuthTokens tokens) async {
    try {
      await _storage.write(key: _accessTokenKey, value: tokens.accessToken);
      await _storage.write(key: _refreshTokenKey, value: tokens.refreshToken);
    } catch (_) {
      await clear();
      rethrow;
    }
  }

  Future<void> clear() async {
    await _storage.delete(key: _accessTokenKey);
    await _storage.delete(key: _refreshTokenKey);
  }

  /// True when any credential is present locally. This does not prove that the
  /// session is valid; only the backend can confirm that.
  Future<bool> hasStoredCredentials() async {
    final accessToken = await readAccessToken();

    if (accessToken != null) {
      return true;
    }

    return await readRefreshToken() != null;
  }

  Future<String?> _read(String key) async {
    final value = await _storage.read(key: key);

    if (value == null || value.isEmpty) {
      return null;
    }

    return value;
  }
}
