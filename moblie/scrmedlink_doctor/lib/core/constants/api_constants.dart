/// إعدادات الاتصال بالباكند (Laravel).
///
/// **الافتراضي الآن هو السيرفر الحقيقي** (`https://medlink-sy.com`) — لا
/// حاجة لتشغيل Docker محليًا لتجربة التطبيق. يبقى بالإمكان تجاوزه وقت
/// التشغيل بلا تعديل كود عند الحاجة لباكند محلي (تطوير/تصحيح):
///   flutter run --dart-define=MEDLINK_API_BASE_URL=http://10.0.2.2:8000   (محاكي Android)
///   flutter run --dart-define=MEDLINK_API_BASE_URL=http://localhost:8000  (جهاز فعلي بعد adb reverse، أو Chrome/iOS Simulator)
///
/// إضافة `/api` أو `/` في آخر القيمة (محليًا كانت أم للسيرفر الحقيقي) لا
/// تكسر شيئًا — تُزال تلقائيًا أدناه قبل بناء أي endpoint، فلا يتكرر
/// المسار (`/api/api/...`).
class ApiConstants {
  ApiConstants._();

  static const String baseUrl = String.fromEnvironment(
    'MEDLINK_API_BASE_URL',
    defaultValue: 'https://medlink-sy.com',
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

  /// تسجيل الخروج — مسار **مشترك** لا يقع تحت `/staff/`، ويُلغي توكن
  /// الوصول والـrefresh معًا (API_staff_clinic_login_DOCS §4).
  static String get logoutEndpoint => '$_normalizedBaseUrl/api/auth/logout';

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

  /// الأوقات التي يمكن لحجز جديد أخذها الآن (STAFF_API_DOCS §7.9a، v12).
  static String sessionAvailableSlotsEndpoint(int sessionId) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/$sessionId/available-slots';

  /// تأجيل موعد واحد أو مجموعة، لنفس اليوم أو ليوم آخر (STAFF_API_DOCS §7.7).
  static String sessionPostponeEndpoint(int sessionId) =>
      '$_normalizedBaseUrl/api/v1/staff/sessions/$sessionId/postpone';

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

  /// سجل إشعارات الموظفة نفسها، للقراءة فقط (STAFF_API_DOCS §9.3).
  static String get staffNotificationsEndpoint =>
      '$_normalizedBaseUrl/api/v1/staff/notifications';

  /// تذكرة بثّ التحديث الحيّ، صالحة 60 ثانية ولمرة واحدة (STAFF_SSE_DOCS §5.1).
  static String get eventsTicketEndpoint =>
      '$_normalizedBaseUrl/api/v1/staff/events/ticket';

  /// قناة الأحداث نفسها — تُصادَق بالتذكرة في المسار لا بالتوكن، لأن بثّ
  /// SSE لا يحمل ترويسات (STAFF_SSE_DOCS §4, §5.2).
  static String eventsStreamEndpoint(String ticket) =>
      '$_normalizedBaseUrl/api/v1/staff/events?ticket=$ticket';

  /// إلغاء موعد — السبب اختياري منذ 2026-10-06 (§8.2).
  static String visitCancelEndpoint(int visitId) =>
      '$_normalizedBaseUrl/api/v1/staff/visits/$visitId/cancel';

  /// تصحيح رقم هاتف/اسم خاطئ على موعد واحد (§8.3).
  static String visitCorrectIdentityEndpoint(int visitId) =>
      '$_normalizedBaseUrl/api/v1/staff/visits/$visitId/correct-identity';

  /// تسجيل توكن FCM لهذا الجهاز — upsert آمن عند كل إقلاع
  /// (docs/mobile/STAFF_APP_PUSH_NOTIFICATIONS.md §3.4).
  static String get staffDeviceTokensEndpoint =>
      '$_normalizedBaseUrl/api/v1/staff/device-tokens';
}
