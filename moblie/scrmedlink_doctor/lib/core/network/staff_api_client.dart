import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import '../../services/auth_service.dart';
import 'api_exception.dart';

/// عميل HTTP مشترك لكل نداءات واجهة v1 المغلَّفة
/// (`{success, message, data, errors}` — STAFF_API_DOCS.md §2)، يوحّد إرفاق
/// التوكن، فكّ المغلّف، ورمي [ApiException] موحّد لكل حالات الفشل.
///
/// استُخرِج عند نقطة التكرار الثالثة (نفس منطق الترويسات/فكّ المغلّف كان
/// يتكرر حرفيًا بين `ClinicSettingsService` وخدمتين جديدتين — الجدول
/// الأسبوعي والجلسات)، تمامًا كما توقّع تعليق `clinic_settings_service.dart`
/// نفسه. تلك الخدمة **لم تُعدَّل** (تعمل ومُختبَرة فعليًا مع الباكند)؛ العميل
/// هنا يخدم فقط الخدمات الجديدة.
class StaffApiClient {
  StaffApiClient({AuthService? authService})
    : _auth = authService ?? AuthService();

  final AuthService _auth;

  Future<Map<String, String>> _headers({
    bool hasBody = false,
    String? idempotencyKey,
  }) async {
    final token = await _auth.readAccessToken();
    if (token == null || token.isEmpty) {
      throw const ApiException('انتهت الجلسة، يرجى تسجيل الدخول من جديد.');
    }
    return {
      'Accept': 'application/json',
      if (hasBody) 'Content-Type': 'application/json',
      'Authorization': 'Bearer $token',
      if (idempotencyKey != null) 'Idempotency-Key': idempotencyKey,
    };
  }

  Future<Map<String, dynamic>> get(String url) async {
    final response = await _send(
      () async => http.get(Uri.parse(url), headers: await _headers()),
    );
    return _unwrap(response);
  }

  /// `idempotencyKey` مطلوب فعليًا فقط لنداءات إنشاء حجز (STAFF_API_DOCS.md
  /// §2, §7.9) — يُترَك اختياريًا هنا لأن هذا العميل عام لكل نداءات POST.
  Future<Map<String, dynamic>> post(
    String url, {
    Map<String, dynamic>? body,
    String? idempotencyKey,
  }) async {
    final response = await _send(
      () async => http.post(
        Uri.parse(url),
        headers: await _headers(hasBody: true, idempotencyKey: idempotencyKey),
        body: jsonEncode(body ?? const <String, dynamic>{}),
      ),
    );
    return _unwrap(response);
  }

  Future<Map<String, dynamic>> patch(
    String url, {
    required Map<String, dynamic> body,
  }) async {
    final response = await _send(
      () async => http.patch(
        Uri.parse(url),
        headers: await _headers(hasBody: true),
        body: jsonEncode(body),
      ),
    );
    return _unwrap(response);
  }

  Future<Map<String, dynamic>> delete(String url) async {
    final response = await _send(
      () async => http.delete(Uri.parse(url), headers: await _headers()),
    );
    return _unwrap(response);
  }

  Future<http.Response> _send(Future<http.Response> Function() request) async {
    try {
      // بلا مهلة (timeout) — نفس الاتفاق المعتمَد في auth_service.dart:
      // شبكة ضعيفة أو استضافة بطيئة الاستجابة لأول طلب قد تستغرق وقتًا طويلًا.
      return await request();
    } on SocketException {
      throw const ApiException('لا يمكن الاتصال بالخادم، تحقق من الشبكة.');
    } on http.ClientException {
      throw const ApiException('لا يمكن الاتصال بالخادم، تحقق من الشبكة.');
    }
  }

  /// يفكّ المغلّف الموحّد {success, message, data, errors} ويُرجع `data`،
  /// أو يرمي [ApiException] حاملة رسالة/كود/تفاصيل الفشل (حقول لكل حقل عند
  /// 422، أو أرقام السعة عند `OVER_CAPACITY_CONFIRMATION_REQUIRED` §7.9).
  Map<String, dynamic> _unwrap(http.Response response) {
    final envelope = _decodeEnvelope(response.body);

    final isSuccessStatus =
        response.statusCode == 200 || response.statusCode == 201;
    if (isSuccessStatus && envelope['success'] == true) {
      return envelope['data'] as Map<String, dynamic>? ?? <String, dynamic>{};
    }

    if (response.statusCode == 401) {
      throw const ApiException('انتهت الجلسة، يرجى تسجيل الدخول من جديد.');
    }

    final errors = envelope['errors'] as Map<String, dynamic>?;

    final rawDetails = errors?['details'] as Map<String, dynamic>?;
    final fieldErrors = <String, String>{};
    rawDetails?.forEach((field, value) {
      if (value is List && value.isNotEmpty) {
        fieldErrors[field] = value.first.toString();
      } else if (value is String) {
        fieldErrors[field] = value;
      }
    });

    throw ApiException(
      (envelope['message'] as String?) ?? 'حدث خطأ غير متوقع، حاول مجددًا.',
      code: errors?['code'] as String?,
      fieldErrors: fieldErrors.isEmpty ? null : fieldErrors,
      capacityDetails: errors?['capacity'] as Map<String, dynamic>?,
      details: rawDetails,
      postponement: errors?['postponement'] as Map<String, dynamic>?,
      statusCode: response.statusCode,
    );
  }

  /// ردّ غير JSON (صفحة خطأ من الخادم الأمامي مثلًا) يُعامَل كمغلّف فارغ،
  /// فيصل للواجهة كـ[ApiException] عادية لا كاستثناء تحليل يُسقط الشاشة.
  static Map<String, dynamic> _decodeEnvelope(String body) {
    if (body.isEmpty) return <String, dynamic>{};
    try {
      final decoded = jsonDecode(body);
      return decoded is Map<String, dynamic> ? decoded : <String, dynamic>{};
    } on FormatException {
      return <String, dynamic>{};
    }
  }
}
