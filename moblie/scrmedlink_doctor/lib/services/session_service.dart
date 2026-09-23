import '../core/constants/api_constants.dart';
import '../core/network/api_exception.dart';
import '../core/network/staff_api_client.dart';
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

  /// تسجيل موعد داخل جلسة `sessionId` (§7.9). `confirmOverCapacity` يبقى
  /// `false` في المحاولة الأولى دومًا — لا يُعاد الإرسال بـ`true` إلا بتأكيد
  /// صريح من الموظف بعد رؤية الأرقام في `ApiException.capacityDetails`
  /// (الرمز `OVER_CAPACITY_CONFIRMATION_REQUIRED`، §7.9).
  Future<Map<String, dynamic>> addVisit(
    int sessionId, {
    required String phone,
    required String attendeeName,
    String? requestedTime,
    bool confirmOverCapacity = false,
    required String idempotencyKey,
  }) {
    return _client.post(
      ApiConstants.sessionVisitsEndpoint(sessionId),
      idempotencyKey: idempotencyKey,
      body: {
        'phone': phone,
        'attendee_name': attendeeName,
        if (requestedTime != null) 'requested_time': requestedTime,
        'confirm_over_capacity': confirmOverCapacity,
      },
    );
  }

  /// طابور الجلسة (§7.3). يصل مرتَّبًا بـ`internal_queue_number` تصاعديًا،
  /// ولا يُعاد فرزه هنا ولا في الواجهة.
  Future<SessionQueue> visits(int sessionId) async {
    final data = await _client.get(
      ApiConstants.sessionVisitsEndpoint(sessionId),
    );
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
  Future<void> updateVisitStatus(int visitId, String status) =>
      _client.patch(
        ApiConstants.visitStatusEndpoint(visitId),
        body: {'status': status},
      );

  /// §8.1a — جعل هذا الموعد المريض الحالي، في الدور أو خارجه.
  ///
  /// إن كان هناك مريض قيد المعاينة يُرفض الطلب بـ
  /// `409 CURRENT_PATIENT_EXISTS` حاملًا اسمي المريضين، ولا يُعاد الإرسال
  /// بـ`confirmEndCurrent: true` إلا بتأكيد صريح — فهو يُنهي معاينة الأول.
  Future<void> examineNow(int visitId, {bool confirmEndCurrent = false}) =>
      _client.post(
        ApiConstants.visitExamineNowEndpoint(visitId),
        body: {'confirm_end_current': confirmEndCurrent},
      );

  /// §8.2 — السبب مطلوب (`required|string|max:255`) للإلغاء من الطاقم.
  /// الموعد الملغى يحتفظ برقمه، ولا يُعاد ترقيم أحد.
  Future<void> cancelVisit(int visitId, String reason) => _client.post(
    ApiConstants.visitCancelEndpoint(visitId),
    body: {'cancellation_reason': reason},
  );
}
