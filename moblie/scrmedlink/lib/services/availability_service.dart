import '../core/constants/api_constants.dart';
import '../core/network/api_client.dart';
import '../core/network/api_result.dart';
import '../core/storage/secure_token_storage.dart';
import '../models/availability.dart';

/// Availability reads, as documented in `docs/PATIENT_API_DOCS.md` §7.3–§7.4.
///
/// Neither response is ever cached: Booking Policy §7 requires both to be
/// recalculated on every request, since capacity changes continuously.
class AvailabilityService {
  factory AvailabilityService({ApiClient? apiClient}) {
    return AvailabilityService._(
      apiClient ?? ApiClient(tokenStorage: SecureTokenStorage()),
    );
  }

  AvailabilityService._(this._apiClient);

  final ApiClient _apiClient;

  /// The nearest bookable days — §7.3. Sessions here may carry a `null`
  /// `session_visit_id`; never book from one directly, use
  /// [fetchDateAvailability] first.
  Future<ApiResult<AvailabilityWindow>> fetchAvailableDays(int clinicId) async {
    final result =
        await _apiClient.getEnveloped(ApiConstants.clinicAvailability(clinicId));

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => switch (AvailabilityWindow.tryParse(data)) {
          null => const ApiError(ApiFailure(kind: ApiFailureKind.unexpected)),
          final window => ApiSuccess(window),
        },
    };
  }

  /// Full detail for one date — §7.4. This is the endpoint to call
  /// immediately before booking: it always returns a real `session_visit_id`,
  /// and for today it is also the only way to learn whether the Daily window
  /// is genuinely open right now (`daily_booking.is_open_now`).
  Future<ApiResult<DateAvailability>> fetchDateAvailability(
    int clinicId,
    String date,
  ) async {
    final result = await _apiClient
        .getEnveloped(ApiConstants.clinicAvailabilityForDate(clinicId, date));

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => switch (DateAvailability.tryParse(data)) {
          null => const ApiError(ApiFailure(kind: ApiFailureKind.unexpected)),
          final availability => ApiSuccess(availability),
        },
    };
  }
}
