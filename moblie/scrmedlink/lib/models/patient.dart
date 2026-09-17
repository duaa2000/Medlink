/// The authenticated patient as returned by `verify-otp` and `patient/me`.
///
/// The API contract states that the exact fields are owned by the backend
/// response implementation, so parsing stays tolerant: unknown fields are
/// ignored and optional fields stay null instead of failing the session.
class Patient {
  const Patient({
    required this.id,
    required this.phone,
    required this.fullName,
    this.dateOfBirth,
    this.gender,
    this.governorateId,
    this.phoneVerifiedAt,
  });

  final int id;
  final String phone;
  final String fullName;
  final DateTime? dateOfBirth;
  final String? gender;
  final int? governorateId;
  final DateTime? phoneVerifiedAt;

  bool get isPhoneVerified => phoneVerifiedAt != null;

  /// Returns `null` when the payload does not identify a patient.
  static Patient? tryParse(Object? payload) {
    var json = payload;

    // Tolerated because the contract does not fix whether the resource is
    // returned bare or wrapped by an API Resource.
    if (json is Map && json['data'] is Map) {
      json = json['data'];
    }

    if (json is! Map) {
      return null;
    }

    final id = _asInt(json['id']);

    if (id == null) {
      return null;
    }

    return Patient(
      id: id,
      phone: _asString(json['phone']) ?? '',
      fullName: _asString(json['full_name']) ?? '',
      dateOfBirth: _asDateTime(json['date_of_birth']),
      gender: _asString(json['gender']),
      governorateId: _asInt(json['governorate_id']),
      phoneVerifiedAt: _asDateTime(json['phone_verified_at']),
    );
  }

  static String? _asString(Object? value) {
    if (value is String && value.isNotEmpty) {
      return value;
    }

    return null;
  }

  static int? _asInt(Object? value) {
    if (value is int) {
      return value;
    }

    if (value is String) {
      return int.tryParse(value);
    }

    return null;
  }

  static DateTime? _asDateTime(Object? value) {
    if (value is! String || value.isEmpty) {
      return null;
    }

    return DateTime.tryParse(value);
  }
}
