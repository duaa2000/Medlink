/// All backend routes the app calls, per `docs/PATIENT_API_DOCS.md` and
/// `docs/PATIENT_SSE_DOCS.md`.
///
/// `/api` carries the eight pre-existing, permanently-flat legacy auth
/// endpoints (PATIENT_API_DOCS §2). `/api/v1` carries the standard-envelope
/// contract everything else in this document uses. New code should always
/// prefer a `v1BaseUrl` route over its legacy equivalent when both exist.
class ApiConstants {
  /// Override per machine/emulator with, e.g.:
  /// `flutter run --dart-define=MEDLINK_API_BASE_URL=http://127.0.0.1:8000/api`
  /// (pair with `adb reverse tcp:8000 tcp:8000` for a real Android device or
  /// emulator talking to a backend running on the same host). Falls back to
  /// a LAN address that only matches the original development machine's
  /// network — always override it rather than editing this default, so the
  /// value never depends on whoever last built the app.
  static const String baseUrl = String.fromEnvironment(
    'MEDLINK_API_BASE_URL',
    defaultValue: 'https://MedLink-sy.com/api',
  );
  

  static const String v1BaseUrl = '$baseUrl/v1';

  // Legacy authentication (flat payload, permanent — PATIENT_API_DOCS §2).
  static const String patientMe = '$baseUrl/patient/me';
  static const String requestOtp = '$baseUrl/patient/auth/request-otp';
  static const String verifyOtp = '$baseUrl/patient/auth/verify-otp';
  static const String refresh = '$baseUrl/auth/refresh';
  static const String logout = '$baseUrl/auth/logout';

  // Public discovery (§6).
  static const String doctors = '$v1BaseUrl/doctors';

  // Patient availability (§7.3–§7.4).
  static String clinicAvailability(int clinicId) =>
      '$v1BaseUrl/patient/clinics/$clinicId/availability';

  static String clinicAvailabilityForDate(int clinicId, String date) =>
      '$v1BaseUrl/patient/clinics/$clinicId/availability/$date';

  // Patient's own appointments (§7.5–§7.8).
  static const String patientVisits = '$v1BaseUrl/patient/visits';

  static String patientVisit(int appointmentId) =>
      '$v1BaseUrl/patient/visits/$appointmentId';

  static String cancelPatientVisit(int appointmentId) =>
      '$v1BaseUrl/patient/visits/$appointmentId/cancel';

  // Push notification device registration
  // (NOTIFICATION_SYSTEM_PLAN.md §3.5).
  static const String patientDeviceTokens =
      '$v1BaseUrl/patient/device-tokens';

  // Patient real-time updates (PATIENT_SSE_DOCS §5).
  static const String patientEventsTicket =
      '$v1BaseUrl/patient/events/ticket';

  static String patientEventsStream(String ticket) =>
      '$v1BaseUrl/patient/events?ticket=${Uri.encodeQueryComponent(ticket)}';
}
