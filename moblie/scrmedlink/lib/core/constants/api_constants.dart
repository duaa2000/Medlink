/*
class ApiConstants {
  // Base URL
  static const String baseUrl = 'http://10.0.2.2:8000/api';

  // Patient Authentication
  static const String patientMe = '$baseUrl/patient/me';

  static const String requestOtp =
      '$baseUrl/patient/auth/request-otp';

  static const String verifyOtp =
      '$baseUrl/patient/auth/verify-otp';
}*/
class ApiConstants {
  //static const String baseUrl = 'http://192.168.1.109:8000/api';
  ///const String baseUrl = 'http://192.168.1.45:8000/api';
  static const String baseUrl = 'http://192.168.1.45:8000/api';
  static const String patientMe =
      '$baseUrl/patient/me';

  static const String requestOtp =
      '$baseUrl/patient/auth/request-otp';

  static const String verifyOtp =
      '$baseUrl/patient/auth/verify-otp';
}