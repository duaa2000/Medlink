import 'package:flutter/material.dart';
import 'core/theme/app_theme.dart';
import 'services/push_notification_service.dart';
import 'screens/patient/splash/splash_screen.dart';

void main() async {
  WidgetsFlutterBinding.ensureInitialized();

  // تهيئة Firebase وسمّاعات الرسائل فقط. تسجيل توكن الجهاز لا يحدث هنا:
  // فهو يحتاج جلسة مصادَقة، ويُستدعى بعد نجاح تسجيل الدخول عبر
  // PushNotificationService.instance.registerDevice().
  await PushNotificationService.instance.init();

  runApp(const MedLinkApp());
}

class MedLinkApp extends StatelessWidget {
  const MedLinkApp({super.key});

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      // يحتاجه PushNotificationService للانتقال عند الضغط على إشعار — الضغط
      // يصل خارج أي BuildContext.
      navigatorKey: PushNotificationService.navigatorKey,
      debugShowCheckedModeBanner: false,
      title: 'MedLink',
      theme: AppTheme.lightTheme,
      home: const SplashScreen(),
    );
  }
}