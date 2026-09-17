import 'dart:convert';
import 'dart:io';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';

import '../core/constants/api_constants.dart';
import '../core/network/api_client.dart';
import '../core/network/api_result.dart';
import '../core/storage/secure_token_storage.dart';
import '../screens/patient/home/patient_home_screen.dart';
import '../screens/patient/queue/queue_tracking_screen.dart';

/// معالج رسائل الخلفية — يجب أن يكون دالة عليا (top-level) مُعلَّمة بـ
/// `@pragma('vm:entry-point')` لأن Flutter يشغّلها في isolate منفصل.
///
/// لا شيء يُفعل هنا عمدًا: رسائل الخلفية من نوع notification يعرضها نظام
/// أندرويد بنفسه، والحمولة تُقرأ عند فتح التطبيق.
@pragma('vm:entry-point')
Future<void> firebaseMessagingBackgroundHandler(RemoteMessage message) async {
  await Firebase.initializeApp();
}

/// استقبال إشعارات FCM وتسجيل توكن الجهاز لدى الباكند
/// (docs/NOTIFICATION_SYSTEM_PLAN.md §3.5 و§5.1).
///
/// الخادم يرسل رسائل **data-only**: معرّفات ونوع فقط، بلا نص جاهز. لذلك
/// صياغة النص العربي مسؤولية التطبيق، وهي في [_bodyFor] وحدها.
class PushNotificationService {
  factory PushNotificationService({ApiClient? apiClient}) {
    return PushNotificationService._(
      apiClient ?? ApiClient(tokenStorage: SecureTokenStorage()),
    );
  }

  PushNotificationService._(this._apiClient);

  static final PushNotificationService instance = PushNotificationService();

  /// مفتاح التنقّل العام — الضغط على إشعار يصل خارج أي `BuildContext`،
  /// فلا سبيل للانتقال إلى شاشة إلا عبر مفتاح مركّب على MaterialApp.
  static final GlobalKey<NavigatorState> navigatorKey =
      GlobalKey<NavigatorState>();

  final ApiClient _apiClient;
  final FlutterLocalNotificationsPlugin _local = FlutterLocalNotificationsPlugin();

  /// تُستدعى من `main()` قبل `runApp` — تهيئة السماعات فقط، بلا شبكة.
  Future<void> init() async {
    await Firebase.initializeApp();
    FirebaseMessaging.onBackgroundMessage(firebaseMessagingBackgroundHandler);

    const androidChannel = AndroidNotificationChannel(
      'medlink_default',
      'إشعارات MedLink',
      description: 'تأكيد الحجز، التذكير بالموعد، تغيّر وقت الدور، والإلغاء.',
      importance: Importance.high,
    );

    await _local.initialize(
      const InitializationSettings(
        android: AndroidInitializationSettings('@mipmap/ic_launcher'),
        iOS: DarwinInitializationSettings(),
      ),
      // الضغط على إشعار عُرض أثناء فتح التطبيق: الحمولة مخزّنة في payload
      // لأن flutter_local_notifications لا يحمل RemoteMessage.
      onDidReceiveNotificationResponse: (response) {
        final payload = response.payload;
        if (payload == null || payload.isEmpty) return;
        _openFor(Map<String, dynamic>.from(jsonDecode(payload) as Map));
      },
    );

    await _local
        .resolvePlatformSpecificImplementation<
            AndroidFlutterLocalNotificationsPlugin>()
        ?.createNotificationChannel(androidChannel);

    // رسائل الواجهة الأمامية لا يعرضها FCM تلقائيًا — نعرضها بأنفسنا (§5.1).
    FirebaseMessaging.onMessage.listen(_showLocal);

    // الضغط على إشعار والتطبيق في الخلفية.
    FirebaseMessaging.onMessageOpenedApp.listen((m) => _openFor(m.data));

    // الضغط على إشعار والتطبيق مغلق تمامًا: الرسالة التي أطلقت التشغيل
    // تُقرأ مرة واحدة هنا. التأجيل إلى ما بعد أول إطار ضروري لأن Navigator
    // لا يكون جاهزًا أثناء init.
    final initial = await FirebaseMessaging.instance.getInitialMessage();
    if (initial != null) {
      WidgetsBinding.instance.addPostFrameCallback(
        (_) => _openFor(initial.data),
      );
    }
  }

  /// تُستدعى **بعد تسجيل الدخول فقط**: التسجيل يحتاج توكن مصادقة صالحًا،
  /// وتوكن الجهاز يجب أن يُربط بالمريض الصحيح.
  ///
  /// آمنة للاستدعاء في كل إقلاع: الباكند يعمل upsert على التوكن.
  Future<void> registerDevice() async {
    final messaging = FirebaseMessaging.instance;

    final settings = await messaging.requestPermission();
    if (settings.authorizationStatus == AuthorizationStatus.denied) {
      // المريض رفض الإذن — لا يُسجَّل توكن، ولا يُعتبر هذا خطأ.
      return;
    }

    final token = await messaging.getToken();
    if (token != null) await _sendToken(token);

    // تدوير التوكن يحدث بلا تدخّل المستخدم (إعادة تثبيت، مسح البيانات).
    messaging.onTokenRefresh.listen(_sendToken);
  }

  Future<void> _sendToken(String token) async {
    final result = await _apiClient.postEnveloped(
      ApiConstants.patientDeviceTokens,
      body: {'token': token, 'platform': _platform},
    );

    if (result is ApiError && kDebugMode) {
      // لا يُطبع التوكن نفسه في أي حال.
      debugPrint('تعذّر تسجيل جهاز الإشعارات.');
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
          'medlink_default',
          'إشعارات MedLink',
          importance: Importance.high,
          priority: Priority.high,
        ),
        iOS: DarwinNotificationDetails(),
      ),
      payload: jsonEncode(message.data),
    );
  }

  /// الانتقال إلى الشاشة التي يخصّها الإشعار (§5.1).
  ///
  /// نوع لا يحمل `visit_id` صالحًا، أو إلغاء (لا معنى لفتح شاشة تتبّع دور
  /// لموعد ملغى)، يفتح الشاشة الرئيسية بدل شاشة خاطئة.
  void _openFor(Map<String, dynamic> data) {
    final navigator = navigatorKey.currentState;
    if (navigator == null) return;

    final type = data['type'];
    final visitId = int.tryParse('${data['visit_id'] ?? ''}');

    final bool tracksQueue = visitId != null &&
        const {
          'booking_confirmation',
          'appointment_reminder',
          'appointment_reminder_24h',
          'delay_notice',
        }.contains(type);

    navigator.push(
      MaterialPageRoute(
        builder: (_) => tracksQueue
            ? QueueTrackingScreen(appointmentId: visitId)
            : const PatientHomeScreen(),
      ),
    );
  }

  /// هل يسمح نظام التشغيل بعرض الإشعارات؟ يُقرأ من حالة الإذن الحالية بلا
  /// إظهار أي نافذة طلب (§5.3 — الخادم لا يستطيع كشف ذلك إطلاقًا).
  Future<bool> notificationsEnabled() async {
    final settings = await FirebaseMessaging.instance.getNotificationSettings();
    return settings.authorizationStatus == AuthorizationStatus.authorized ||
        settings.authorizationStatus == AuthorizationStatus.provisional;
  }

  /// النص العربي لكل نوع في `App\Enums\NotificationType` الذي يخص المريض.
  /// نوع غير معروف يُتجاهل بدل عرض نص مبهم.
  static String? _bodyFor(Map<String, dynamic> data) {
    return switch (data['type']) {
      'booking_confirmation' => 'تم تأكيد حجز موعدك.',
      'appointment_reminder' => 'تذكير: موعدك بعد ساعتين.',
      'appointment_reminder_24h' => 'تذكير: موعدك غدًا.',
      'delay_notice' => _delayBody(data['delay_minutes']),
      'emergency_notice' => 'طرأ تغيير عاجل على جلسة موعدك، يرجى فتح التطبيق.',
      'cancellation' => 'تم إلغاء موعدك.',
      _ => null,
    };
  }

  static String _delayBody(Object? minutes) {
    final value = int.tryParse('${minutes ?? ''}');
    return value == null
        ? 'تأخّر موعد دورك، يرجى مراجعة الوقت المتوقّع في التطبيق.'
        : 'تأخّر دورك $value دقيقة، راجع الوقت المتوقّع الجديد.';
  }
}
