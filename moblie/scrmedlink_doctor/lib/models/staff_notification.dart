/// إشعار واحد من سجل الموظفة على الخادم (STAFF_API_DOCS §9.3).
///
/// **لا يوجد نص محفوظ للإشعار في قاعدة البيانات إطلاقًا**: حمولة FCM
/// المُرسَلة بيانات فقط، و[label] هو النص الوحيد الذي يحمل معنى، مشتقًّا من
/// [purpose] على الخادم.
///
/// **ولا توجد حالة قراءة**: [status] هو حالة *التسليم* (`sent`/`pending`/
/// `failed`) لا "مقروء"، ولا يوجد عدّاد غير مقروء ولا تعليم كمقروء على
/// الخادم — أي مؤشر تنبيه في التطبيق يبقى محليًا على الجهاز وحده.
class StaffNotification {
  const StaffNotification({
    required this.id,
    required this.purpose,
    required this.label,
    required this.status,
    this.visitId,
    this.sentAt,
    this.requestedAt,
  });

  factory StaffNotification.fromJson(Map<String, dynamic> json) {
    return StaffNotification(
      id: json['id'] as int,
      purpose: json['purpose'] as String? ?? '',
      label: json['label'] as String? ?? '',
      status: json['status'] as String? ?? '',
      visitId: json['visit_id'] as int?,
      sentAt: DateTime.tryParse(json['sent_at'] as String? ?? ''),
      requestedAt: DateTime.tryParse(json['requested_at'] as String? ?? ''),
    );
  }

  final int id;
  final String purpose;
  final String label;
  final String status;
  final int? visitId;

  /// `null` ما دامت الحالة `pending` أو `failed` — يُعرض [requestedAt] حينها.
  final DateTime? sentAt;
  final DateTime? requestedAt;

  DateTime? get occurredAt => sentAt ?? requestedAt;
}
