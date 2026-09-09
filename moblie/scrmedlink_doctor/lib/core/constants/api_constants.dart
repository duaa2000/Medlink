/// إعدادات الاتصال بالباكند (Laravel).
///
/// ملاحظة مهمة حسب بيئة التشغيل (راجع docs/SETUP.md):
/// - محاكي Android (Android Emulator): استخدم http://10.0.2.2:8000
///   (فـ "localhost" داخل المحاكي يشير إلى المحاكي نفسه لا الجهاز المضيف).
/// - جهاز فعلي على نفس شبكة الـ Wi-Fi: استخدم عنوان IP المحلي للجهاز
///   المضيف (مثل http://192.168.x.x:8000).
/// - متصفح Chrome (flutter run -d chrome) أو iOS Simulator: يعمل
///   "localhost" مباشرة بلا تعديل.
///
/// بشاشة واحدة (تسجيل الدخول) لا حاجة لأكثر من قيمة واحدة تُبدَّل يدويًا
/// حسب بيئة التجربة الحالية.
class ApiConstants {
  ApiConstants._();

  /// يمكن تجاوزها وقت التشغيل بلا تعديل كود، مثال لجهاز Android فعلي بعد
  /// `adb reverse tcp:8000 tcp:8000`:
  ///   flutter run --dart-define=MEDLINK_API_BASE_URL=http://localhost:8000
  /// أو لمحاكي Android:
  ///   flutter run --dart-define=MEDLINK_API_BASE_URL=http://10.0.2.2:8000
  /// إضافة `/api` أو `/` في آخر القيمة لا تكسر شيئًا — تُزال تلقائيًا أدناه
  /// قبل بناء أي endpoint، فلا يتكرر المسار (`/api/api/...`).
  static const String baseUrl = String.fromEnvironment(
    'MEDLINK_API_BASE_URL',
    defaultValue: 'http://localhost:8000',
  );

  /// [baseUrl] بعد إزالة أي `/` أو `/api` زائدة في آخره.
  static String get _normalizedBaseUrl {
    var url = baseUrl;
    while (url.endsWith('/')) {
      url = url.substring(0, url.length - 1);
    }
    if (url.endsWith('/api')) {
      url = url.substring(0, url.length - '/api'.length);
    }
    return url;
  }

  static String get staffLoginEndpoint =>
      '$_normalizedBaseUrl/api/staff/auth/login';

  // ---------------------------------------------------------------------------
  // واجهة v1 — كلها مغلَّفة بـ {success, message, data, errors}
  // (راجع docs/STAFF_API_DOCS.md §2).
  // ---------------------------------------------------------------------------

  /// يُرجع بيانات الموظف مع سياق عيادته (`data.clinic.clinic_id`) — هذا هو
  /// المعرّف المستخدم في [clinicSettingsEndpoint] (STAFF_API_DOCS §4).
  static String get meEndpoint => '$_normalizedBaseUrl/api/v1/staff/me';

  static String clinicSettingsEndpoint(int clinicId) =>
      '$_normalizedBaseUrl/api/v1/staff/clinics/$clinicId/settings';

  /// الجدول الأسبوعي للعيادة (STAFF_API_DOCS §6.1). قراءة فقط في هذه
  /// المرحلة — الإنشاء/التعديل/الحذف من setting2 يبقى محليًا حتى الآن.
  static String get scheduleTemplatesEndpoint =>
      '$_normalizedBaseUrl/api/v1/staff/schedule-templates';

  /// `date` بصيغة `YYYY-MM-DD` (STAFF_API_DOCS §7.1).
  static String sessionByDateEndpoint(String date) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/by-date/$date';

  /// إنشاء موعد داخل جلسة محددة (STAFF_API_DOCS §7.9).
  static String sessionVisitsEndpoint(int sessionId) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/$sessionId/visits';
}
