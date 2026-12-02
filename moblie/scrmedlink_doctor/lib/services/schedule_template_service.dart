import '../core/constants/api_constants.dart';
import '../core/network/staff_api_client.dart';
import '../models/schedule_template.dart';

/// الجدول الأسبوعي (`/api/v1/staff/schedule-templates`، STAFF_API_DOCS §6).
///
/// لا يحمل أي طلب هنا `clinic_id` — فهو `prohibited` (§6.2)، والخادم يشتق
/// العيادة من التوكن وحده.
class ScheduleTemplateService {
  ScheduleTemplateService({StaffApiClient? client})
    : _client = client ?? StaffApiClient();

  final StaffApiClient _client;

  Future<List<ScheduleTemplate>> list() async {
    final data = await _client.get(ApiConstants.scheduleTemplatesEndpoint);
    final items = data['items'] as List<dynamic>? ?? const [];
    return items
        .map((item) => ScheduleTemplate.fromJson(item as Map<String, dynamic>))
        .toList();
  }

  /// `max_patients` يُرسَل دائمًا: حذف المفتاح يُطبّق الافتراضي 60، وإرسال
  /// `null` صراحةً خطأ تحقق — فالسعة إلزامية بلا حالة "غير محدودة" (§6.2).
  Future<ScheduleTemplate> create({
    required String dayOfWeek,
    required String startTime,
    required String endTime,
    required int maxPatients,
    int? advanceBookingQuota,
  }) async {
    final data = await _client.post(
      ApiConstants.scheduleTemplatesEndpoint,
      body: _body(
        dayOfWeek: dayOfWeek,
        startTime: startTime,
        endTime: endTime,
        maxPatients: maxPatients,
        advanceBookingQuota: advanceBookingQuota,
      ),
    );
    return ScheduleTemplate.fromJson(data);
  }

  /// `PATCH` يُعيد شكلاً مختلفًا عن `POST`/`GET`: القالب متداخل تحت
  /// `data.template`، بجانب `data.schedule_template_cascade` — لأن التعديل
  /// قد ينسحب تلقائيًا على جلسات مستقبلية مولَّدة سلفًا من نفس القالب
  /// (STAFF_API_DOCS §6.2). قراءة `data` مباشرة كقالب (كما في `create`)
  /// تفشل هنا بصمت.
  Future<ScheduleTemplateUpdateResult> update(
    int templateId, {
    required String dayOfWeek,
    required String startTime,
    required String endTime,
    required int maxPatients,
    int? advanceBookingQuota,
  }) async {
    final data = await _client.patch(
      ApiConstants.scheduleTemplateEndpoint(templateId),
      body: _body(
        dayOfWeek: dayOfWeek,
        startTime: startTime,
        endTime: endTime,
        maxPatients: maxPatients,
        advanceBookingQuota: advanceBookingQuota,
      ),
    );
    final cascadeJson =
        data['schedule_template_cascade'] as Map<String, dynamic>?;
    return ScheduleTemplateUpdateResult(
      template: ScheduleTemplate.fromJson(
        data['template'] as Map<String, dynamic>,
      ),
      cascade: cascadeJson == null
          ? null
          : ScheduleTemplateCascadeSummary.fromJson(cascadeJson),
    );
  }

  /// حذف ناعم — الجلسات المولَّدة سابقًا من هذا القالب تحتفظ بسعتها
  /// الملتقَطة، فلا يتأثر يوم محجوز أو قيد التشغيل (§6.2).
  Future<void> delete(int templateId) async {
    await _client.delete(ApiConstants.scheduleTemplateEndpoint(templateId));
  }

  Map<String, dynamic> _body({
    required String dayOfWeek,
    required String startTime,
    required String endTime,
    required int maxPatients,
    int? advanceBookingQuota,
  }) {
    return <String, dynamic>{
      'day_of_week': dayOfWeek,
      'start_time': startTime,
      'end_time': endTime,
      'max_patients': maxPatients,
      'advance_booking_quota': advanceBookingQuota,
    };
  }
}
