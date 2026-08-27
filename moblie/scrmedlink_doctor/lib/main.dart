import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'controllers/home_controller.dart';
import 'controllers/notifications_controller.dart';
import 'controllers/weekly_schedule_controller.dart';
import 'core/theme/app_theme.dart';
import 'screens/secretary/home_screen.dart';
import 'screens/secretary/login_screen.dart';
import 'services/auth_service.dart';

void main() async {
  WidgetsFlutterBinding.ensureInitialized();

  // دائمة طوال عمر التطبيق (permanent) حتى لا تُفقَد الإشعارات وقائمة
  // انتظار المرضى والجدول الأسبوعي عند التنقّل بين الشاشات.
  Get.put(NotificationsController(), permanent: true);
  Get.put(HomeController(), permanent: true);
  Get.put(WeeklyScheduleController(), permanent: true);

  // إن كان هناك تسجيل دخول محفوظ من مرة سابقة (تم حفظه عند نجاح تسجيل
  // الدخول في AuthService.loginStaff)، نتخطى شاشة تسجيل الدخول ولا نطلبها
  // مرة ثانية.
  final hasSession = await AuthService().hasStoredSession();

  runApp(MedLinkApp(startLoggedIn: hasSession));
}

class MedLinkApp extends StatelessWidget {
  const MedLinkApp({super.key, this.startLoggedIn = false});

  final bool startLoggedIn;

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: GetMaterialApp(
        debugShowCheckedModeBanner: false,
        title: 'MedLink',
        theme: AppTheme.lightTheme,
        home: startLoggedIn ? const HomeScreen() : const LoginScreen(),
      ),
    );
  }
}
