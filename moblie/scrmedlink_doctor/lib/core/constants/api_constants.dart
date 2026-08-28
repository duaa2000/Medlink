/// إعدادات الاتصال بالباكند (Laravel).
///
/// ملاحظة مهمة حسب بيئة التشغيل (راجع docs/SETUP.md):
/// - محاكي Android (Android Emulator): استخدم http://10.0.2.2:8000
///   (فـ "localhost" داخل المحاكي يشير إلى المحاكي نفسه لا الجهاز المضيف).
/// - جهاز فعلي على نفس شبكة الـ Wi-Fi: استخدم عنوان IP المحلي للجهاز
///   المضيف (مثل http://192.168.x.x:8000).
/// - متصفح Chrome (flutter run -d chrome) أو iOS Simulator: يعمل
///   "localhost" مباشرة بلا تعديل.
///
/// بشاشة واحدة (تسجيل الدخول) لا حاجة لأكثر من قيمة واحدة تُبدَّل يدويًا
/// حسب بيئة التجربة الحالية.
class ApiConstants {
  ApiConstants._();

  static const String baseUrl = 'http://192.168.1.244:8000';

  static const String staffLoginEndpoint = '$baseUrl/api/staff/auth/login';
}
