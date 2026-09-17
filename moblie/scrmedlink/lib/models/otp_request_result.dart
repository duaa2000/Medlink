/// Successful outcome of `POST /api/patient/auth/request-otp`.
class OtpRequestResult {
  const OtpRequestResult({
    this.message,
    this.isNewRegistration = false,
  });

  final String? message;

  /// Reported by the server so the client can tell a first registration apart
  /// from a returning patient. It is never decided locally.
  final bool isNewRegistration;

  static OtpRequestResult fromJson(Map<String, dynamic> json) {
    return OtpRequestResult(
      message: json['message'] is String ? json['message'] as String : null,
      isNewRegistration: json['is_new_registration'] == true,
    );
  }
}
