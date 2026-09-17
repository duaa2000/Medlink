import 'package:get/get.dart';

import '../core/network/api_result.dart';
import '../models/patient.dart';
import '../services/auth_service.dart';

/// Single owner of the patient session, per
/// `docs/API_patient _login_Documentation.md`.
///
/// [patient] and [isAuthenticated] are the one source of truth every screen
/// reads instead of tracking session state itself. [isAuthenticated] flips to
/// `false` whenever the session ends for any reason — an explicit logout, or
/// the shared API client discovering mid-request that it is already over
/// (§3.9) — so a screen only needs to watch it to know when to return to
/// Login.
class AuthController extends GetxController {
  AuthController({AuthService? authService})
      : _authService = authService ?? AuthService();

  /// One instance for the whole app, so the session survives screen
  /// rebuilds — the same pattern `HomeController` uses.
  static AuthController get instance => Get.isRegistered<AuthController>()
      ? Get.find<AuthController>()
      : Get.put(AuthController(), permanent: true);

  final AuthService _authService;

  final RxBool isLoading = false.obs;
  final RxBool isAuthenticated = false.obs;
  final Rxn<Patient> patient = Rxn<Patient>();

  /// §4.1 — starts or resends a phone verification flow.
  Future<bool> requestOtp({
    required String phone,
    required String fullName,
  }) async {
    isLoading.value = true;

    final result =
        await _authService.requestOtp(phone: phone, fullName: fullName);

    isLoading.value = false;

    return result is ApiSuccess;
  }

  /// §4.2 — on success the session is already authenticated; the caller does
  /// not need to call [loadCurrentPatient] afterward.
  Future<bool> verifyOtp({required String phone, required String code}) async {
    isLoading.value = true;

    final result = await _authService.verifyOtp(phone: phone, code: code);

    isLoading.value = false;

    switch (result) {
      case ApiSuccess(data: final verifiedPatient):
        _applyAuthenticated(verifiedPatient);

        return true;

      case ApiError():
        return false;
    }
  }

  /// §4.3 / §3.6 — validates the session and (re)loads the current patient.
  /// Called wherever the patient has not already been validated in the
  /// current session, e.g. Home initialization.
  Future<ApiResult<Patient>> loadCurrentPatient() async {
    final result = await _authService.fetchCurrentPatient();

    switch (result) {
      case ApiSuccess(data: final fetched):
        _applyAuthenticated(fetched);

      case ApiError(failure: final failure):
        // `401`/`403` here means the session itself is not usable — clear it
        // rather than leaving stale patient data behind (§4.3 failure table).
        if (failure.isSessionOver) {
          await endSession();
        }
    }

    return result;
  }

  /// §4.5 — always ends the local session, even when the server call fails:
  /// §3.10 requires that logout never leaves a usable refresh token behind.
  Future<ApiResult<void>> logout() async {
    final result = await _authService.logout();
    _clearLocalState();

    return result;
  }

  /// Ends the session with no server round trip — used when the shared API
  /// client has already determined it is over (a refused refresh, or a
  /// `403 FORBIDDEN` on an ordinary authenticated request).
  Future<void> endSession() async {
    await _authService.clearStoredSession();
    _clearLocalState();
  }

  void _applyAuthenticated(Patient value) {
    patient.value = value;
    isAuthenticated.value = true;
  }

  void _clearLocalState() {
    patient.value = null;
    isAuthenticated.value = false;
  }
}
