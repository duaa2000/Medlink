// The nearest bookable days at a clinic, from `GET
// /api/v1/patient/clinics/{clinic}/availability` (PATIENT_API_DOCS §7.3).
//
// Every capacity number here is **Advance-booking** capacity — never Daily
// Capacity, never total capacity. A day is only ever returned when at least one
// of its sessions can still take an Advance booking, so every session already
// carries `accepting_bookings: true`.

/// One schedulable session on an [AvailabilityDay].
class AvailabilitySession {
  const AvailabilitySession({
    required this.startTime,
    required this.endTime,
    required this.acceptingBookings,
    this.sessionVisitId,
    this.advanceBookingQuota,
    this.remainingCapacity,
  });

  /// `null` means the session exists only in the weekly schedule and has no
  /// bookings yet — still bookable, and never to be replaced with a fabricated
  /// id.
  final int? sessionVisitId;

  /// `HH:MM`, in the clinic's timezone.
  final String startTime;
  final String endTime;

  /// The Advance ceiling for this session. `null` means no quota is configured.
  final int? advanceBookingQuota;

  /// Remaining Advance capacity. `null` means unlimited, never a missing value.
  final int? remainingCapacity;

  /// Always `true` on this endpoint — non-bookable sessions are filtered out
  /// before they reach the client. Kept explicit rather than assumed, since the
  /// same shape is used for the detailed per-date endpoint where it varies.
  final bool acceptingBookings;

  static AvailabilitySession? tryParse(Object? json) {
    if (json is! Map ||
        json['start_time'] is! String ||
        json['end_time'] is! String) {
      return null;
    }

    return AvailabilitySession(
      sessionVisitId:
          json['session_visit_id'] is int ? json['session_visit_id'] as int : null,
      startTime: json['start_time'] as String,
      endTime: json['end_time'] as String,
      advanceBookingQuota: json['advance_booking_quota'] is int
          ? json['advance_booking_quota'] as int
          : null,
      remainingCapacity: json['remaining_capacity'] is int
          ? json['remaining_capacity'] as int
          : null,
      acceptingBookings: json['accepting_bookings'] == true,
    );
  }
}

/// One calendar day that can still take an Advance booking.
class AvailabilityDay {
  const AvailabilityDay({
    required this.date,
    required this.dayOfWeek,
    required this.sessions,
  });

  /// `YYYY-MM-DD`.
  final String date;

  /// `sunday` … `saturday`.
  final String dayOfWeek;

  final List<AvailabilitySession> sessions;

  static AvailabilityDay? tryParse(Object? json) {
    if (json is! Map || json['date'] is! String) {
      return null;
    }

    return AvailabilityDay(
      date: json['date'] as String,
      dayOfWeek: json['day_of_week'] is String ? json['day_of_week'] as String : '',
      sessions: json['sessions'] is List
          ? (json['sessions'] as List)
              .map(AvailabilitySession.tryParse)
              .whereType<AvailabilitySession>()
              .toList(growable: false)
          : const [],
    );
  }
}

/// The whole response of the availability-window endpoint.
class AvailabilityWindow {
  const AvailabilityWindow({
    required this.windowDays,
    required this.noAvailability,
    required this.days,
  });

  /// The clinic's configured window (informational; the client cannot widen it —
  /// the range is entirely server-computed and recalculated per request).
  final int windowDays;

  /// `true` is a normal, successful response: "no appointments currently
  /// available, please try again later" — never treated as an error.
  final bool noAvailability;

  /// The nearest bookable days, nearest first. Never padded or extrapolated —
  /// render exactly what was returned.
  final List<AvailabilityDay> days;

  static AvailabilityWindow? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    return AvailabilityWindow(
      windowDays: json['window_days'] is int ? json['window_days'] as int : 0,
      noAvailability: json['no_availability'] == true,
      days: json['days'] is List
          ? (json['days'] as List)
              .map(AvailabilityDay.tryParse)
              .whereType<AvailabilityDay>()
              .toList(growable: false)
          : const [],
    );
  }
}

// The full detail for one specific date, from `GET
// /api/v1/patient/clinics/{clinic}/availability/{date}` (PATIENT_API_DOCS
// §7.4). Unlike the window above, this does not filter: it returns every
// scheduled session, including ones with no Advance capacity left or whose
// Daily window has already opened — and it is the only place `session_visit_id`
// is guaranteed non-null, so booking (§7.8) must resolve its id from here.

/// The Daily-booking window's state for one [DateAvailabilitySession].
///
/// As of Spec v5, every field here is fully determinate — `closes_at` and
/// `is_open_now` are no longer permanently `null`.
class DailyBookingWindow {
  const DailyBookingWindow({
    required this.enabled,
    required this.hasOpened,
    required this.isOpenNow,
    this.opensAt,
    this.closesAt,
  });

  /// Whether the clinic accepts Daily bookings at all.
  final bool enabled;

  /// ISO-8601. May fall on the previous day. `null` when disabled or
  /// unconfigured.
  final String? opensAt;

  /// Whether `opensAt` has passed. Once `true`, Advance booking is closed for
  /// this session.
  final bool hasOpened;

  /// ISO-8601 — the session's planned midpoint, the only closing trigger
  /// knowable in advance. `null` only when Daily booking is disabled.
  final String? closesAt;

  /// Whether the window is genuinely open right now. `false`, never `null`.
  final bool isOpenNow;

  static DailyBookingWindow? tryParse(Object? json) {
    if (json is! Map || json['enabled'] is! bool) {
      return null;
    }

    return DailyBookingWindow(
      enabled: json['enabled'] as bool,
      opensAt: json['opens_at'] is String ? json['opens_at'] as String : null,
      hasOpened: json['has_opened'] == true,
      closesAt: json['closes_at'] is String ? json['closes_at'] as String : null,
      isOpenNow: json['is_open_now'] == true,
    );
  }
}

/// One session on a specific date, with full capacity and Daily-window detail.
class DateAvailabilitySession {
  const DateAvailabilitySession({
    required this.sessionVisitId,
    required this.startTime,
    required this.endTime,
    required this.acceptingBookings,
    this.status,
    this.remainingCapacity,
    this.dailyBooking,
  });

  /// **Always a real integer on this endpoint** — this is the id §7.8's
  /// `session_visit_id` must use. Never fabricated if somehow absent; parsing
  /// fails the whole session instead (see [DateAvailability.tryParse]).
  final int sessionVisitId;

  final String startTime;
  final String endTime;

  /// `open`, `paused`, `completed`, `cancelled`.
  final String? status;

  /// Remaining Advance capacity. `0` once the Daily window has opened.
  final int? remainingCapacity;

  /// Whether this session can take an **Advance** booking right now.
  final bool acceptingBookings;

  final DailyBookingWindow? dailyBooking;

  static DateAvailabilitySession? tryParse(Object? json) {
    if (json is! Map ||
        json['session_visit_id'] is! int ||
        json['start_time'] is! String ||
        json['end_time'] is! String) {
      return null;
    }

    return DateAvailabilitySession(
      sessionVisitId: json['session_visit_id'] as int,
      startTime: json['start_time'] as String,
      endTime: json['end_time'] as String,
      status: json['status'] is String ? json['status'] as String : null,
      remainingCapacity: json['remaining_capacity'] is int
          ? json['remaining_capacity'] as int
          : null,
      acceptingBookings: json['accepting_bookings'] == true,
      dailyBooking: DailyBookingWindow.tryParse(json['daily_booking']),
    );
  }
}

/// The full response for one date.
class DateAvailability {
  const DateAvailability({required this.date, required this.sessions});

  /// `YYYY-MM-DD`.
  final String date;

  final List<DateAvailabilitySession> sessions;

  static DateAvailability? tryParse(Object? json) {
    if (json is! Map || json['date'] is! String) {
      return null;
    }

    return DateAvailability(
      date: json['date'] as String,
      sessions: json['sessions'] is List
          ? (json['sessions'] as List)
              .map(DateAvailabilitySession.tryParse)
              .whereType<DateAvailabilitySession>()
              .toList(growable: false)
          : const [],
    );
  }

  /// The session to book for an Advance attempt on this date, if any.
  DateAvailabilitySession? get acceptingAdvanceSession {
    for (final session in sessions) {
      if (session.acceptingBookings) {
        return session;
      }
    }

    return null;
  }

  /// The session whose Daily window is genuinely open right now, if any.
  DateAvailabilitySession? get acceptingDailySession {
    for (final session in sessions) {
      if (session.dailyBooking?.isOpenNow == true) {
        return session;
      }
    }

    return null;
  }
}
