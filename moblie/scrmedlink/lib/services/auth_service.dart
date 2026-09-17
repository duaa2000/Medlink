import '../core/constants/api_constants.dart';
import '../core/network/api_client.dart';
import '../core/network/api_result.dart';
import '../core/storage/secure_token_storage.dart';
import '../models/auth_tokens.dart';
import '../models/patient.dart';

/// Patient authentication, as documented in
/// `docs/API_patient _login_Documentation.md`.
///
/// These eight endpoints are the pre-existing, permanently-flat legacy auth
/// routes (`PATIENT_API_DOCS.md` §2) — they never carry the `/api/v1`
/// standard envelope, so calls here go through [ApiClient.postJson] /
/// [ApiClient.getJson] rather than the enveloped helpers every other service
/// uses.
class AuthService {
  factory AuthService({ApiClient? apiClient, SecureTokenStorage? tokenStorage}) {
    final storage = tokenStorage ?? SecureTokenStorage();

    return AuthService._(apiClient ?? ApiClient(tokenStorage: storage), storage);
  }

  AuthService._(this._apiClient, this._tokenStorage);

  final ApiClient _apiClient;
  final SecureTokenStorage _tokenStorage;

  /// §4.1 — starts or resends a phone verification flow. No session state
  /// changes here; the OTP itself is never generated, reused, or validated
  /// on the client.
  Future<ApiResult<void>> requestOtp({
    required String phone,
    required String fullName,
  }) async {
    final result = await _apiClient.postJson(
      ApiConstants.requestOtp,
      body: {'phone': phone, 'full_name': fullName},
    );

    return switch (result) {
      ApiSuccess() => const ApiSuccess<void>(null),
      ApiError(failure: final failure) => ApiError<void>(failure),
    };
  }

  /// §4.2 — verifies the code and, on success, stores both tokens and
  /// returns the authenticated patient. The client must not proceed to Home
  /// until both tokens are confirmed present and stored (§3.1).
  Future<ApiResult<Patient>> verifyOtp({
    required String phone,
    required String code,
  }) async {
    final result = await _apiClient.postJson(
      ApiConstants.verifyOtp,
      body: {'phone': phone, 'code': code},
    );

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => await _completeLogin(data),
    };
  }

  Future<ApiResult<Patient>> _completeLogin(Map<String, dynamic> data) async {
    final tokens = AuthTokens.tryParse(data);
    final patient = Patient.tryParse(data['patient']);

    // A response missing either half is not a partial success: nothing is
    // stored, and the caller sees the same failure as a network error.
    if (tokens == null || patient == null) {
      return const ApiError(ApiFailure(kind: ApiFailureKind.unexpected));
    }

    await _tokenStorage.save(tokens);

    return ApiSuccess(patient);
  }

  /// §4.3 — validates the session and returns the current patient. Preferred
  /// going forward is `GET /api/v1/patient/me` (`PATIENT_API_DOCS.md` §2),
  /// but this legacy route remains permanently valid and is what the rest of
  /// this flat auth surface already uses.
  Future<ApiResult<Patient>> fetchCurrentPatient() async {
    final result = await _apiClient.getJson(ApiConstants.patientMe);

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => switch (Patient.tryParse(data)) {
          null => const ApiError(ApiFailure(kind: ApiFailureKind.unexpected)),
          final patient => ApiSuccess(patient),
        },
    };
  }

  /// §4.5 — revokes the token pair server-side, then clears it locally
  /// regardless of the outcome: §3.10 requires that a confirmed logout never
  /// leaves a usable refresh token behind, even on a `401` or network error.
  Future<ApiResult<void>> logout() async {
    final result = await _apiClient.postJson(
      ApiConstants.logout,
      authenticated: true,
      // A logout in flight is not worth refreshing for — the session is
      // being torn down either way.
      refreshOnUnauthorized: false,
    );

    await _tokenStorage.clear();

    return switch (result) {
      ApiSuccess() => const ApiSuccess<void>(null),
      ApiError(failure: final failure) => ApiError<void>(failure),
    };
  }

  /// Clears local credentials with no server round trip — used when the
  /// shared [ApiClient] has already determined the session is over (a
  /// refused refresh, or a `403 FORBIDDEN` on an ordinary request) and there
  /// is nothing left to revoke.
  Future<void> clearStoredSession() => _tokenStorage.clear();
}
