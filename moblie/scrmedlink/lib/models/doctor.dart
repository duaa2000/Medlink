import 'reference_data.dart';

/// One weekly working-hours entry of a [Clinic].
///
/// The API returns the clinic's whole recurring week, ordered Sunday→Saturday
/// then by start time (PATIENT_API_DOCS §6.4). A clinic with a morning and an
/// evening session has two entries for the same day.
class WorkingHours {
  const WorkingHours({
    required this.dayOfWeek,
    this.startTime,
    this.endTime,
    this.dailyBookingOpeningTime,
  });

  /// `sunday` … `saturday`.
  final String dayOfWeek;

  /// `HH:MM`, in the clinic's timezone — never the device's.
  final String? startTime;
  final String? endTime;

  /// When daily booking opens for this session. May fall on the previous day,
  /// so it is a time-of-day only and not a same-day deadline. Unused by the
  /// Home screen; kept because the field is part of the contract.
  final String? dailyBookingOpeningTime;

  static WorkingHours? tryParse(Object? json) {
    if (json is! Map || json['day_of_week'] is! String) {
      return null;
    }

    return WorkingHours(
      dayOfWeek: json['day_of_week'] as String,
      startTime: json['start_time'] is String ? json['start_time'] as String : null,
      endTime: json['end_time'] is String ? json['end_time'] as String : null,
      dailyBookingOpeningTime: json['daily_booking_opening_time'] is String
          ? json['daily_booking_opening_time'] as String
          : null,
    );
  }
}

/// A clinic as the public/patient surface exposes it.
///
/// Internal booking configuration — capacity, quotas, consultation duration,
/// the daily-window offsets — is staff-only and never present here.
class Clinic {
  const Clinic({
    required this.id,
    required this.isAvailable,
    required this.timezone,
    this.governorate,
    this.addressText,
    this.phoneNumber,
    this.workingHours = const [],
    this.notes,
    this.examinationFee,
  });

  /// `clinic_id` — the id the availability endpoints take.
  final int id;

  /// The clinic's MedLink subscription is active. This is **not** an
  /// opening-hours or capacity flag: a subscribed clinic that is closed right
  /// now still reads `true`. When `false` the clinic cannot be booked at all.
  final bool isAvailable;

  /// IANA zone. Every time in this payload is to be read in this zone.
  final String timezone;

  final Governorate? governorate;
  final String? addressText;

  /// `null` means the clinic chose **not to publish** its number, not that the
  /// number is missing — hide the call row entirely rather than showing a blank.
  final String? phoneNumber;

  final List<WorkingHours> workingHours;

  /// Instructions for visitors. Untrusted text: render as plain text only.
  final String? notes;

  /// Decimal string such as `"50000.00"`, never a float — kept as text so no
  /// precision is lost, and formatted for display at the edge.
  final String? examinationFee;

  static Clinic? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    final id = json['clinic_id'];

    if (id is! int) {
      return null;
    }

    final address = json['address'];

    return Clinic(
      id: id,
      isAvailable: json['is_available'] == true,
      timezone: json['timezone'] is String ? json['timezone'] as String : '',
      governorate: address is Map ? Governorate.tryParse(address['governorate']) : null,
      addressText: address is Map && address['text'] is String
          ? address['text'] as String
          : null,
      phoneNumber:
          json['phone_number'] is String ? json['phone_number'] as String : null,
      workingHours: json['working_hours'] is List
          ? (json['working_hours'] as List)
              .map(WorkingHours.tryParse)
              .whereType<WorkingHours>()
              .toList(growable: false)
          : const [],
      notes: json['notes'] is String ? json['notes'] as String : null,
      examinationFee: json['examination_fee'] is String
          ? json['examination_fee'] as String
          : null,
    );
  }
}

/// A doctor in the discovery list, with every clinic they practise at.
///
/// `GET /api/v1/doctors` embeds the clinics, so the Home screen needs no second
/// request per doctor (PATIENT_API_DOCS §6.3).
class Doctor {
  const Doctor({
    required this.id,
    required this.fullName,
    this.photoUrl,
    this.specialization,
    this.clinicCount,
    this.governorates = const [],
    this.nearestDistanceKm,
    this.clinics = const [],
  });

  final int id;
  final String fullName;
  final String? photoUrl;
  final Specialization? specialization;

  /// Reported by the server rather than inferred from `clinics.length`.
  final int? clinicCount;

  /// Distinct governorates across this doctor's clinics — a doctor practising in
  /// two governorates lists both, and a filter never narrows this.
  final List<Governorate> governorates;

  /// Only set when the request supplied coordinates. The app does not use
  /// geolocation yet, so this is normally `null`.
  final double? nearestDistanceKm;

  final List<Clinic> clinics;

  static Doctor? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    final id = json['id'];

    if (id is! int) {
      return null;
    }

    final distance = json['nearest_distance_km'];

    return Doctor(
      id: id,
      fullName: json['full_name'] is String ? json['full_name'] as String : '',
      photoUrl: json['photo_url'] is String ? json['photo_url'] as String : null,
      specialization: Specialization.tryParse(json['specialization']),
      clinicCount: json['clinic_count'] is int ? json['clinic_count'] as int : null,
      governorates: Governorate.parseList(json['governorates']),
      nearestDistanceKm: distance is num ? distance.toDouble() : null,
      clinics: json['clinics'] is List
          ? (json['clinics'] as List)
              .map(Clinic.tryParse)
              .whereType<Clinic>()
              .toList(growable: false)
          : const [],
    );
  }
}
