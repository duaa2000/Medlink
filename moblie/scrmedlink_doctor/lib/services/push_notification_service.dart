import 'dart:io';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';

import '../core/constants/api_constants.dart';
import '../core/network/staff_api_client.dart';

/// معالج رسائل الخلفية — يجب أن يكون دالة عليا (top-level) مُعلَّمة بـ
/// `@pragma('vm:entry-point')` لأن Flutter يشغّلها في isolate منفصل.
///
/// لا شيء يُفعل هنا عمدًا: رسائل الخلفية من نوع notification يعرضها نظام
/// أندرويد بنفسه، والحمولة تُقرأ عند فتح التطبيق (نفس نمط تطبيق المريض
/// moblie/scrmedlink/lib/services/push_notification_service.dart).
@pragma('vm:entry-point')
Future<void> staffFirebaseMessagingBackgroundHandler(
  RemoteMessage message,
) async {
  await Firebase.initializeApp();
}

/// استقبال إشعارات FCM وتسجيل توكن الجهاز لدى الباكند
/// (docs/mobile/STAFF_APP_PUSH_NOTIFICATIONS.md).
///
/// الخادم يرسل رسائل **data-only**: معرّفات ونوع فقط، بلا نص جاهز. صياغة
/// النص العربي مسؤولية التطبيق وحدها، في [_bodyFor].
class PushNotificationService {
  factory PushNotificationService({StaffApiClient? apiClient}) {
    return PushNotificationService._(apiClient ?? StaffApiClient());
  }

  PushNotificationService._(this._apiClient);

  static final PushNotificationService instance = PushNotificationService();

  final StaffApiClient _apiClient;
  final FlutterLocalNotificationsPlugin _local =
      FlutterLocalNotificationsPlugin();

  static const _channelId = 'medlink_staff_default';

  /// تُستدعى من `main()` قبل `runApp` — تهيئة السماعات فقط، بلا شبكة ولا
  /// تسجيل توكن (ذاك في [registerDevice]، بعد تسجيل الدخول حصرًا).
  Future<void> init() async {
    await Firebase.initializeApp();
    FirebaseMessaging.onBackgroundMessage(
      staffFirebaseMessagingBackgroundHandler,
    );

    const androidChannel = AndroidNotificationChannel(
      _channelId,
      'إشعارات MedLink للطاقم',
      description:
          'إلغاء مريض لموعده، تجاوز مدة المعاينة، عدم بدء الجلسة، اكتمال '
          'السعة، وتأجيل المواعيد.',
      importance: Importance.high,
    );

    await _local.initialize(
      const InitializationSettings(
        android: AndroidInitializationSettings('@mipmap/ic_launcher'),
        iOS: DarwinInitializationSettings(),
      ),
      // الضغط على إشعار عُرض أثناء فتح التطبيق — لا يوجد شيء يحتاج
      // التنقّل إليه حاليًا (لا شاشة "طابور مريض بعينه" في تطبيق الطاقم
      // كما في تطبيق المريض)، فيُكتفى بأن يفتح التطبيق نفسه (السلوك
      // الافتراضي لمجرد الضغط على أي إشعار في أندرويد).
      onDidReceiveNotificationResponse: (_) {},
    );

    await _local
        .resolvePlatformSpecificImplementation<
          AndroidFlutterLocalNotificationsPlugin
        >()
        ?.createNotificationChannel(androidChannel);

    // رسائل الواجهة الأمامية لا يعرضها FCM تلقائيًا — نعرضها بأنفسنا.
    FirebaseMessaging.onMessage.listen(_showLocal);
  }

  /// تُستدعى **بعد تسجيل الدخول فقط**: التسجيل يحتاج توكن مصادقة صالحًا،
  /// وتوكن الجهاز يجب أن يُربط بالموظفة/العيادة الصحيحة.
  ///
  /// آمنة للاستدعاء في كل إقلاع بعد جلسة محفوظة: الباكند يعمل upsert على
  /// التوكن (§3.5). رفض الإذن ليس خطأً — لا يُسجَّل توكن فقط.
  Future<void> registerDevice() async {
    final messaging = FirebaseMessaging.instance;

    final settings = await messaging.requestPermission();
    if (settings.authorizationStatus == AuthorizationStatus.denied) return;

    final token = await messaging.getToken();
    if (token != null) await _sendToken(token);

    // تدوير التوكن يحدث بلا تدخّل المستخدم (إعادة تثبيت، مسح البيانات).
    messaging.onTokenRefresh.listen(_sendToken);
  }

  Future<void> _sendToken(String token) async {
    try {
      await _apiClient.post(
        ApiConstants.staffDeviceTokensEndpoint,
        body: {'token': token, 'platform': _platform},
      );
    } catch (e) {
      // فشل تسجيل توكن الإشعارات لا يجب أن يعطّل أي مسار آخر في
      // التطبيق (تسجيل الدخول نجح فعلًا قبل هذا الاستدعاء).
      if (kDebugMode) debugPrint('تعذّر تسجيل جهاز الإشعارات: $e');
    }
  }

  String get _platform {
    if (Platform.isAndroid) return 'android';
    if (Platform.isIOS) return 'ios';
    return 'web';
  }

  Future<void> _showLocal(RemoteMessage message) async {
    final body = _bodyFor(message.data);
    if (body == null) return;

    await _local.show(
      message.hashCode,
      'MedLink',
      body,
      const NotificationDetails(
        android: AndroidNotificationDetails(
          _channelId,
          'إشعارات MedLink للطاقم',
          importance: Importance.high,
          priority: Priority.high,
        ),
        iOS: DarwinNotificationDetails(),
      ),
    );
  }

  /// النص العربي لكل نوع في الأنواع الخمسة الخاصة بالطاقم
  /// (docs/mobile/STAFF_APP_PUSH_NOTIFICATIONS.md §2, §3.6). نوع غير
  /// معروف يُتجاهل بدل عرض نص مبهم.
  static String? _bodyFor(Map<String, dynamic> data) {
    return switch (data['type']) {
      'staff_consultation_open' => 'معاينة لم يتم إنهاؤها بعد.',
      'staff_session_not_started' => 'الجلسة لم تبدأ بعد رغم تجاوز الوقت المحدد.',
      'staff_patient_cancelled' => 'ألغى مريض موعده.',
      'staff_capacity_reached' => 'اكتملت السعة المخططة لهذه الجلسة.',
      'staff_postponement' => 'تم تأجيل موعد أحد المرضى.',
      _ => null,
    };
  }
}
