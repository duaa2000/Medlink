import '../core/constants/api_constants.dart';
import '../core/network/api_exception.dart';
import '../core/network/staff_api_client.dart';
import '../models/clinic_session.dart';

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
}
