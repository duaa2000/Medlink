import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../models/staff_notification.dart';
import '../services/notification_service.dart';

/// إشعار جاهز للعرض، من مصدرين مختلفين تمامًا:
/// - **الخادم** (§9.3): سجل دائم يبقى بعد إغلاق التطبيق، وأنواعه أربعة
///   يولّدها الخادم وحده (إلغاء مريض، فتح الاستشارة، عدم بدء الجلسة،
///   اكتمال السعة).
/// - **محلي**: تأكيد لحظي لِما فعلته الموظفة نفسها (إضافة مريض، تأجيل،
///   إلغاء). لا مقابل له على الخادم — لذا يُميَّز بـ[isLocal] ويضيع بإغلاق
///   التطبيق، وهذا متوقَّع لا خلل.
class AppNotification {
  const AppNotification({
    required this.message,
    required this.createdAt,
    this.isLocal = false,
  });

  final String message;
  final DateTime createdAt;
  final bool isLocal;
}

/// يجمع سجل إشعارات الخادم مع التأكيدات المحلية، ويدير مؤشر التنبيه.
///
/// **المؤشر (النقطة الحمراء) محلي بالكامل**: الخادم لا يملك حالة قراءة ولا
/// عدّاد غير مقروء، والتوثيق يمنع عرض أي منهما (§9.3). ما نعرضه هنا هو
/// "وصل جديد منذ آخر مرة فتحتِ فيها القائمة على هذا الجهاز" — معلومة
/// محلية لا تُرسَل للخادم ولا تُقرأ منه.
class NotificationsController extends GetxController {
  NotificationsController({NotificationService? notificationService})
    : _notifications = notificationService ?? NotificationService();

  final NotificationService _notifications;

  final RxList<AppNotification> items = <AppNotification>[].obs;
  final RxBool isLoading = false.obs;
  final RxnString loadError = RxnString();

  /// آخر لحظة فُتحت فيها القائمة على هذا الجهاز.
  final Rxn<DateTime> _lastSeenAt = Rxn<DateTime>();

  /// يقود النقطة الحمراء: هل وصل شيء بعد آخر اطّلاع؟
  bool get hasUnseen {
    if (items.isEmpty) return false;
    final lastSeen = _lastSeenAt.value;
    if (lastSeen == null) return true;
    return items.any((item) => item.createdAt.isAfter(lastSeen));
  }

  /// التأكيدات المحلية تعيش في الذاكرة فقط، فتُدمَج فوق سجل الخادم عند كل
  /// تحديث بدل أن يمحوها.
  final List<AppNotification> _localItems = <AppNotification>[];

  Future<void> load() async {
    isLoading.value = true;
    loadError.value = null;

    try {
      final serverItems = await _notifications.list();
      _merge(serverItems);
    } on ApiException catch (e) {
      loadError.value = e.message;
      // فشل الجلب لا يُخفي التأكيدات المحلية التي رأتها الموظفة بالفعل.
      _merge(const []);
    } finally {
      isLoading.value = false;
    }
  }

  void _merge(List<StaffNotification> serverItems) {
    final merged = <AppNotification>[
      ..._localItems,
      for (final item in serverItems)
        AppNotification(
          message: item.label,
          createdAt: item.occurredAt ?? DateTime.now(),
        ),
    ]..sort((a, b) => b.createdAt.compareTo(a.createdAt));

    items.assignAll(merged);
  }

  /// تُستدعى عند فتح قائمة الإشعارات: تُطفئ النقطة وتُحدّث السجل من الخادم.
  Future<void> markSeenAndRefresh() async {
    _lastSeenAt.value = DateTime.now();
    await load();
  }

  // ===========================================================================
  // تأكيدات محلية لِما تفعله الموظفة
  // ===========================================================================

  void addCustom(String message) {
    final notification = AppNotification(
      message: message,
      createdAt: DateTime.now(),
      isLocal: true,
    );
    _localItems.insert(0, notification);
    items.insert(0, notification);
  }

  void addPatientAddedNotification({
    required String patientName,
    required String dateLabel,
    required String dayLabel,
  }) {
    addCustom(
      'تمت إضافة المريض $patientName، بتاريخ $dateLabel، يوم $dayLabel.',
    );
  }

  /// السبب اختياري (§8.2) — يُذكر فقط إن كُتب.
  void addAppointmentCancelledNotification({
    required String patientName,
    String? reason,
  }) {
    final trimmed = reason?.trim() ?? '';
    addCustom(
      trimmed.isEmpty
          ? 'تم إلغاء موعد $patientName.'
          : 'تم إلغاء موعد $patientName. السبب: $trimmed',
    );
  }
}
