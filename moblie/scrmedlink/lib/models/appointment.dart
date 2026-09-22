import 'doctor.dart';
import 'reference_data.dart';

/// The scheduled session an [Appointment] belongs to.
///
/// Only present when the server eager-loaded the relation — it is `null` on
/// the booking-creation response (§7.8), which returns a freshly reloaded
/// model with no relations attached.
class AppointmentSession {
  const AppointmentSession({
    required this.sessionDate,
    this.startTime,
    this.endTime,
    this.status,
  });

  /// `YYYY-MM-DD`, in the clinic's timezone.
  final String sessionDate;

  /// `HH:MM`, in the clinic's timezone.
  final String? startTime;
  final String? endTime;

  /// `open`, `paused`, `completed`, `cancelled`.
  final String? status;

  static AppointmentSession? tryParse(Object? json) {
    if (json is! Map || json['session_date'] is! String) {
      return null;
    }

    return AppointmentSession(
      sessionDate: json['session_date'] as String,
      startTime: json['start_time'] is String ? json['start_time'] as String : null,
      endTime: json['end_time'] is String ? json['end_time'] as String : null,
      status: json['status'] is String ? json['status'] as String : null,
    );
  }
}

/// Whether the doctor has actually started examining patients — PATIENT_API_DOCS
/// §7.5, new in Spec v5.
///
/// **Documented but not yet returned by the backend.** `VisitResource.php`
/// does not emit a `session_state` key today, so [tryParse] always yields
/// `null` in practice. Parsing is kept ready so the UI lights up the moment
/// the backend adds it, with no client change. Until then, screens must not
/// claim the doctor has started merely because a planned time has passed
/// (PATIENT_API_DOCS §7.5 client rule 1) — they simply omit this section.
class SessionState {
  const SessionState({
    required this.doctorStarted,
    required this.delayMinutes,
    this.message,
  });

  /// `true` only once a clinic employee has explicitly confirmed the doctor
  /// began examining patients. Never inferred from the clock.
  final bool doctorStarted;

  /// Whole 5-minute steps: `0` for the first four minutes past the planned
  /// start, `5` from the fifth minute, and so on.
  final int delayMinutes;

  /// Server-supplied, localized copy — prefer this over composing local text.
  final String? message;

  static SessionState? tryParse(Object? json) {
    if (json is! Map || json['doctor_started'] is! bool) {
      return null;
    }

    return SessionState(
      doctorStarted: json['doctor_started'] as bool,
      delayMinutes: json['delay_minutes'] is int ? json['delay_minutes'] as int : 0,
      message: json['message'] is String ? json['message'] as String : null,
    );
  }
}

/// One of the patient's own appointments.
///
/// Returned by `GET /api/v1/patient/visits` (active states only — `booked`,
/// `called`, `in_progress`, `late`), `GET /api/v1/patient/visits/{visit}` (any
/// status), and `POST /api/v1/patient/visits` (§7.8, the booking-creation
/// response — same shape, with `clinic`/`session` unset).
class Appointment {
  const Appointment({
    required this.id,
    required this.status,
    this.clinic,
    this.session,
    this.bookingChannel,
    this.attendeeName,
    this.queueNumber,
    this.expectedTime,
    this.cancellationReason,
    this.sessionState,
  });

  final int id;

  /// `booked` | `called` | `in_progress` | `late` | `completed` | `no_show` |
  /// `cancelled`. The list endpoint only ever returns the first four; reading
  /// one appointment by id (§7.6) can surface any of them.
  ///
  /// `late` means "turn passed, patient present and waiting". The internal
  /// staff-facing term for it is never sent to a patient.
  final String status;

  /// The full public clinic payload. Note it carries **no doctor**, so a
  /// doctor's name has to come from the discovery list — see `HomeController`.
  final Clinic? clinic;

  final AppointmentSession? session;

  /// `advance` | `daily`. Classification and reporting only: it does not create
  /// separate queues and never affects ordering.
  final String? bookingChannel;

  /// Set when the appointment was booked for someone other than the account
  /// holder; `null` means the patient themselves.
  final String? attendeeName;

  /// Assigned **at booking creation** (Spec v5 §5) — present from the moment of
  /// booking for almost every patient. The one exception: a patient staff
  /// inserted between two already-numbered appointments has no number to take
  /// and receives one only when called. While `null`, show exactly: **"سيتم
  /// تحديد رقم دورك عند استدعائك"** — never a placeholder, a computed guess, or
  /// a position in a list rendered as a number. Once shown, a number never
  /// changes.
  final int? queueNumber;

  /// ISO-8601. A server-derived estimate that may move later but **never**
  /// earlier — never compute or sort on this locally.
  final String? expectedTime;

  final String? cancellationReason;

  /// See [SessionState] — currently always `null` because the backend does not
  /// emit this field yet, regardless of the real session state.
  final SessionState? sessionState;

  /// Only a `booked` appointment can be cancelled by the patient; anything else
  /// is refused with `CANCELLATION_NOT_ALLOWED`.
  bool get isCancellable => status == 'booked';

  static Appointment? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    final id = json['id'];

    if (id is! int) {
      return null;
    }

    return Appointment(
      id: id,
      status: json['status'] is String ? json['status'] as String : '',
      clinic: Clinic.tryParse(json['clinic']),
      session: AppointmentSession.tryParse(json['session']),
      bookingChannel: json['booking_channel'] is String
          ? json['booking_channel'] as String
          : null,
      attendeeName:
          json['attendee_name'] is String ? json['attendee_name'] as String : null,
      queueNumber: json['queue_number'] is int ? json['queue_number'] as int : null,
      expectedTime:
          json['expected_time'] is String ? json['expected_time'] as String : null,
      cancellationReason: json['cancellation_reason'] is String
          ? json['cancellation_reason'] as String
          : null,
      sessionState: SessionState.tryParse(json['session_state']),
    );
  }

  /// Convenience for the Home card: where the appointment takes place.
  Governorate? get governorate => clinic?.governorate;
}
