import 'dart:async';
import 'dart:convert';
import 'dart:io';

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
  static const _clinicIdKey = 'staff_clinic_id';

  Future<StaffLoginResult> loginStaff({
    required String phone,
    required String password,
  }) async {
    try {
      // بلا أي مهلة (timeout): بعض الشبكات (بيانات خلوية ضعيفة، أو استضافة
      // مشتركة بطيئة الاستجابة لأول طلب) قد تستغرق وقتًا طويلًا قبل الرد،
      // وأي مهلة قصيرة تقطع الاتصال قبل وصول الاستجابة فيظهر خطأ زائف حتى
      // لو نجح الطلب فعليًا على الخادم. الطلب ينتظر الاستجابة الحقيقية
      // مهما طال وقتها.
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
          // يُحفَظ فور تسجيل الدخول حتى لا تحتاج كل شاشة تستعمل عيادتها
          // (كالإعدادات) نداء GET /me إضافيًا لمجرّد معرفة المعرّف.
          await _secureStorage.write(
            key: _clinicIdKey,
            value: staff.clinicId.toString(),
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
    } on TimeoutException {
      throw const AuthException('انتهت مهلة الاتصال بالخادم، تحقق من شبكتك.');
    } on SocketException catch (e) {
      // فشل حقيقي على مستوى الشبكة: تعذّر الوصول للخادم إطلاقًا (DNS، لا
      // إنترنت، أو الخادم غير قابل للوصول من هذه الشبكة تحديدًا).
      _logAuthFailure('SocketException', e);
      throw const AuthException('لا يمكن الاتصال بالخادم، تحقق من اتصال الإنترنت.');
    } on HandshakeException catch (e) {
      // فشل مصافحة TLS — شهادة غير موثوقة أو ساعة الجهاز/التاريخ خاطئة، لا
      // "لا إنترنت"؛ رسالة مختلفة عمدًا لأن الحل مختلف تمامًا.
      _logAuthFailure('HandshakeException', e);
      throw const AuthException(
        'تعذّر التحقق من أمان الاتصال بالخادم (TLS). تأكد أن تاريخ/ساعة '
        'الجهاز صحيحان وحاول مجددًا.',
      );
    } on FormatException catch (e) {
      // وصل ردّ من الخادم لكنه ليس JSON صالحًا — خطأ خادم لا شبكة.
      _logAuthFailure('FormatException (JSON غير صالح)', e);
      throw const AuthException('استجابة غير متوقَّعة من الخادم، حاول مجددًا.');
    } on TypeError catch (e) {
      // JSON صالح لكن بشكل لا يطابق المتوقَّع (حقل مفقود/بنوع مختلف) —
      // عقد الـAPI اختلف أو تغيّر؛ ليس مشكلة شبكة إطلاقًا.
      _logAuthFailure('TypeError (شكل استجابة غير متوقَّع)', e);
      throw const AuthException('استجابة غير متوقَّعة من الخادم، حاول مجددًا.');
    } catch (e) {
      if (e is AuthException) rethrow;
      _logAuthFailure('استثناء غير مصنَّف', e);
      throw const AuthException('لا يمكن الاتصال بالخادم، تحقق من اتصال الإنترنت.');
    }
  }

  /// يطبع السبب **الحقيقي** لفشل تسجيل الدخول في طرفية `flutter run` —
  /// المستخدمة تلقّت رسالة عربية عامة متعمَّدة (§ الأمان: لا نكشف تفاصيل
  /// تقنية لها)، لكن أثناء التطوير/التشخيص هذا يوفّر تخمين السبب من رسالة
  /// غامضة واحدة ("تحقق من الإنترنت") قد تُخفي خطأ شبكة حقيقيًا أو خللًا
  /// في شكل الاستجابة نفسها — سببان مختلفان تمامًا بحلّين مختلفين.
  void _logAuthFailure(String kind, Object error) {
    // ignore: avoid_print
    print('[AuthService.loginStaff] فشل ($kind): $error');
  }

  /// تسجيل الخروج: يُبلغ الخادم ليُبطل التوكنين، ثم يمسح المحفوظ محليًا.
  ///
  /// **المسح المحلي يحدث دائمًا** حتى لو فشل نداء الخادم (شبكة مقطوعة أو
  /// توكن منتهٍ أصلًا): الهدف إخراج الموظفة من هذا الجهاز، وترك توكن محفوظ
  /// بعد طلبها الخروج أسوأ من توكن بقي حيًّا على الخادم حتى انتهاء صلاحيته.
  Future<void> logout() async {
    try {
      final token = await _secureStorage.read(key: _accessTokenKey);
      if (token != null && token.isNotEmpty) {
        await http.post(
          Uri.parse(ApiConstants.logoutEndpoint),
          headers: {
            'Accept': 'application/json',
            'Authorization': 'Bearer $token',
          },
        );
      }
    } catch (_) {
      // مُتجاهَل عمدًا — راجع تعليق الدالة.
    } finally {
      await clearStoredTokens();
    }
  }

  Future<void> clearStoredTokens() async {
    await _secureStorage.delete(key: _accessTokenKey);
    await _secureStorage.delete(key: _refreshTokenKey);
    await _secureStorage.delete(key: _clinicIdKey);
  }

  /// هل يوجد تسجيل دخول محفوظ من مرة سابقة؟ تُستخدم عند بدء تشغيل التطبيق
  /// لتخطي شاشة تسجيل الدخول إن كان الموظف قد سجّل دخوله بنجاح سابقًا.
  Future<bool> hasStoredSession() async {
    final token = await _secureStorage.read(key: _accessTokenKey);
    return token != null && token.isNotEmpty;
  }

  /// تُستخدَم من أي خدمة أخرى (كإعدادات العيادة) لإرفاق `Authorization`.
  Future<String?> readAccessToken() => _secureStorage.read(key: _accessTokenKey);

  /// معرّف عيادة الموظف الحالي، محفوظ منذ تسجيل الدخول. `null` فقط لجلسة
  /// قديمة سُجِّلت قبل إضافة هذا الحفظ — عندها استخدم [fetchAndCacheClinicId].
  Future<int?> readClinicId() async {
    final value = await _secureStorage.read(key: _clinicIdKey);
    return value == null ? null : int.tryParse(value);
  }

  /// يجلب معرّف العيادة من `GET /api/v1/staff/me` ويخزّنه للاستخدام القادم.
  /// حالة احتياطية فقط لجلسة سابقة على إضافة هذا الحفظ في [loginStaff].
  Future<int> fetchAndCacheClinicId() async {
    final token = await readAccessToken();
    if (token == null || token.isEmpty) {
      throw const AuthException('انتهت الجلسة، يرجى تسجيل الدخول من جديد.');
    }

    final http.Response response;
    try {
      response = await http.get(
        Uri.parse(ApiConstants.meEndpoint),
        headers: {
          'Accept': 'application/json',
          'Authorization': 'Bearer $token',
        },
      );
    } on SocketException {
      throw const AuthException('لا يمكن الاتصال بالخادم، تحقق من الشبكة.');
    } on http.ClientException {
      throw const AuthException('لا يمكن الاتصال بالخادم، تحقق من الشبكة.');
    }

    if (response.statusCode == 401) {
      throw const AuthException('انتهت الجلسة، يرجى تسجيل الدخول من جديد.');
    }

    final envelope = jsonDecode(response.body) as Map<String, dynamic>;
    if (response.statusCode != 200 || envelope['success'] != true) {
      throw const AuthException('تعذّر التحقق من بيانات الجلسة.');
    }

    final data = envelope['data'] as Map<String, dynamic>;
    final clinic = data['clinic'] as Map<String, dynamic>;
    final clinicId = clinic['clinic_id'] as int;

    await _secureStorage.write(key: _clinicIdKey, value: clinicId.toString());
    return clinicId;
  }
}
