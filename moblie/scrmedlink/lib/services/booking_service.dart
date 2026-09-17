import '../core/constants/api_constants.dart';
import '../core/network/api_client.dart';
import '../core/network/api_result.dart';
import '../core/storage/secure_token_storage.dart';
import '../models/appointment.dart';

/// Creates a booking — `POST /api/v1/patient/visits`, PATIENT_API_DOCS §7.8.
///
/// The response is the same `VisitResource` shape [Appointment] already
/// parses everywhere else, just with `clinic`/`session` unset (the server
/// returns a freshly reloaded model with no relations attached).
class BookingService {
  factory BookingService({ApiClient? apiClient}) {
    return BookingService._(
      apiClient ?? ApiClient(tokenStorage: SecureTokenStorage()),
    );
  }

  BookingService._(this._apiClient);

  final ApiClient _apiClient;

  /// [sessionVisitId] must come from `AvailabilityService.fetchDateAvailability`
  /// (§7.4) — never from the day-list endpoint (§7.3), which may report a
  /// `null` id for an unmaterialized session.
  ///
  /// [idempotencyKey] must be generated once per booking attempt by the caller
  /// and reused across retries of that same attempt, never regenerated per
  /// call (§3): replaying the same key with the same inputs returns the
  /// original booking instead of creating a second one.
  Future<ApiResult<Appointment>> submitBooking({
    required int sessionVisitId,
    required String idempotencyKey,
    String? attendeeName,
  }) async {
    final trimmedName = attendeeName?.trim();

    final result = await _apiClient.postEnveloped(
      ApiConstants.patientVisits,
      body: {
        'session_visit_id': sessionVisitId,
        if (trimmedName != null && trimmedName.isNotEmpty)
          'attendee_name': trimmedName,
      },
      extraHeaders: {'Idempotency-Key': idempotencyKey},
    );

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => switch (Appointment.tryParse(data)) {
          null => const ApiError(ApiFailure(kind: ApiFailureKind.unexpected)),
          final appointment => ApiSuccess(appointment),
        },
    };
  }
}
