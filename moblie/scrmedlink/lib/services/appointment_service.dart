import '../core/constants/api_constants.dart';
import '../core/network/api_client.dart';
import '../core/network/api_result.dart';
import '../core/storage/secure_token_storage.dart';
import '../models/appointment.dart';

/// The patient's own appointments, as documented in
/// `docs/PATIENT_API_DOCS.md` §7.5 and §7.7.
///
/// Every call is scoped to the authenticated patient by the server: there is no
/// patient-id parameter, so nothing the client sends could reach another
/// patient's records.
class AppointmentService {
  factory AppointmentService({ApiClient? apiClient}) {
    return AppointmentService._(
      apiClient ?? ApiClient(tokenStorage: SecureTokenStorage()),
    );
  }

  AppointmentService._(this._apiClient);

  final ApiClient _apiClient;

  /// Active upcoming appointments only — the endpoint never returns completed,
  /// cancelled or no-show records.
  ///
  /// `per_page` is deliberately generous: the server orders sessions **newest
  /// first**, so the nearest appointment is at the *end* of the list, and the
  /// caller picks it rather than assuming the first item is soonest.
  Future<ApiResult<List<Appointment>>> fetchUpcomingAppointments() async {
    final result = await _apiClient.getEnveloped(
      ApiConstants.patientVisits,
      query: const {'scope': 'upcoming', 'per_page': '50'},
    );

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => ApiSuccess(
          data['items'] is List
              ? (data['items'] as List)
                  .map(Appointment.tryParse)
                  .whereType<Appointment>()
                  .toList(growable: false)
              : const [],
        ),
    };
  }

  /// One appointment by id, in any status (§7.6) — unlike
  /// [fetchUpcomingAppointments], which only ever returns the four active
  /// ones. Used to poll a single appointment's live `queue_number` /
  /// `expected_time` on the queue-tracking screen.
  Future<ApiResult<Appointment>> fetchAppointment(int appointmentId) async {
    final result =
        await _apiClient.getEnveloped(ApiConstants.patientVisit(appointmentId));

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => switch (Appointment.tryParse(data)) {
          null => const ApiError(ApiFailure(kind: ApiFailureKind.unexpected)),
          final appointment => ApiSuccess(appointment),
        },
    };
  }

  /// Cancels one of the patient's own appointments.
  ///
  /// Only a `booked` appointment may be cancelled; anything else is refused
  /// with `CANCELLATION_NOT_ALLOWED` and the caller must show the real state
  /// rather than assuming the local copy is right. Cancelling renumbers nobody
  /// and pulls no other patient forward.
  Future<ApiResult<void>> cancelAppointment(int appointmentId,
      {String? reason}) async {
    final trimmedReason = reason?.trim();

    final result = await _apiClient.postEnveloped(
      ApiConstants.cancelPatientVisit(appointmentId),
      body: {
        if (trimmedReason != null && trimmedReason.isNotEmpty)
          'reason': trimmedReason,
      },
    );

    return switch (result) {
      ApiSuccess() => const ApiSuccess<void>(null),
      ApiError(failure: final failure) => ApiError<void>(failure),
    };
  }
}
