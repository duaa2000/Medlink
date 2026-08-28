/// دوال تحقق (validation) نقية، بلا أي اعتماد على GetX أو Widgets،
/// حتى يمكن استخدامها وإعادة استخدامها من أي Controller مستقبلًا.
class Validators {
  Validators._();

  /// رقم هاتف سوري محلي: يبدأ بـ 09 ويتبعه 8 أرقام (10 أرقام إجمالاً).
  static final RegExp syrianLocalPhoneRegExp = RegExp(r'^09\d{8}$');

  static String? syrianPhone(String? value) {
    final v = (value ?? '').trim();
    if (v.isEmpty) return 'رقم الهاتف مطلوب';
    if (!syrianLocalPhoneRegExp.hasMatch(v)) {
      return 'رقم الهاتف غير صحيح، يجب أن يبدأ بـ 09 ويتكوّن من 10 أرقام';
    }
    return null;
  }

  /// اسم المريض: حروف عربية/إنجليزية ومسافات فقط، بلا أي رقم (عربي أو
  /// إنجليزي) أو رمز.
  static final RegExp _digitRegExp = RegExp(r'[0-9٠-٩]');

  static String? patientName(String? value) {
    final v = (value ?? '').trim();
    if (v.isEmpty) return 'اسم المريض مطلوب';
    if (_digitRegExp.hasMatch(v)) {
      return 'اسم المريض يجب أن يكون حروفًا فقط، بلا أرقام';
    }
    return null;
  }

  // TODO(auth-policy): هذا تحقق مؤقت لمرحلة التجربة فقط، لأن الحسابات
  // التجريبية الحالية في Seeder الباكند (DatabaseSeeder.php) كلمات سرها
  // أرقام فقط. عند اعتماد كلمات سر إنتاجية حقيقية يجب استبدال هذه الدالة
  // بسياسة تعقيد كاملة (حرف + رقم + رمز على الأقل).
  static String? testPasswordDigitsOnly(String? value) {
    final v = value ?? '';
    if (v.isEmpty) return 'كلمة السر مطلوبة';
    if (!RegExp(r'^\d+$').hasMatch(v)) {
      return 'كلمة السر تجريبيًا أرقام فقط حاليًا';
    }
    return null;
  }
}
