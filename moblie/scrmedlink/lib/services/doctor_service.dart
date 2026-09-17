import '../core/constants/api_constants.dart';
import '../core/network/api_client.dart';
import '../core/network/api_result.dart';
import '../core/storage/secure_token_storage.dart';
import '../models/doctor.dart';

/// One page of `GET /api/v1/doctors`.
class DoctorPage {
  const DoctorPage({required this.doctors, required this.hasMore});

  final List<Doctor> doctors;

  /// Drives infinite scroll. Preferred over comparing page numbers.
  final bool hasMore;
}

/// Public doctor discovery, exactly as documented in
/// `docs/PATIENT_API_DOCS.md` §6.3.
///
/// Each result already embeds every clinic the doctor practises at, with its
/// working hours and fee, so the Home screen never needs a per-doctor request.
class DoctorService {
  factory DoctorService({ApiClient? apiClient}) {
    return DoctorService._(
      apiClient ?? ApiClient(tokenStorage: SecureTokenStorage()),
    );
  }

  DoctorService._(this._apiClient);

  /// The endpoint caps `per_page` at 25; the default is 10 because every result
  /// embeds its clinics and their weekly hours.
  static const int pageSize = 10;

  final ApiClient _apiClient;

  /// [query] matches the doctor's name and is applied by the server — the
  /// client never filters a page locally, which would only ever search the
  /// doctors that happened to be loaded.
  Future<ApiResult<DoctorPage>> searchDoctors({
    String? query,
    int page = 1,
  }) async {
    final trimmedQuery = query?.trim() ?? '';

    final result = await _apiClient.getEnveloped(
      ApiConstants.doctors,
      query: {
        if (trimmedQuery.isNotEmpty) 'q': trimmedQuery,
        'page': '$page',
        'per_page': '$pageSize',
      },
      // Discovery is public; sending a token would only risk a needless refresh.
      authenticated: false,
    );

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => ApiSuccess(
          DoctorPage(
            doctors: data['items'] is List
                ? (data['items'] as List)
                    .map(Doctor.tryParse)
                    .whereType<Doctor>()
                    .toList(growable: false)
                : const [],
            hasMore: data['pagination'] is Map &&
                (data['pagination'] as Map)['has_more'] == true,
          ),
        ),
    };
  }
}
