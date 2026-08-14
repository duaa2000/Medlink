import 'package:get/get.dart';

import '../services/auth_service.dart';

class AuthController extends GetxController {
  final AuthService authService = AuthService();

  var isLoading = false.obs;

  // =========================
  // Request OTP
  // =========================

  Future<bool> requestOtp({
    required String phone,
    required String fullName,
  }) async {
    isLoading.value = true;

    final success = await authService.requestOtp(
      phone: phone,
      fullName: fullName,
    );

    isLoading.value = false;

    return success;
  }

  // =========================
  // Verify OTP
  // =========================

  Future<bool> verifyOtp({
    required String phone,
    required String code,
  }) async {
    isLoading.value = true;

    final token = await authService.verifyOtp(
      phone: phone,
      code: code,
    );

    isLoading.value = false;

    return token != null;
  }

  // =========================
  // Check Token
  // =========================

  Future<bool> checkPatient() async {
    return await authService.checkPatient();
  }

  // =========================
  // Logout
  // =========================

  Future<void> logout() async {
    await authService.logout();
  }
}