import 'dart:convert';
import 'package:http/http.dart' as http;
import 'package:shared_preferences/shared_preferences.dart';

import '../core/constants/api_constants.dart';

class AuthService {
  // =========================
  // Request OTP
  // =========================

  Future<bool> requestOtp({
    required String phone,
    required String fullName,
  }) async {
    try {
      final response = await http.post(
        Uri.parse(ApiConstants.requestOtp),
        headers: {
          'Content-Type': 'application/json',
        },
        body: jsonEncode({
          'phone': phone,
          'full_name': fullName,
        }),
      );

      print('Request OTP Status: ${response.statusCode}');
      print('Request OTP Response: ${response.body}');

      return response.statusCode == 200;
    } catch (e) {
      print('Request OTP Error: $e');
      return false;
    }
  }

  // =========================
  // Verify OTP
  // =========================

  Future<String?> verifyOtp({
    required String phone,
    required String code,
  }) async {
    try {
      final response = await http.post(
        Uri.parse(ApiConstants.verifyOtp),
        headers: {
          'Content-Type': 'application/json',
        },
        body: jsonEncode({
          'phone': phone,
          'code': code,
        }),
      );

      print('Verify OTP Status: ${response.statusCode}');
      print('Verify OTP Response: ${response.body}');

      if (response.statusCode == 200) {
        final data = jsonDecode(response.body);

        // سنعدل اسم الحقل إذا كان الـ Backend يرجع اسمًا مختلفًا
        final token = data['token'];

        if (token != null) {
          final prefs = await SharedPreferences.getInstance();
          await prefs.setString('token', token.toString());

          return token.toString();
        }
      }

      return null;
    } catch (e) {
      print('Verify OTP Error: $e');
      return null;
    }
  }

  // =========================
  // Check Patient Token
  // =========================

  Future<bool> checkPatient() async {
    try {
      final prefs = await SharedPreferences.getInstance();
      final token = prefs.getString('token');

      if (token == null || token.isEmpty) {
        return false;
      }

      final response = await http.get(
        Uri.parse(ApiConstants.patientMe),
        headers: {
          'Authorization': 'Bearer $token',
        },
      );

      print('Patient Check Status: ${response.statusCode}');
      print('Patient Check Response: ${response.body}');

      return response.statusCode == 200;
    } catch (e) {
      print('Patient Check Error: $e');
      return false;
    }
  }

  // =========================
  // Logout
  // =========================

  Future<void> logout() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove('token');
  }
}