import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:scrmedlink/controllers/queue_tracking_controller.dart';
import 'package:scrmedlink/core/network/api_client.dart';
import 'package:scrmedlink/core/network/api_result.dart';
import 'package:scrmedlink/core/storage/secure_token_storage.dart';
import 'package:scrmedlink/models/appointment.dart';
import 'package:scrmedlink/models/auth_tokens.dart';
import 'package:scrmedlink/services/appointment_service.dart';
import 'package:scrmedlink/services/patient_event_stream_manager.dart';

/// These tests exercise the REST-polling fallback in isolation, not the SSE
/// stream — a real [PatientEventStreamManager] would mint a ticket over the
/// platform's secure-storage channel, which plain `test()` (unlike
/// `testWidgets()`) never initializes. [start] is a no-op, so
/// [QueueTrackingController] falls back to its poll timer exactly as before
/// this collaborator existed.
class _NoopEventStreamManager extends PatientEventStreamManager {
  @override
  void start() {}
}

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
  int id = 9001,
  String status = 'booked',
  int? queueNumber = 7,
  String? expectedTime = '2026-08-26T11:45:00+03:00',
}) {
  return {
    'id': id,
    'status': status,
    'clinic': null,
    'session': null,
    'booking_channel': 'advance',
    'attendee_name': null,
    'queue_number': queueNumber,
    'expected_time': expectedTime,
    'booked_at': '2026-08-21T10:14:02+03:00',
    'checked_in_at': null,
    'cancellation_reason': null,
  };
}

/// Returns [responses] in order, one per `GET /visits/{id}` call, repeating
/// the last one once exhausted — enough to simulate a poll picking up a
/// server-side change on a later call.
AppointmentService _serviceReturning(List<Map<String, dynamic>?> responses) {
  var callIndex = 0;

  final httpClient = MockClient((request) async {
    final json = responses[callIndex < responses.length ? callIndex : responses.length - 1];
    callIndex++;

    if (json == null) {
      return http.Response(
        jsonEncode({
          'success': false,
          'message': 'الخدمة غير متاحة',
          'data': null,
          'errors': {'code': 'SERVER_ERROR', 'details': <String, dynamic>{}},
        }),
        500,
        headers: {'content-type': 'application/json'},
      );
    }

    return http.Response(
      jsonEncode({'success': true, 'message': null, 'data': json, 'errors': null}),
      200,
      headers: {'content-type': 'application/json'},
    );
  });

  return AppointmentService(
    apiClient: ApiClient(tokenStorage: _FakeTokenStorage(), httpClient: httpClient),
  );
}

void main() {
  group('AppointmentService.fetchAppointment', () {
    test('parses one appointment by id, any status', () async {
      final service = _serviceReturning([visitJson(status: 'in_progress')]);

      final result = await service.fetchAppointment(9001);

      expect(result, isA<ApiSuccess<Appointment>>());
      expect((result as ApiSuccess).data.status, 'in_progress');
    });
  });

  group('QueueTrackingController', () {
    test('start() loads the appointment once', () async {
      final controller = QueueTrackingController(
        appointmentId: 9001,
        appointmentService: _serviceReturning([visitJson(queueNumber: 5)]),
        eventStreamManager: _NoopEventStreamManager(),
      );

      await controller.start();

      expect(controller.isLoading.value, isFalse);
      expect(controller.errorMessage.value, isNull);
      expect(controller.appointment.value?.queueNumber, 5);

      controller.dispose();
    });

    test('a failed first load surfaces a blocking error', () async {
      final controller = QueueTrackingController(
        appointmentId: 9001,
        appointmentService: _serviceReturning([null]),
        eventStreamManager: _NoopEventStreamManager(),
      );

      await controller.start();

      expect(controller.errorMessage.value, isNotNull);
      expect(controller.appointment.value, isNull);

      controller.dispose();
    });

    test('refreshNow picks up a server-side change without a loading flicker '
        'once data already exists', () async {
      final controller = QueueTrackingController(
        appointmentId: 9001,
        appointmentService: _serviceReturning([
          visitJson(queueNumber: 5, expectedTime: '2026-08-26T11:45:00+03:00'),
          visitJson(queueNumber: 5, expectedTime: '2026-08-26T12:00:00+03:00'),
        ]),
        eventStreamManager: _NoopEventStreamManager(),
      );

      await controller.start();
      expect(controller.appointment.value?.expectedTime, '2026-08-26T11:45:00+03:00');

      await controller.refreshNow();
      expect(controller.appointment.value?.expectedTime, '2026-08-26T12:00:00+03:00');

      controller.dispose();
    });

    test('a poll failure after a successful load keeps showing the last good '
        'data instead of blanking the screen', () async {
      final controller = QueueTrackingController(
        appointmentId: 9001,
        appointmentService: _serviceReturning([visitJson(queueNumber: 5), null]),
        eventStreamManager: _NoopEventStreamManager(),
      );

      await controller.start();
      await controller.refreshNow(); // the second, failing response

      expect(controller.appointment.value?.queueNumber, 5);
      expect(controller.errorMessage.value, isNull);

      controller.dispose();
    });
  });
}
