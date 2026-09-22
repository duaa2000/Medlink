import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:scrmedlink/controllers/home_controller.dart';
import 'package:scrmedlink/core/network/api_client.dart';
import 'package:scrmedlink/core/storage/secure_token_storage.dart';
import 'package:scrmedlink/models/auth_tokens.dart';
import 'package:scrmedlink/services/appointment_service.dart';
import 'package:scrmedlink/services/doctor_service.dart';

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

Map<String, dynamic> visitJson({
  required int id,
  required String sessionDate,
  String status = 'booked',
}) {
  return {
    'id': id,
    'clinic': null,
    'session': {
      'session_date': sessionDate,
      'start_time': '09:00',
      'end_time': '13:00',
      'status': 'open',
    },
    'status': status,
    'booking_channel': 'advance',
    'attendee_name': null,
    'queue_number': 1,
    'expected_time': null,
    'booked_at': '2026-08-16T10:22:41+03:00',
    'checked_in_at': null,
    'cancellation_reason': null,
  };
}

/// Serves a fixed list from `GET /patient/visits` and records `POST
/// .../cancel` calls, so `HomeController` can be exercised against a real
/// `AppointmentService` without touching the network.
class _HomeBackend {
  _HomeBackend(this.visits);

  final List<Map<String, dynamic>> visits;

  int cancelCallCount = 0;
  int? lastCancelledId;

  late final ApiClient _apiClient = ApiClient(
    tokenStorage: _FakeTokenStorage(),
    httpClient: MockClient((request) async {
      if (request.method == 'POST' && request.url.path.contains('/cancel')) {
        cancelCallCount++;
        lastCancelledId =
            int.tryParse(RegExp(r'/visits/(\d+)/cancel').firstMatch(request.url.path)?.group(1) ?? '');

        return http.Response(
          jsonEncode({
            'success': true,
            'message': 'تم إلغاء الموعد.',
            'data': {
              'id': lastCancelledId,
              'status': 'cancelled',
              'cancellation_reason': null,
              'cancelled_on_appointment_day': false,
            },
            'errors': null,
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      }

      return http.Response(
        jsonEncode({
          'success': true,
          'message': null,
          'data': {
            'items': visits,
            'pagination': {
              'current_page': 1,
              'per_page': 50,
              'total': visits.length,
              'last_page': 1,
              'has_more': false,
            },
          },
          'errors': null,
        }),
        200,
        headers: {'content-type': 'application/json'},
      );
    }),
  );

  HomeController buildController() {
    return HomeController(
      // Doctors are irrelevant here; an empty public search keeps
      // loadHomeData's parallel call cheap.
      doctorService: DoctorService(apiClient: _apiClient),
      appointmentService: AppointmentService(apiClient: _apiClient),
    );
  }
}

void main() {
  group('HomeController.refreshUpcomingAppointments', () {
    test('holds every active appointment, not just the nearest one', () async {
      final backend = _HomeBackend([
        visitJson(id: 1, sessionDate: '2026-09-01'),
        visitJson(id: 2, sessionDate: '2026-08-28'),
      ]);
      final controller = backend.buildController();

      await controller.refreshUpcomingAppointments();

      expect(controller.upcomingAppointments, hasLength(2));
    });

    test('sorts nearest session first regardless of API order', () async {
      final backend = _HomeBackend([
        visitJson(id: 1, sessionDate: '2026-09-05'), // furthest
        visitJson(id: 2, sessionDate: '2026-08-28'), // nearest
        visitJson(id: 3, sessionDate: '2026-09-01'), // middle
      ]);
      final controller = backend.buildController();

      await controller.refreshUpcomingAppointments();

      expect(
        controller.upcomingAppointments.map((a) => a.id).toList(),
        [2, 3, 1],
      );
    });

    test('an appointment with no session date sorts last, not first', () async {
      final json = visitJson(id: 1, sessionDate: '2026-09-01');
      json['session'] = null; // no session relation loaded

      final backend = _HomeBackend([
        json,
        visitJson(id: 2, sessionDate: '2026-08-28'),
      ]);
      final controller = backend.buildController();

      await controller.refreshUpcomingAppointments();

      expect(
        controller.upcomingAppointments.map((a) => a.id).toList(),
        [2, 1],
      );
    });

    test('a failure clears the list rather than leaving stale cards', () async {
      final controller = HomeController(
        doctorService: DoctorService(),
        appointmentService: AppointmentService(
          apiClient: ApiClient(
            tokenStorage: _FakeTokenStorage(),
            httpClient: MockClient(
              (request) async => http.Response('', 500),
            ),
          ),
        ),
      );

      await controller.refreshUpcomingAppointments();

      expect(controller.upcomingAppointments, isEmpty);
    });
  });

  group('HomeController.cancelAppointment', () {
    test('cancels exactly the requested appointment', () async {
      final backend = _HomeBackend([
        visitJson(id: 1, sessionDate: '2026-09-01'),
        visitJson(id: 2, sessionDate: '2026-08-28'),
      ]);
      final controller = backend.buildController();

      final failure = await controller.cancelAppointment(2);

      expect(failure, isNull);
      expect(backend.lastCancelledId, 2);
      expect(backend.cancelCallCount, 1);
    });

    test('refreshes the list after cancelling, so the card reflects reality',
        () async {
      final backend = _HomeBackend([
        visitJson(id: 1, sessionDate: '2026-08-28'),
      ]);
      final controller = backend.buildController();

      await controller.refreshUpcomingAppointments();
      expect(controller.upcomingAppointments, hasLength(1));

      // After cancelling, the backend's next list response no longer includes
      // it (cancelled visits are excluded by the real endpoint) — simulate
      // that by swapping the fixture the mock serves.
      backend.visits.clear();
      await controller.cancelAppointment(1);

      expect(controller.upcomingAppointments, isEmpty);
    });

    test('a second call while one is already cancelling is a no-op', () async {
      final backend = _HomeBackend([
        visitJson(id: 1, sessionDate: '2026-08-28'),
        visitJson(id: 2, sessionDate: '2026-09-01'),
      ]);
      final controller = backend.buildController();

      final first = controller.cancelAppointment(1);
      final second = await controller.cancelAppointment(2);

      expect(second, isNull);
      await first;

      expect(backend.cancelCallCount, 1);
      expect(backend.lastCancelledId, 1);
    });
  });
}
