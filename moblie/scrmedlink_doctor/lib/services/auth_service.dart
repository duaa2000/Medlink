import 'dart:async';
import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:http/http.dart' as http;

import '../core/constants/api_constants.dart';

/// استثناء مخصص لفشل تسجيل الدخول، يحمل رسالة عربية جاهزة للعرض مباشرة
/// للمستخدم دون تسريب أي تفاصيل تقنية حساسة (متوافق مع رسالة الباكند
/// الموحّدة أمنيًا لعدم كشف سبب الفشل الدقيق).
class AuthException implements Exception {
  const AuthException(this.message);

  final String message;

  @override
  String toString() => message;
}

/// بيانات موظف العيادة كما تُعيدها استجابة تسجيل الدخول (كائن `staff`).
class StaffInfo {
  const StaffInfo({
    required this.id,
    required this.clinicId,
    required this.doctorId,
    required this.role,
    required this.fullName,
    required this.phone,
    required this.status,
    required this.isActive,
  });

  factory StaffInfo.fromJson(Map<String, dynamic> json) {
    return StaffInfo(
      id: json['id'] as int,
      clinicId: json['clinic_id'] as int,
      doctorId: json['doctor_id'] as int,
      role: json['role'] as String,
      fullName: json['full_name'] as String,
      phone: json['phone'] as String,
      status: json['status'] as String,
      isActive: json['is_active'] as bool,
    );
  }

  final int id;
  final int clinicId;
  final int doctorId;
  final String role;
  final String fullName;
  final String phone;
  final String status;
  final bool isActive;
}

/// نتيجة تسجيل دخول ناجح: التوكنات + بيانات الموظف.
class StaffLoginResult {
  const StaffLoginResult({
    required this.accessToken,
    required this.refreshToken,
    required this.staff,
  });

  final String accessToken;
  final String refreshToken;
  final StaffInfo staff;
}

/// خدمة المصادقة لموظفي العيادة (سكرتيرة/طبيب).
///
/// تتصل بالـ API الحقيقي الموصوف في docs/API_staff_clinic_login_DOCS
/// (POST /api/staff/auth/login). لا تُعالج هنا تجديد التوكن التلقائي
/// (refresh) ولا /api/staff/me — هذه تُبنى عند إضافة أول شاشة محمية
/// تحتاجها؛ خارج نطاق شاشة تسجيل الدخول وحدها.
class AuthService {
  AuthService({FlutterSecureStorage? secureStorage})
      : _secureStorage = secureStorage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _secureStorage;

  static const _accessTokenKey = 'staff_access_token';
  static const _refreshTokenKey = 'staff_refresh_token';

  Future<StaffLoginResult> loginStaff({
    required String phone,
    required String password,
  }) async {
    final response = await http.post(
      Uri.parse(ApiConstants.staffLoginEndpoint),
      headers: const {'Content-Type': 'application/json'},
      body: jsonEncode({'phone': phone, 'password': password}),
    );

    final Map<String, dynamic> body = response.body.isNotEmpty
        ? jsonDecode(response.body) as Map<String, dynamic>
        : <String, dynamic>{};

    switch (response.statusCode) {
      case 200:
        final accessToken = body['access_token'] as String;
        final refreshToken = body['refresh_token'] as String;
        final staff = StaffInfo.fromJson(
          body['staff'] as Map<String, dynamic>,
        );

        await _secureStorage.write(key: _accessTokenKey, value: accessToken);
        await _secureStorage.write(
          key: _refreshTokenKey,
          value: refreshToken,
        );

        return StaffLoginResult(
          accessToken: accessToken,
          refreshToken: refreshToken,
          staff: staff,
        );

      case 422:
        throw AuthException(
          (body['message'] as String?) ?? 'بيانات الدخول غير صحيحة.',
        );

      case 429:
        throw const AuthException(
          'تم تجاوز عدد المحاولات المسموح، حاول لاحقًا.',
        );

      default:
        throw const AuthException('حدث خطأ غير متوقع، حاول مجددًا.');
    }
  }

  Future<void> clearStoredTokens() async {
    await _secureStorage.delete(key: _accessTokenKey);
    await _secureStorage.delete(key: _refreshTokenKey);
  }

  /// هل يوجد تسجيل دخول محفوظ من مرة سابقة؟ تُستخدم عند بدء تشغيل التطبيق
  /// لتخطي شاشة تسجيل الدخول إن كان الموظف قد سجّل دخوله بنجاح سابقًا.
  Future<bool> hasStoredSession() async {
    final token = await _secureStorage.read(key: _accessTokenKey);
    return token != null && token.isNotEmpty;
  }
}
