import '../core/constants/api_constants.dart';
import '../core/network/api_exception.dart';
import '../core/network/staff_api_client.dart';
import '../models/available_slots.dart';
import '../models/booking_confirmations.dart';
import '../models/clinic_session.dart';
import '../models/queue_visit.dart';

/// جلسات العمل اليومية وإنشاء المواعيد داخلها (STAFF_API_DOCS.md §7.1, §7.9).
class SessionService {
  SessionService({StaffApiClient? client})
    : _client = client ?? StaffApiClient();

  final StaffApiClient _client;

  static String _formatDate(DateTime date) {
    final y = date.year.toString().padLeft(4, '0');
    final m = date.month.toString().padLeft(2, '0');
    final d = date.day.toString().padLeft(2, '0');
    return '$y-$m-$d';
  }

  /// يجلب/يولّد (§7.1) جلسة يوم `date`. `404` (لا جدول عمل لذلك اليوم) يُترجَم
  /// لرسالة عربية واضحة مع إبقاء `code == 'NOT_FOUND'` للتفرّع البرمجي.
  Future<ClinicSession> forDate(DateTime date) async {
    try {
      final data = await _client.get(
        ApiConstants.sessionByDateEndpoint(_formatDate(date)),
      );
      return ClinicSession.fromJson(data);
    } on ApiException catch (e) {
      if (e.code == 'NOT_FOUND') {
        throw ApiException(
          'لا يوجد جدول عمل مسجَّل لهذا اليوم في العيادة.',
          code: e.code,
        );
      }
      rethrow;
    }
  }

  /// تسجيل موعد داخل جلسة `sessionId` (§7.9). الوقت إمّا موضع مختار من
  /// [availableSlots] (`slotKey`) أو وقت مكتوب (`requestedTime`) أو لا شيء
  /// (أول موضع فارغ) — `slotKey` و`requestedTime` متنافيان (422 لو اجتمعا).
  ///
  /// كل أعلام التأكيد تبقى `false` في المحاولة الأولى، ولا يُرفع أيّها إلا
  /// بتأكيد صريح من الموظفة على حوار بُني من ردّ الخادم نفسه (§7.9).
  Future<Map<String, dynamic>> addVisit(
    int sessionId, {
    required String phone,
    required String attendeeName,
    required String idempotencyKey,
    String? requestedTime,
    int? slotKey,
    BookingConfirmations confirmations = const BookingConfirmations(),
  }) {
    return _client.post(
      ApiConstants.sessionVisitsEndpoint(sessionId),
      idempotencyKey: idempotencyKey,
      body: {
        'phone': phone,
        'attendee_name': attendeeName,
        if (requestedTime != null) 'requested_time': requestedTime,
        if (slotKey != null) 'slot_key': slotKey,
        ...confirmations.toBody(),
      },
    );
  }

  /// الأوقات المتاحة لحجز جديد الآن (§7.9a). `null` إن لم يكن الخادم يدعم
  /// الميزة بعد (`404`/`405`) — تعود الشاشة حينها لإدخال الوقت يدويًا.
  Future<AvailableSlots?> availableSlots(int sessionId) async {
    try {
      final data = await _client.get(
        ApiConstants.sessionAvailableSlotsEndpoint(sessionId),
      );
      return AvailableSlots.fromJson(data);
    } on ApiException catch (e) {
      if (e.statusCode == 404 || e.statusCode == 405) return null;
      rethrow;
    }
  }

  /// طابور الجلسة (§7.3). يصل مرتَّبًا بـ`internal_queue_number` تصاعديًا،
  /// ولا يُعاد فرزه هنا ولا في الواجهة.
  Future<SessionQueue> visits(
    int sessionId, {
    bool includeCancelled = false,
  }) async {
    // الملغاة مستثناة افتراضيًا من الخادم؛ إظهارها خيار صريح للموظفة (§7.3).
    final url =
        ApiConstants.sessionVisitsEndpoint(sessionId) +
        (includeCancelled ? '?include_cancelled=1' : '');
    final data = await _client.get(url);
    return SessionQueue.fromJson(data);
  }

  /// بدء الجلسة (§7.8). الخادم يرفض البدء قبل الوقت المخطط بـ422، ويتعامل
  /// مع تكرار الضغط كعملية واحدة (idempotent) فيُعيد الحالة القائمة بلا خطأ.
  Future<ClinicSession> start(int sessionId) async {
    final data = await _client.post(
      ApiConstants.sessionStartEndpoint(sessionId),
    );
    return ClinicSession.fromJson(data);
  }

  /// إيقاف مؤقت/استئناف (§7.4): يغيّران حالة الجلسة فقط ولا يمسّان أي موعد
  /// أو ترقيم. الاستئناف يُدخل المريض التالي تلقائيًا إن كانت الغرفة شاغرة.
  /// تكرار نفس الإجراء يُرفض بـ`409 SESSION_NOT_ACTIVE` لا يُعاد تطبيقه.
  Future<void> pause(int sessionId) =>
      _client.post(ApiConstants.sessionPauseEndpoint(sessionId));

  Future<void> resume(int sessionId) =>
      _client.post(ApiConstants.sessionResumeEndpoint(sessionId));

  /// §8.1 — القيم المقبولة `completed`/`no_show`/`deferred` فقط.
  /// `completed` يُنهي المعاينة **ويُدخل التالي تلقائيًا**؛ `no_show` يُفرغ
  /// الغرفة بلا إدخال أحد (قرار الموظفة عبر [examineNow]).
  Future<void> updateVisitStatus(int visitId, String status) => _client.patch(
    ApiConstants.visitStatusEndpoint(visitId),
    body: {'status': status},
  );

  /// §8.1a — جعل هذا الموعد المريض الحالي، في الدور أو خارجه.
  ///
  /// المحاولة الأولى بلا أعلام. الخادم يسأل بـ409: `SESSION_ACTIVATION_REQUIRED`
  /// (الجلسة لم تبدأ أو متوقفة) و/أو `CURRENT_PATIENT_EXISTS` (مريض في
  /// الغرفة)، ولا يُرفع أيّ علم إلا بتأكيد صريح من الموظفة.
  Future<void> examineNow(
    int visitId, {
    bool confirmSessionActivation = false,
    bool confirmEndCurrent = false,
  }) => _client.post(
    ApiConstants.visitExamineNowEndpoint(visitId),
    body: {
      if (confirmSessionActivation) 'confirm_session_activation': true,
      if (confirmEndCurrent) 'confirm_end_current': true,
    },
  );

  /// تأجيل موعد أو مجموعة (§7.7). الحالات الأربع تتحدد بحقلين:
  /// `mode` (فردي/جماعي) ووجود `targetSessionId` من عدمه (نفس اليوم/يوم آخر).
  ///
  /// `confirm` يبقى `false` في المحاولة الأولى دومًا: الخادم يردّ حينها
  /// بـ`409 POSTPONE_CONFIRMATION_REQUIRED` مع معاينة كل موعد (وقته قبل
  /// وبعد)، ولا يُعاد الإرسال بـ`true` إلا بقرار بشري صريح. بقية التأكيدات
  /// (السعة، انحراف الموضع، حصة المسبق) تُجمَع في [confirmations].
  ///
  /// `Idempotency-Key` مطلوب لأن مسار "يوم آخر" يُنشئ حجزًا، ويُعاد استخدام
  /// نفس المفتاح في التأكيد — الردّ الفاشل لا يُخزَّن فلا يقع تعارض (§2).
  Future<Map<String, dynamic>> postpone(
    int sessionId, {
    required String mode,
    required String idempotencyKey,
    int? visitId,
    String? fromTime,
    String? toTime,
    int? targetSessionId,
    String? targetTime,
    int? shiftMinutes,
    bool confirm = false,
    BookingConfirmations confirmations = const BookingConfirmations(),
  }) {
    return _client.post(
      ApiConstants.sessionPostponeEndpoint(sessionId),
      idempotencyKey: idempotencyKey,
      body: {
        'mode': mode,
        if (visitId != null) 'visit_id': visitId,
        if (fromTime != null) 'from_time': fromTime,
        if (toTime != null) 'to_time': toTime,
        if (targetSessionId != null) 'target_session_id': targetSessionId,
        if (targetTime != null) 'target_time': targetTime,
        // `shift_minutes` ممنوع مع يوم آخر — الاستدعاء لا يمرّره أصلًا حينها.
        if (shiftMinutes != null) 'shift_minutes': shiftMinutes,
        'confirm': confirm,
        ...confirmations.toBody(),
      },
    );
  }

  /// §8.2 — السبب اختياري منذ 2026-10-06. الفارغ لا يُرسَل أصلًا، ولا
  /// يُرسَل بدله نصّ بديل كـ"-" (يُخزَّن ويُعرض كأن أحدًا كتبه). الموعد
  /// الملغى يفقد رقمه ويبقى موضعه محجوزًا، ولا يُعاد ترقيم أحد (Spec v8).
  Future<void> cancelVisit(int visitId, {String? reason}) {
    final trimmed = reason?.trim() ?? '';
    return _client.post(
      ApiConstants.visitCancelEndpoint(visitId),
      body: {if (trimmed.isNotEmpty) 'cancellation_reason': trimmed},
    );
  }

  /// §8.3 — تصحيح رقم هاتف (واسم الحاضر اختياريًا) أُدخل خطأً على موعد
  /// واحد. لا يمسّ الرقم ولا الترتيب ولا الوقت المتوقع.
  ///
  /// إن طابق الرقم مريضًا آخر يُرفض أولًا بـ
  /// `409 IDENTITY_RELINK_CONFIRMATION_REQUIRED`، ولا يُعاد بـ`confirmRelink`
  /// إلا بقرار صريح من الموظفة بعد رؤية اسم صاحب الرقم.
  Future<QueueVisit> correctIdentity(
    int visitId, {
    required String phone,
    String? attendeeName,
    bool confirmRelink = false,
  }) async {
    final name = attendeeName?.trim() ?? '';
    final data = await _client.post(
      ApiConstants.visitCorrectIdentityEndpoint(visitId),
      body: {
        'phone': phone,
        // غيابه يُبقي الاسم كما هو لدى الخادم.
        if (name.isNotEmpty) 'attendee_name': name,
        if (confirmRelink) 'confirm_relink': true,
      },
    );
    return QueueVisit.fromJson(data['visit'] as Map<String, dynamic>);
  }
}
