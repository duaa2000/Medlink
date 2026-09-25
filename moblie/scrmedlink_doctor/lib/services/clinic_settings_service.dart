import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import '../core/constants/api_constants.dart';
import '../core/network/api_exception.dart';
import '../models/clinic_settings.dart';
import 'auth_service.dart';

/// إعدادات العيادة (`GET|PATCH /api/v1/staff/clinics/{clinic}/settings`).
///
/// أول نداء يُبنى على واجهة v1 المغلَّفة في هذا المشروع؛ الشكل بسيط عمدًا
/// (بلا طبقة عميل HTTP مشتركة بعد) ليطابق أسلوب [AuthService] الحالي، وليس
/// لأن هذا نمط نهائي — إن تكرّرت نفس الحاجة (فكّ المغلّف، إرفاق التوكن) في
/// واجهة v1 قادمة (كالجدول الأسبوعي) يستحق استخراجها إلى عميل مشترك حينها.
class ClinicSettingsService {
  ClinicSettingsService({AuthService? authService})
    : _auth = authService ?? AuthService();

  final AuthService _auth;

  Future<Map<String, String>> _headers({bool hasBody = false}) async {
    final token = await _auth.readAccessToken();
    if (token == null || token.isEmpty) {
      throw const ApiException('انتهت الجلسة، يرجى تسجيل الدخول من جديد.');
    }
    return {
      'Accept': 'application/json',
      if (hasBody) 'Content-Type': 'application/json',
      'Authorization': 'Bearer $token',
    };
  }

  Future<ClinicSettings> fetch(int clinicId) async {
    final response = await _send(
      () async => http.get(
        Uri.parse(ApiConstants.clinicSettingsEndpoint(clinicId)),
        headers: await _headers(),
      ),
    );
    return ClinicSettings.fromJson(_unwrap(response));
  }

  /// تحديث جزئي: تُرسَل الحقول المتغيّرة فقط — الخادم لا يشترط إرسال كل
  /// الحقول معًا (كل حقل `sometimes` في قواعد التحقق).
  ///
  /// `doctor_id`/`governorate_id`/`status`/`clinic_id` ممنوعة (`prohibited`)
  /// ولا تُمرَّر من هنا إطلاقًا.
  Future<ClinicSettings> update(
    int clinicId, {
    String? patientNotes,
    num? examinationFee,
    int? standardAppointmentDurationMinutes,
    bool? dailyBookingEnabled,
    String? dailyBookingOpensAt,
    int? dailyBookingOpensDaysBefore,
    int? advanceBookingWindowDays,
    int? dailyBookingOpensMinutesBefore,
    int? dailyBookingClosesMinutesBefore,
    bool includeStoredOffset = false,
  }) async {
    final body = <String, dynamic>{
      if (patientNotes != null) 'patient_notes': patientNotes,
      if (examinationFee != null) 'examination_fee': examinationFee,
      if (standardAppointmentDurationMinutes != null)
        'standard_appointment_duration_minutes':
            standardAppointmentDurationMinutes,
      if (dailyBookingEnabled != null)
        'daily_booking_enabled': dailyBookingEnabled,
      if (dailyBookingOpensAt != null)
        'daily_booking_opens_at': dailyBookingOpensAt,
      if (dailyBookingOpensDaysBefore != null)
        'daily_booking_opens_days_before': dailyBookingOpensDaysBefore,
      if (advanceBookingWindowDays != null)
        'advance_booking_window_days': advanceBookingWindowDays,
      // تُعادان كما هما (لا تُعدَّلان من هذه الشاشة) — راجع
      // ClinicSettings.hasStoredOffset. بلا إزاحة محفوظة تُترَكان خارج
      // الطلب بدل إرسالهما مقابل null.
      if (includeStoredOffset) ...{
        'daily_booking_opens_minutes_before': dailyBookingOpensMinutesBefore,
        'daily_booking_closes_minutes_before': dailyBookingClosesMinutesBefore,
      },
    };

    final response = await _send(
      () async => http.patch(
        Uri.parse(ApiConstants.clinicSettingsEndpoint(clinicId)),
        headers: await _headers(hasBody: true),
        body: jsonEncode(body),
      ),
    );
    return ClinicSettings.fromJson(_unwrap(response));
  }

  Future<http.Response> _send(Future<http.Response> Function() request) async {
    try {
      // بلا مهلة (timeout) بالاتفاق نفسه المعتمَد في auth_service.dart:
      // شبكة ضعيفة أو استضافة بطيئة الاستجابة لأول طلب قد تستغرق وقتًا طويلًا.
      return await request();
    } on SocketException {
      throw const ApiException('لا يمكن الاتصال بالخادم، تحقق من الشبكة.');
    } on http.ClientException {
      throw const ApiException('لا يمكن الاتصال بالخادم، تحقق من الشبكة.');
    }
  }

  /// يفكّ المغلّف الموحّد {success, message, data, errors} ويُرجع `data`،
  /// أو يرمي [ApiException] حاملة رسالة كل حقل عند فشل التحقق.
  Map<String, dynamic> _unwrap(http.Response response) {
    final Map<String, dynamic> envelope = response.body.isNotEmpty
        ? jsonDecode(response.body) as Map<String, dynamic>
        : <String, dynamic>{};

    if (response.statusCode == 200 && envelope['success'] == true) {
      return envelope['data'] as Map<String, dynamic>;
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
    );
  }
}
