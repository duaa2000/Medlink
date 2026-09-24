import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import '../core/constants/api_constants.dart';
import '../core/network/api_exception.dart';
import '../core/network/staff_api_client.dart';
import 'auth_service.dart';

/// حدث واحد من قناة الطاقم الحيّة (STAFF_SSE_DOCS §7).
///
/// الحقل `event` داخل الـJSON هو المرجع لتحديد النوع، لا سطر `event:` في
/// إطار SSE (§7).
class StaffEvent {
  const StaffEvent({required this.type, required this.data});

  final String type;
  final Map<String, dynamic> data;

  int? get sessionId => data['session_id'] as int?;
}

/// قناة التحديث الحيّ لطابور العيادة عبر Server-Sent Events.
///
/// **لماذا تذكرة بدل التوكن:** بثّ SSE لا يحمل ترويسات، ووضع توكن طويل
/// العمر في المسار يُسرّبه إلى السجلات والوسطاء. فيُبادَل التوكن بتذكرة
/// عشوائية صالحة 60 ثانية **ولمرة واحدة** تُستهلَك عند أول اتصال (§4).
///
/// **الاتصال ينتهي دومًا:** الخادم يغلق البثّ بعد ~120 ثانية مهما كان
/// النشاط، وهذا سلوك متوقَّع لا خطأ — فيُعاد الاتصال بتذكرة **جديدة**، إذ
/// لا تصلح تذكرة سابقة أبدًا (§9).
///
/// **الأحداث تلميح للتحديث لا مصدر حقيقة** (§8): لا يُحسب منها ترتيب ولا
/// سعة ولا وقت متوقَّع؛ تُستخدم فقط لتقرير *متى* نُعيد القراءة من REST.
class StaffEventsService {
  StaffEventsService({StaffApiClient? client, AuthService? authService})
    : _client = client ?? StaffApiClient(),
      _auth = authService ?? AuthService();

  final StaffApiClient _client;
  final AuthService _auth;

  http.Client? _httpClient;
  StreamSubscription<String>? _subscription;
  Timer? _reconnectTimer;
  bool _stopped = true;

  bool get isConnected => _subscription != null;

  /// يفتح القناة ويُبقيها مفتوحة: عند كل إغلاق (انتهاء العمر الأقصى، سقوط
  /// الشبكة، تذكرة مرفوضة) يُعاد الاتصال تلقائيًا بتذكرة جديدة.
  Future<void> connect({
    required void Function(StaffEvent event) onEvent,
    void Function(Object error)? onError,
  }) async {
    _stopped = false;
    await _openStream(onEvent: onEvent, onError: onError);
  }

  Future<void> _openStream({
    required void Function(StaffEvent event) onEvent,
    void Function(Object error)? onError,
  }) async {
    if (_stopped) return;

    try {
      final ticket = await _mintTicket();
      final request = http.Request(
        'GET',
        Uri.parse(ApiConstants.eventsStreamEndpoint(ticket)),
      );
      request.headers['Accept'] = 'text/event-stream';

      final client = http.Client();
      _httpClient = client;
      final response = await client.send(request);

      if (response.statusCode != 200) {
        throw const ApiException('تعذّر فتح قناة التحديث الحيّ.');
      }

      _subscription =
          response.stream
              .transform(utf8.decoder)
              .transform(const LineSplitter())
              .listen(
                (line) => _handleLine(line, onEvent),
                onDone: () => _scheduleReconnect(onEvent: onEvent, onError: onError),
                onError: (Object error) {
                  onError?.call(error);
                  _scheduleReconnect(onEvent: onEvent, onError: onError);
                },
                cancelOnError: true,
              );
    } on ApiException catch (e) {
      onError?.call(e);
      _scheduleReconnect(onEvent: onEvent, onError: onError);
    } on SocketException catch (e) {
      onError?.call(e);
      _scheduleReconnect(onEvent: onEvent, onError: onError);
    } on http.ClientException catch (e) {
      onError?.call(e);
      _scheduleReconnect(onEvent: onEvent, onError: onError);
    }
  }

  Future<String> _mintTicket() async {
    final token = await _auth.readAccessToken();
    if (token == null || token.isEmpty) {
      throw const ApiException('انتهت الجلسة، يرجى تسجيل الدخول من جديد.');
    }

    final data = await _client.post(ApiConstants.eventsTicketEndpoint);
    final ticket = data['ticket'] as String?;
    if (ticket == null || ticket.isEmpty) {
      throw const ApiException('تعذّر الحصول على تذكرة التحديث الحيّ.');
    }
    return ticket;
  }

  /// إطار SSE: أسطر `data:` تحمل JSON، وأسطر تبدأ بـ`:` نبضات إبقاء
  /// الاتصال (`: hb` كل ~15 ثانية) تُتجاهَل تمامًا (§9).
  void _handleLine(String line, void Function(StaffEvent) onEvent) {
    if (!line.startsWith('data:')) return;

    final payload = line.substring(5).trim();
    if (payload.isEmpty) return;

    try {
      final decoded = jsonDecode(payload) as Map<String, dynamic>;
      final type = decoded['event'] as String?;
      if (type == null) return;
      onEvent(StaffEvent(type: type, data: decoded));
    } on FormatException {
      // إطار غير مكتمل أو غير متوقَّع لا يُسقِط القناة — التحديث الدوري
      // عبر REST يغطّي أي حدث ضائع (§8، لا ضمان تسليم).
    }
  }

  void _scheduleReconnect({
    required void Function(StaffEvent event) onEvent,
    void Function(Object error)? onError,
  }) {
    _closeStream();
    if (_stopped) return;

    // مهلة قصيرة تمنع دورة إعادة اتصال محمومة عند انقطاع مستمر.
    _reconnectTimer?.cancel();
    _reconnectTimer = Timer(const Duration(seconds: 2), () {
      _openStream(onEvent: onEvent, onError: onError);
    });
  }

  void _closeStream() {
    _subscription?.cancel();
    _subscription = null;
    _httpClient?.close();
    _httpClient = null;
  }

  void disconnect() {
    _stopped = true;
    _reconnectTimer?.cancel();
    _reconnectTimer = null;
    _closeStream();
  }
}
