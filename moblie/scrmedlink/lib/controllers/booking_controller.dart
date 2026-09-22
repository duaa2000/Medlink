import 'dart:math';

import 'package:get/get.dart';

import '../core/network/api_result.dart';
import '../core/utils/date_formatters.dart';
import '../models/appointment.dart';
import '../models/availability.dart';
import '../services/availability_service.dart';
import '../services/booking_service.dart';

/// The two ways to pick a slot on the booking screen, named after the same
/// `booking_channel` values the backend classifies a visit by.
enum BookingMode {
  /// Same-day booking. Only offered while the clinic's Daily window is
  /// genuinely open right now for one of today's sessions.
  daily,

  /// An Advance booking for any bookable day the clinic still has Advance
  /// capacity for.
  advance,
}

/// Owns the state of one booking attempt for one clinic.
///
/// Scoped to a single [BookingScreen] visit rather than a permanent singleton
/// like `HomeController`: nothing here should survive after the patient leaves
/// the screen, and a fresh attempt should always start from a fresh load. Call
/// [dispose] when the screen is torn down.
class BookingController {
  BookingController({
    required this.clinicId,
    AvailabilityService? availabilityService,
    BookingService? bookingService,
  })  : _availabilityService = availabilityService ?? AvailabilityService(),
        _bookingService = bookingService ?? BookingService(),
        _idempotencyKey = _generateIdempotencyKey();

  final int clinicId;
  final AvailabilityService _availabilityService;
  final BookingService _bookingService;

  /// Generated once per booking attempt (i.e. once per screen visit) and
  /// reused across every `confirmBooking` call for that attempt — including a
  /// retry after a failure — never regenerated per call (PATIENT_API_DOCS §3).
  final String _idempotencyKey;

  final RxBool isLoading = false.obs;
  final RxnString errorMessage = RxnString();
  final Rxn<AvailabilityWindow> window = Rxn<AvailabilityWindow>();

  final RxBool isDailyBookingOpen = false.obs;

  final Rx<BookingMode> mode = BookingMode.advance.obs;
  final RxnString selectedDate = RxnString();

  final RxBool isSubmitting = false.obs;

  /// Loads the Advance-booking day list and today's Daily-window state
  /// together; neither depends on the other.
  Future<void> load() async {
    await Future.wait([_loadAvailableDays(), _loadDailyBookingStatus()]);
  }

  Future<void> _loadAvailableDays() async {
    isLoading.value = true;
    errorMessage.value = null;

    final result = await _availabilityService.fetchAvailableDays(clinicId);

    isLoading.value = false;

    switch (result) {
      case ApiSuccess(data: final availabilityWindow):
        window.value = availabilityWindow;
        _ensureDateSelected();

      case ApiError(failure: final failure):
        window.value = null;
        errorMessage.value = switch (failure.kind) {
          ApiFailureKind.network =>
            'لا يوجد اتصال بالإنترنت، يرجى المحاولة مرة أخرى',
          ApiFailureKind.server => 'الخدمة غير متاحة حاليًا، حاول مرة أخرى',
          _ => failure.serverMessage ?? 'تعذر تحميل المواعيد المتاحة',
        };
    }
  }

  /// A failure here only hides the "احجز موعد يومي" option; it must not block
  /// the Advance-booking flow the rest of the screen offers.
  Future<void> _loadDailyBookingStatus() async {
    final result =
        await _availabilityService.fetchDateAvailability(clinicId, DateFormatters.todayIso());

    isDailyBookingOpen.value = switch (result) {
      ApiSuccess(data: final availability) =>
        availability.acceptingDailySession != null,
      ApiError() => false,
    };

    // The option just disappeared under a patient who had it selected.
    if (!isDailyBookingOpen.value && mode.value == BookingMode.daily) {
      mode.value = BookingMode.advance;
    }
  }

  List<AvailabilityDay> get availableDays => window.value?.days ?? const [];

  AvailabilityDay? get selectedDay {
    final date = selectedDate.value;

    if (date == null) {
      return null;
    }

    for (final day in availableDays) {
      if (day.date == date) {
        return day;
      }
    }

    return null;
  }

  void selectMode(BookingMode newMode) => mode.value = newMode;

  void selectDate(String date) => selectedDate.value = date;

  /// Defaults the day list to its nearest (first) entry, matching the approved
  /// design, which shows a day already highlighted before the patient taps
  /// anything. Re-applied after every reload, since a previously selected date
  /// may no longer be in a fresh window.
  void _ensureDateSelected() {
    if (availableDays.any((day) => day.date == selectedDate.value)) {
      return;
    }

    selectedDate.value = availableDays.isEmpty ? null : availableDays.first.date;
  }

  /// Whether "تأكيد الحجز" has something concrete to act on for the current
  /// mode.
  bool get hasCandidate => switch (mode.value) {
        BookingMode.daily => isDailyBookingOpen.value,
        BookingMode.advance => selectedDay != null,
      };

  /// The date targeted by the current mode.
  String get _targetDate =>
      mode.value == BookingMode.daily ? DateFormatters.todayIso() : selectedDay!.date;

  /// Submits the currently selected candidate.
  ///
  /// Re-resolves the real `session_visit_id` from §7.4 immediately before
  /// submitting, rather than trusting a value fetched during [load] — capacity
  /// and the Daily window change continuously, so this is the freshest truth
  /// available and matches PATIENT_API_DOCS §7.8's own guidance to always
  /// source the id from this endpoint.
  Future<ApiResult<Appointment>> confirmBooking({String? attendeeName}) async {
    if (!hasCandidate) {
      return const ApiError(ApiFailure(kind: ApiFailureKind.unexpected));
    }

    isSubmitting.value = true;

    try {
      final targetMode = mode.value;
      final availabilityResult =
          await _availabilityService.fetchDateAvailability(clinicId, _targetDate);

      switch (availabilityResult) {
        case ApiError(failure: final failure):
          return ApiError(failure);

        case ApiSuccess(data: final availability):
          final session = targetMode == BookingMode.daily
              ? availability.acceptingDailySession
              : availability.acceptingAdvanceSession;

          if (session == null) {
            // Capacity or the Daily window moved between load and confirm.
            return const ApiError(
              ApiFailure(
                kind: ApiFailureKind.unexpected,
                message: 'لم يعد هذا الموعد متاحًا، يرجى اختيار موعد آخر',
              ),
            );
          }

          return await _bookingService.submitBooking(
            sessionVisitId: session.sessionVisitId,
            idempotencyKey: _idempotencyKey,
            attendeeName: attendeeName,
          );
      }
    } finally {
      isSubmitting.value = false;
    }
  }

  void dispose() {
    isLoading.close();
    errorMessage.close();
    window.close();
    isDailyBookingOpen.close();
    mode.close();
    selectedDate.close();
    isSubmitting.close();
  }

  static String _generateIdempotencyKey() {
    final random = Random.secure();
    final bytes = List<int>.generate(16, (_) => random.nextInt(256));
    final hex = bytes.map((byte) => byte.toRadixString(16).padLeft(2, '0')).join();

    return 'booking-$hex';
  }
}
