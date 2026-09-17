/// The failure categories the documented Patient API can produce.
enum ApiFailureKind {
  /// `422` — validation error. Field messages come from the server.
  validation,

  /// `401` on an unauthenticated endpoint, e.g. a rejected OTP.
  unauthorized,

  /// `403` — the authenticated identity may not access the resource.
  forbidden,

  /// `429` — rate limited.
  rateLimited,

  /// `5xx` — backend failure.
  server,

  /// No confirmed response was received. Never treat this as success.
  network,

  /// Refresh was rejected: credentials were deleted and Login must be shown.
  sessionExpired,

  /// Any other unexpected status, or an unreadable body.
  unexpected,
}

class ApiFailure {
  const ApiFailure({
    required this.kind,
    this.statusCode,
    this.message,
    this.code,
    this.fieldErrors = const {},
    this.retryAfterSeconds,
  });

  const ApiFailure.network() : this(kind: ApiFailureKind.network);

  const ApiFailure.sessionExpired()
      : this(kind: ApiFailureKind.sessionExpired);

  final ApiFailureKind kind;
  final int? statusCode;

  /// `errors.code` from the `/api/v1` envelope, e.g. `CANCELLATION_NOT_ALLOWED`.
  ///
  /// Null on the legacy flat endpoints, which carry no code. It is kept
  /// alongside [kind] rather than folded into it because several codes share one
  /// kind — branch on this when a screen needs the exact reason.
  final String? code;

  /// Message supplied by the server. Safe to display: the contract requires the
  /// backend to keep token and database details out of it.
  final String? message;

  /// Laravel style `errors` map, keyed by field name.
  final Map<String, List<String>> fieldErrors;

  /// Parsed from the `Retry-After` header when the server sends one.
  final int? retryAfterSeconds;

  /// True when the session must be abandoned rather than retried.
  bool get isSessionOver =>
      kind == ApiFailureKind.sessionExpired || kind == ApiFailureKind.forbidden;

  List<String> errorsFor(String field) => fieldErrors[field] ?? const [];

  /// Server-provided text for this failure, if any. Screens decide the fallback
  /// wording, so nothing generic is shown when the server was specific.
  String? get serverMessage {
    for (final messages in fieldErrors.values) {
      if (messages.isNotEmpty) {
        return messages.first;
      }
    }

    return message;
  }

  @override
  String toString() =>
      'ApiFailure(kind: $kind, statusCode: $statusCode, code: $code)';
}

/// Outcome of a single API call: either data, or a categorised failure.
sealed class ApiResult<T> {
  const ApiResult();

  ApiFailure? get failureOrNull => switch (this) {
        ApiSuccess<T>() => null,
        ApiError<T>(failure: final failure) => failure,
      };
}

final class ApiSuccess<T> extends ApiResult<T> {
  const ApiSuccess(this.data);

  final T data;
}

final class ApiError<T> extends ApiResult<T> {
  const ApiError(this.failure);

  final ApiFailure failure;
}
