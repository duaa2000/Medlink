import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:scrmedlink/controllers/booking_controller.dart';
import 'package:scrmedlink/core/network/api_client.dart';
import 'package:scrmedlink/core/network/api_result.dart';
import 'package:scrmedlink/core/storage/secure_token_storage.dart';
import 'package:scrmedlink/core/utils/clinic_formatters.dart';
import 'package:scrmedlink/core/utils/date_formatters.dart';
import 'package:scrmedlink/models/appointment.dart';
import 'package:scrmedlink/models/auth_tokens.dart';
import 'package:scrmedlink/models/availability.dart';
import 'package:scrmedlink/services/availability_service.dart';
import 'package:scrmedlink/services/booking_service.dart';

/// Never touches platform secure storage, so these run headless.
class _FakeTokenStorage extends SecureTokenStorage {
  String? accessToken = 'access';
  String? refreshToken = 'refresh';

  @override
  Future<String?> readAccessToken() async => accessToken;

  @override
  Future<String?> readRefreshToken() async => refreshToken;

  @override
  Future<bool> hasStoredCredentials() async => accessToken != null;

  @override
  Future<void> save(AuthTokens tokens) async {}

  @override
  Future<void> clear() async {}
}

/// A window exactly as `GET /api/v1/patient/clinics/{clinic}/availability`
/// serialises one (PATIENT_API_DOCS §7.3).
Map<String, dynamic> availabilityJson() => {
      'clinic_id': 45,
      'timezone': 'Asia/Damascus',
      'capacity_basis': 'advance',
      'window_days': 7,
      'calendar_cap_date': '2027-02-19',
      'no_availability': false,
      'days': [
        {
          'date': '2026-08-23',
          'day_of_week': 'sunday',
          'sessions': [
            {
              'session_visit_id': 812,
              'start_time': '09:00',
              'end_time': '13:00',
              'advance_booking_quota': 12,
              'remaining_capacity': 4,
              'accepting_bookings': true,
            },
          ],
        },
        {
          'date': '2026-08-25',
          'day_of_week': 'tuesday',
          'sessions': [
            {
              'session_visit_id': null,
              'start_time': '16:00',
              'end_time': '20:00',
              'advance_booking_quota': 10,
              'remaining_capacity': 10,
              'accepting_bookings': true,
            },
          ],
        },
      ],
    };

/// A single date's detail exactly as `GET .../availability/{date}` serialises
/// one (PATIENT_API_DOCS §7.4) — `session_visit_id` is always a real integer
/// here, unlike §7.3.
Map<String, dynamic> dateAvailabilityJson({
  bool acceptingAdvance = true,
  bool dailyEnabled = false,
  bool dailyOpenNow = false,
  int sessionVisitId = 900,
  String date = '2026-08-26',
}) {
  return {
    'date': date,
    'day_of_week': 'wednesday',
    'sessions': [
      {
        'session_visit_id': sessionVisitId,
        'start_time': '09:00',
        'end_time': '13:00',
        'status': 'open',
        'remaining_capacity': acceptingAdvance ? 5 : 0,
        'accepting_bookings': acceptingAdvance,
        'daily_booking': {
          'enabled': dailyEnabled,
          'opens_at': null,
          'has_opened': dailyOpenNow,
          'closes_at': null,
          'is_open_now': dailyOpenNow,
          'undetermined': <dynamic>[],
        },
      },
    ],
  };
}

/// A created visit exactly as `POST /api/v1/patient/visits` returns one on
/// `201` (PATIENT_API_DOCS §7.8) — same `VisitResource` shape as everywhere
/// else, with `clinic`/`session` unset.
Map<String, dynamic> createdVisitJson({
  int id = 9001,
  int? queueNumber = 7,
  String? expectedTime = '2026-08-26T11:45:00+03:00',
}) {
  return {
    'id': id,
    'session_visit_id': 900,
    'status': 'booked',
    'booking_channel': 'advance',
    'attendee_name': null,
    'queue_number': queueNumber,
    'expected_time': expectedTime,
    'booked_at': '2026-08-21T10:14:02+03:00',
  };
}

/// Fakes the three endpoints a booking attempt touches: the day-list window
/// (§7.3), one date's detail (§7.4), and booking creation (§7.8). Captures
/// the last `POST` body and headers so a test can assert on them.
class _BookingBackend {
  _BookingBackend({
    required this.windowJson,
    required this.dateJson,
    this.bookingResponseJson,
    this.bookingStatusCode = 201,
  });

  final Map<String, dynamic> windowJson;
  final Map<String, dynamic> dateJson;
  final Map<String, dynamic>? bookingResponseJson;
  final int bookingStatusCode;

  int bookingCallCount = 0;
  Map<String, dynamic>? lastBookingBody;
  Map<String, String>? lastBookingHeaders;

  late final ApiClient _apiClient = ApiClient(
    tokenStorage: _FakeTokenStorage(),
    httpClient: MockClient((request) async {
      if (request.method == 'POST' && request.url.path.endsWith('/visits')) {
        bookingCallCount++;
        lastBookingBody = jsonDecode(request.body) as Map<String, dynamic>;
        lastBookingHeaders = request.headers;

        final succeeded = bookingStatusCode < 300;

        return http.Response(
          jsonEncode({
            'success': succeeded,
            'message': succeeded ? 'تم تأكيد الحجز.' : 'فشل الحجز.',
            'data': succeeded ? bookingResponseJson : null,
            'errors': succeeded
                ? null
                : {'code': 'CONFLICT', 'details': <String, dynamic>{}},
          }),
          bookingStatusCode,
          headers: {'content-type': 'application/json'},
        );
      }

      final isDateDetail = RegExp(r'/availability/\d{4}-\d{2}-\d{2}$')
          .hasMatch(request.url.path);

      return http.Response(
        jsonEncode({
          'success': true,
          'message': null,
          'data': isDateDetail ? dateJson : windowJson,
          'errors': null,
        }),
        200,
        headers: {'content-type': 'application/json'},
      );
    }),
  );

  AvailabilityService get availabilityService =>
      AvailabilityService(apiClient: _apiClient);

  BookingService get bookingService => BookingService(apiClient: _apiClient);
}

void main() {
  group('AvailabilityWindow.tryParse', () {
    test('parses the documented payload, nearest day first', () {
      final window = AvailabilityWindow.tryParse(availabilityJson())!;

      expect(window.windowDays, 7);
      expect(window.noAvailability, isFalse);
      expect(window.days, hasLength(2));
      expect(window.days.first.date, '2026-08-23');
      expect(window.days.first.sessions.single.remainingCapacity, 4);
    });

    test('an unmaterialised session keeps a null id rather than a fabricated one',
        () {
      final window = AvailabilityWindow.tryParse(availabilityJson())!;

      expect(window.days[1].sessions.single.sessionVisitId, isNull);
    });

    test('no_availability: true with an empty list is not an error', () {
      final window = AvailabilityWindow.tryParse({
        'window_days': 7,
        'no_availability': true,
        'days': <dynamic>[],
      })!;

      expect(window.noAvailability, isTrue);
      expect(window.days, isEmpty);
    });

    test('returns null for a payload with no recognisable shape', () {
      expect(AvailabilityWindow.tryParse('not a map'), isNull);
    });
  });

  group('DateAvailability.tryParse', () {
    test('session_visit_id is always a real int, per §7.4', () {
      final availability = DateAvailability.tryParse(dateAvailabilityJson())!;

      expect(availability.sessions.single.sessionVisitId, 900);
    });

    test('a session missing session_visit_id fails to parse rather than '
        'fabricating one', () {
      final json = dateAvailabilityJson();
      (json['sessions'] as List).cast<Map<String, dynamic>>().first
          .remove('session_visit_id');

      final availability = DateAvailability.tryParse(json)!;

      expect(availability.sessions, isEmpty);
    });

    test('acceptingAdvanceSession is null when no session accepts', () {
      final availability = DateAvailability.tryParse(
        dateAvailabilityJson(acceptingAdvance: false),
      )!;

      expect(availability.acceptingAdvanceSession, isNull);
    });

    test('acceptingDailySession requires is_open_now, not just has_opened', () {
      final enabledNotOpen = DateAvailability.tryParse(
        dateAvailabilityJson(dailyEnabled: true, dailyOpenNow: false),
      )!;
      final open = DateAvailability.tryParse(
        dateAvailabilityJson(dailyEnabled: true, dailyOpenNow: true),
      )!;

      expect(enabledNotOpen.acceptingDailySession, isNull);
      expect(open.acceptingDailySession?.sessionVisitId, 900);
    });
  });

  group('ClinicFormatters.formatTimeLong', () {
    test('spells out the period in full, unlike formatTime', () {
      expect(ClinicFormatters.formatTimeLong('09:00'), '9:00 صباحاً');
      expect(ClinicFormatters.formatTimeLong('13:05'), '1:05 مساءً');
      expect(ClinicFormatters.formatTime('13:05'), '1:05 م');
    });
  });

  group('DateFormatters', () {
    test('weekdayAndDay renders the Arabic weekday and month', () {
      // 2026-08-23 is a Sunday.
      expect(DateFormatters.weekdayAndDay('2026-08-23'), 'الأحد، 23 أغسطس');
    });

    test('dayAndMonth omits the weekday', () {
      expect(DateFormatters.dayAndMonth('2026-08-23'), '23 أغسطس');
    });

    test('monthAndYear is used for the day-list header', () {
      expect(DateFormatters.monthAndYear('2026-08-23'), 'أغسطس 2026');
    });

    test('arabicDayOfWeek translates the API enum', () {
      expect(DateFormatters.arabicDayOfWeek('sunday'), 'الأحد');
      expect(DateFormatters.arabicDayOfWeek('thursday'), 'الخميس');
    });

    test('an unparseable date falls back to the raw string rather than crashing',
        () {
      expect(DateFormatters.weekdayAndDay('not-a-date'), 'not-a-date');
    });

    test('isoDatePart and isoTimePart split an expected_time value', () {
      const value = '2026-08-26T11:45:00+03:00';

      expect(DateFormatters.isoDatePart(value), '2026-08-26');
      expect(DateFormatters.isoTimePart(value), '11:45');
    });

    test('minutesUntil is a real instant comparison, not string math', () {
      final soon = DateTime.now().add(const Duration(minutes: 10)).toUtc();

      expect(
        DateFormatters.minutesUntil(soon.toIso8601String()),
        inInclusiveRange(8, 10),
      );
    });
  });

  group('BookingController — day selection', () {
    test(
        'defaults to advance mode with the nearest day pre-selected, and no '
        'candidate before loading', () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      expect(controller.mode.value, BookingMode.advance);
      expect(controller.hasCandidate, isFalse);

      await controller.load();

      expect(controller.selectedDate.value, '2026-08-23');
      expect(controller.hasCandidate, isTrue);

      controller.dispose();
    });

    test('the daily option only becomes a candidate once the window is open '
        'right now', () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(dailyEnabled: true, dailyOpenNow: true),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();

      expect(controller.isDailyBookingOpen.value, isTrue);

      controller.selectMode(BookingMode.daily);

      expect(controller.hasCandidate, isTrue);

      controller.dispose();
    });

    test('enabled but not yet open does not count as available', () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(dailyEnabled: true, dailyOpenNow: false),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();

      expect(controller.isDailyBookingOpen.value, isFalse);

      controller.dispose();
    });

    test(
        'switching back to advance after the daily window closes falls back '
        'to the day list, not a dead end', () async {
      final closedBackend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(dailyEnabled: true, dailyOpenNow: false),
      );
      final closedController = BookingController(
        clinicId: 45,
        availabilityService: closedBackend.availabilityService,
        bookingService: closedBackend.bookingService,
      );

      closedController.selectMode(BookingMode.daily);
      await closedController.load();

      expect(closedController.mode.value, BookingMode.advance);
      expect(closedController.hasCandidate, isTrue);

      closedController.dispose();
    });

    test('selecting a manual date is only a candidate while it is in the window',
        () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();
      controller.selectDate('2026-08-25');

      expect(controller.selectedDay?.dayOfWeek, 'tuesday');
      expect(controller.hasCandidate, isTrue);

      controller.dispose();
    });
  });

  group('BookingController.confirmBooking', () {
    test('resolves the real session_visit_id from §7.4 and submits it, not '
        "the (possibly null) id from §7.3's window", () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(sessionVisitId: 555),
        bookingResponseJson: createdVisitJson(),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();
      controller.selectDate('2026-08-25'); // §7.3 reports this one's id as null
      final result = await controller.confirmBooking(attendeeName: 'شخص آخر');

      expect(result, isA<ApiSuccess<Appointment>>());
      expect(backend.lastBookingBody?['session_visit_id'], 555);
      expect(backend.lastBookingBody?['attendee_name'], 'شخص آخر');

      controller.dispose();
    });

    test('omits attendee_name when booking for the account holder', () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(),
        bookingResponseJson: createdVisitJson(),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();
      await controller.confirmBooking();

      expect(backend.lastBookingBody?.containsKey('attendee_name'), isFalse);

      controller.dispose();
    });

    test('sends the same Idempotency-Key on every call, never regenerating it',
        () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(),
        bookingResponseJson: createdVisitJson(),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();
      await controller.confirmBooking();
      final firstKey = backend.lastBookingHeaders!['Idempotency-Key'];

      await controller.confirmBooking(); // a patient retrying after a failure
      final secondKey = backend.lastBookingHeaders!['Idempotency-Key'];

      expect(firstKey, isNotNull);
      expect(firstKey, secondKey);
      expect(backend.bookingCallCount, 2);

      controller.dispose();
    });

    test('never calls the service without a candidate', () async {
      final backend = _BookingBackend(
        windowJson: {
          'window_days': 0,
          'no_availability': true,
          'days': <dynamic>[],
        },
        dateJson: dateAvailabilityJson(dailyEnabled: false, dailyOpenNow: false),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();
      final result = await controller.confirmBooking();

      expect(result, isA<ApiError<Appointment>>());
      expect(backend.bookingCallCount, 0);

      controller.dispose();
    });

    test('a session that lost its capacity between load and confirm is a '
        'clear failure, not a stale submission', () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        // Loaded while accepting; confirm re-checks and finds it is not.
        dateJson: dateAvailabilityJson(acceptingAdvance: false),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();
      final result = await controller.confirmBooking();

      expect(result, isA<ApiError<Appointment>>());
      expect(backend.bookingCallCount, 0);

      controller.dispose();
    });

    test('toggles isSubmitting around the call', () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(),
        bookingResponseJson: createdVisitJson(),
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();

      expect(controller.isSubmitting.value, isFalse);
      final pending = controller.confirmBooking();
      expect(controller.isSubmitting.value, isTrue);
      await pending;
      expect(controller.isSubmitting.value, isFalse);

      controller.dispose();
    });

    test('a CONFLICT (session full) surfaces as a failure, not a fabricated '
        'success', () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(),
        bookingStatusCode: 409,
      );
      final controller = BookingController(
        clinicId: 45,
        availabilityService: backend.availabilityService,
        bookingService: backend.bookingService,
      );

      await controller.load();
      final result = await controller.confirmBooking();

      expect(result, isA<ApiError<Appointment>>());

      controller.dispose();
    });
  });

  group('BookingService.submitBooking', () {
    test('posts to /patient/visits with the Idempotency-Key header and '
        'parses the created appointment', () async {
      final backend = _BookingBackend(
        windowJson: availabilityJson(),
        dateJson: dateAvailabilityJson(),
        bookingResponseJson: createdVisitJson(queueNumber: 12),
      );

      final result = await backend.bookingService.submitBooking(
        sessionVisitId: 900,
        idempotencyKey: 'test-key-123',
      );

      expect(result, isA<ApiSuccess<Appointment>>());
      expect((result as ApiSuccess).data.queueNumber, 12);
      expect(backend.lastBookingHeaders?['Idempotency-Key'], 'test-key-123');
      expect(backend.lastBookingBody?['session_visit_id'], 900);
    });
  });
}
