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

  /// الجدول الأسبوعي للعيادة (STAFF_API_DOCS §6.1) — القائمة والإنشاء.
  static String get scheduleTemplatesEndpoint =>
      '$_normalizedBaseUrl/api/v1/staff/schedule-templates';

  /// قالب يوم واحد بعينه، للتعديل أو الحذف (STAFF_API_DOCS §6.2).
  static String scheduleTemplateEndpoint(int templateId) =>
      '$_normalizedBaseUrl/api/v1/staff/schedule-templates/$templateId';

  /// `date` بصيغة `YYYY-MM-DD` (STAFF_API_DOCS §7.1).
  static String sessionByDateEndpoint(String date) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/by-date/$date';

  /// طابور الجلسة: قائمة المواعيد (§7.3) وإنشاء موعد جديد (§7.9) — نفس
  /// المسار بفعلين مختلفين.
  static String sessionVisitsEndpoint(int sessionId) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/$sessionId/visits';

  /// بدء استقبال المواعيد فعليًا (STAFF_API_DOCS §7.8).
  static String sessionStartEndpoint(int sessionId) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/$sessionId/start';

  /// إيقاف مؤقت واستئناف (STAFF_API_DOCS §7.4).
  static String sessionPauseEndpoint(int sessionId) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/$sessionId/pause';

  static String sessionResumeEndpoint(int sessionId) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/$sessionId/resume';

  /// تحديث حالة موعد — `completed`/`no_show`/`deferred` فقط (§8.1).
  static String visitStatusEndpoint(int visitId) =>
      '$_normalizedBaseUrl/api/v1/staff/visits/$visitId/status';

  /// "معاينة الآن": جعل هذا الموعد المريض الحالي للجلسة (§8.1a).
  static String visitExamineNowEndpoint(int visitId) =>
      '$_normalizedBaseUrl/api/v1/staff/visits/$visitId/examine-now';

  /// إلغاء موعد — يتطلب سببًا نصيًا (§8.2).
  static String visitCancelEndpoint(int visitId) =>
      '$_normalizedBaseUrl/api/v1/staff/visits/$visitId/cancel';
}
