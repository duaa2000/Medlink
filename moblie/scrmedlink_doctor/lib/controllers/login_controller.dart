import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../core/utils/validators.dart';
import '../services/auth_service.dart';

/// يدير حالة شاشة تسجيل الدخول: قيم الحقلين، التحقق المحلي، وطلب تسجيل
/// الدخول الفعلي مقابل الباكند. لا يحمل أي إشارة لـ BuildContext/Navigator —
/// التنقّل بعد النجاح مسؤولية الشاشة (View) بناءً على نتيجة [submit].
class LoginController extends GetxController {
  LoginController({AuthService? authService})
    : _authService = authService ?? AuthService();

  final AuthService _authService;

  final TextEditingController phoneController = TextEditingController();
  final TextEditingController passwordController = TextEditingController();

  final RxBool obscurePassword = true.obs;
  final RxBool isLoading = false.obs;
  final RxBool hasSubmittedOnce = false.obs;

  /// أخطاء تحقق محلية (شكل الحقل)، منفصلة عن [serverError] (فشل الباكند).
  final RxnString phoneError = RxnString();
  final RxnString passwordError = RxnString();

  /// رسالة فشل عامة من الباكند (بيانات دخول خاطئة/تجاوز محاولات/شبكة).
  final RxnString serverError = RxnString();

  void toggleObscurePassword() {
    obscurePassword.value = !obscurePassword.value;
  }

  void onPhoneChanged(String value) {
    if (hasSubmittedOnce.value) {
      phoneError.value = Validators.syrianPhone(value);
    }
    if (serverError.value != null) serverError.value = null;
  }

  void onPasswordChanged(String value) {
    if (hasSubmittedOnce.value) {
      passwordError.value = Validators.testPasswordDigitsOnly(value);
    }
    if (serverError.value != null) serverError.value = null;
  }

  bool _validateLocally() {
    hasSubmittedOnce.value = true;
    phoneError.value = Validators.syrianPhone(phoneController.text);
    passwordError.value = Validators.testPasswordDigitsOnly(
      passwordController.text,
    );
    return phoneError.value == null && passwordError.value == null;
  }

  /// يُستدعى عند الضغط على "دخول". يُعيد بيانات تسجيل الدخول عند النجاح
  /// (لتنتقل الشاشة بعدها)، أو `null` عند فشل التحقق المحلي أو فشل الطلب
  /// (في حالة فشل الطلب تكون الرسالة موجودة في [serverError]).
  Future<StaffLoginResult?> submit() async {
    if (!_validateLocally()) return null;

    isLoading.value = true;
    serverError.value = null;

    try {
      return await _authService.loginStaff(
        phone: phoneController.text.trim(),
        password: passwordController.text,
      );
    } on AuthException catch (e) {
      serverError.value = e.message;
      return null;
    } finally {
      isLoading.value = false;
    }
  }

  @override
  void onClose() {
    phoneController.dispose();
    passwordController.dispose();
    super.onClose();
  }
}
