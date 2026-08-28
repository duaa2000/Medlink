import 'package:get/get.dart';

/// إشعار واحد داخل التطبيق (محلي بالكامل حاليًا — لا يوجد API إشعارات
/// حقيقي بعد في الباكند).
class AppNotification {
  const AppNotification({required this.message, required this.createdAt});

  final String message;
  final DateTime createdAt;
}

/// يحمل إشعارات الجلسة الحالية (مثل "تمت إضافة مريض ...") عبر كل شاشات
/// التطبيق. يُسجَّل كـ Controller دائم (permanent) عند بدء التطبيق في
/// main.dart حتى لا يُفقَد عند التنقّل بين الشاشات.
class NotificationsController extends GetxController {
  final RxList<AppNotification> items = <AppNotification>[].obs;

  /// إشعار عام بأي نص جاهز (تستخدمه مثلًا شاشة تأجيل المواعيد).
  void addCustom(String message) {
    items.insert(0, AppNotification(message: message, createdAt: DateTime.now()));
  }

  void addPatientAddedNotification({
    required String patientName,
    required String dateLabel,
    required String dayLabel,
  }) {
    addCustom('تمت إضافة المريض $patientName، بتاريخ $dateLabel، يوم $dayLabel.');
  }
}
