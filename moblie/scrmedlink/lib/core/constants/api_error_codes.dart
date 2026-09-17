/// Machine-readable error codes of the `/api/v1` surface.
///
/// Mirrors `App\Enums\ApiErrorCode` on the backend. Clients branch on these,
/// never on `message`, which is localized and may change (PATIENT_API_DOCS §4).
class ApiErrorCodes {
  const ApiErrorCodes._();

  static const String validationFailed = 'VALIDATION_FAILED';
  static const String unauthenticated = 'UNAUTHENTICATED';
  static const String phoneNotVerified = 'PHONE_NOT_VERIFIED';
  static const String forbidden = 'FORBIDDEN';
  static const String notFound = 'NOT_FOUND';
  static const String methodNotAllowed = 'METHOD_NOT_ALLOWED';
  static const String conflict = 'CONFLICT';
  static const String sessionNotActive = 'SESSION_NOT_ACTIVE';
  static const String invalidStatusTransition = 'INVALID_STATUS_TRANSITION';
  static const String cancellationNotAllowed = 'CANCELLATION_NOT_ALLOWED';
  static const String patientBanned = 'PATIENT_BANNED';
  static const String rateLimited = 'RATE_LIMITED';
  static const String schedulingRuleNotSpecified = 'SCHEDULING_RULE_NOT_SPECIFIED';
  static const String serverError = 'SERVER_ERROR';
}
