import '../core/constants/api_constants.dart';
import '../core/network/staff_api_client.dart';
import '../models/staff_notification.dart';

/// سجل إشعارات الموظفة (`GET /api/v1/staff/notifications`، §9.3).
///
/// للقراءة فقط: لا يوجد تعليم كمقروء ولا حذف — الخادم لا يملك حالة قراءة
/// أصلًا، وأي endpoint لذلك غير موجود.
class NotificationService {
  NotificationService({StaffApiClient? client})
    : _client = client ?? StaffApiClient();

  final StaffApiClient _client;

  Future<List<StaffNotification>> list({int perPage = 20}) async {
    final data = await _client.get(
      '${ApiConstants.staffNotificationsEndpoint}?per_page=$perPage',
    );
    final items = data['items'] as List<dynamic>? ?? const [];
    return items
        .map(
          (item) => StaffNotification.fromJson(item as Map<String, dynamic>),
        )
        .toList();
  }
}
