import '../core/constants/api_constants.dart';
import '../core/network/staff_api_client.dart';
import '../models/schedule_template.dart';

/// الجدول الأسبوعي (`GET /api/v1/staff/schedule-templates`، STAFF_API_DOCS
/// §6.1). قراءة فقط في هذه المرحلة — الإنشاء/التعديل/الحذف (§6.2) يبقى
/// محليًا في شاشة setting2 حتى تُربط في مرحلة منفصلة لاحقة.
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
}
