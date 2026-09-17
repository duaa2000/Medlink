import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:scrmedlink/core/constants/api_error_codes.dart';
import 'package:scrmedlink/core/network/api_client.dart';
import 'package:scrmedlink/core/network/api_result.dart';
import 'package:scrmedlink/core/storage/secure_token_storage.dart';
import 'package:scrmedlink/models/auth_tokens.dart';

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
  Future<void> save(AuthTokens tokens) async {
    accessToken = tokens.accessToken;
    refreshToken = tokens.refreshToken;
  }

  @override
  Future<void> clear() async {
    accessToken = null;
    refreshToken = null;
  }
}

ApiClient _clientReturning(
  String body, {
  int status = 200,
  _FakeTokenStorage? storage,
  void Function(http.Request request)? onRequest,
}) {
  return ApiClient(
    tokenStorage: storage ?? _FakeTokenStorage(),
    httpClient: MockClient((request) async {
      onRequest?.call(request);

      return http.Response(
        body,
        status,
        headers: {'content-type': 'application/json'},
      );
    }),
  );
}

void main() {
  group('getEnveloped', () {
    test('unwraps data on success', () async {
      final client = _clientReturning(
        jsonEncode({
          'success': true,
          'message': null,
          'data': {'id': 7, 'full_name': 'د. ليلى حداد'},
          'errors': null,
        }),
      );

      final result = await client.getEnveloped('https://api.test/v1/doctors/7');

      expect(result, isA<ApiSuccess<Map<String, dynamic>>>());
      expect((result as ApiSuccess).data['id'], 7);
    });

    test('keeps items and pagination together for list payloads', () async {
      final client = _clientReturning(
        jsonEncode({
          'success': true,
          'message': null,
          'data': {
            'items': [
              {'id': 1},
            ],
            'pagination': {'has_more': true},
          },
          'errors': null,
        }),
      );

      final result = await client.getEnveloped('https://api.test/v1/doctors');
      final data = (result as ApiSuccess).data;

      expect(data['items'], hasLength(1));
      expect((data['pagination'] as Map)['has_more'], isTrue);
    });

    test('appends query parameters', () async {
      Uri? requested;

      final client = _clientReturning(
        jsonEncode({
          'success': true,
          'message': null,
          'data': {'items': <dynamic>[]},
          'errors': null,
        }),
        onRequest: (request) => requested = request.url,
      );

      await client.getEnveloped(
        'https://api.test/v1/doctors',
        query: {'q': 'ليلى', 'page': '2'},
      );

      expect(requested?.queryParameters['q'], 'ليلى');
      expect(requested?.queryParameters['page'], '2');
    });

    test('an envelope route that returns no envelope is a failure', () async {
      final client = _clientReturning('<html>gateway</html>');

      final result = await client.getEnveloped('https://api.test/v1/doctors');

      expect(
        (result as ApiError).failure.kind,
        ApiFailureKind.unexpected,
      );
    });
  });

  group('error codes', () {
    Future<ApiFailure> failureFor(String code, int status) async {
      final client = _clientReturning(
        jsonEncode({
          'success': false,
          'message': 'رسالة',
          'data': null,
          'errors': {'code': code, 'details': <String, dynamic>{}},
        }),
        status: status,
        // Refresh must not be attempted, otherwise a 401 would retry.
        storage: _FakeTokenStorage(),
      );

      final result = await client.getEnveloped(
        'https://api.test/v1/patient/visits',
        refreshOnUnauthorized: false,
      );

      return (result as ApiError).failure;
    }

    test('PHONE_NOT_VERIFIED ends the session', () async {
      final failure = await failureFor(ApiErrorCodes.phoneNotVerified, 403);

      expect(failure.kind, ApiFailureKind.forbidden);
      expect(failure.isSessionOver, isTrue);
      expect(failure.code, ApiErrorCodes.phoneNotVerified);
    });

    test('CANCELLATION_NOT_ALLOWED keeps its code and does not end the session',
        () async {
      final failure =
          await failureFor(ApiErrorCodes.cancellationNotAllowed, 409);

      expect(failure.code, ApiErrorCodes.cancellationNotAllowed);
      expect(failure.isSessionOver, isFalse);
    });

    test('VALIDATION_FAILED maps to the validation kind', () async {
      final failure = await failureFor(ApiErrorCodes.validationFailed, 422);

      expect(failure.kind, ApiFailureKind.validation);
    });

    test('RATE_LIMITED maps to the rate-limited kind', () async {
      final failure = await failureFor(ApiErrorCodes.rateLimited, 429);

      expect(failure.kind, ApiFailureKind.rateLimited);
    });

    test('details become field errors', () async {
      final client = _clientReturning(
        jsonEncode({
          'success': false,
          'message': 'فشل التحقق',
          'data': null,
          'errors': {
            'code': ApiErrorCodes.validationFailed,
            'details': {
              'reason': ['السبب طويل جدًا'],
            },
          },
        }),
        status: 422,
      );

      final result =
          await client.postEnveloped('https://api.test/v1/patient/visits/1/cancel');
      final failure = (result as ApiError).failure;

      expect(failure.errorsFor('reason'), ['السبب طويل جدًا']);
      expect(failure.serverMessage, 'السبب طويل جدًا');
    });
  });

  group('legacy flat endpoints', () {
    test('getJson still returns the body unwrapped and uneveloped', () async {
      final client = _clientReturning(jsonEncode({'id': 501, 'phone': '+963'}));

      final result = await client.getJson('https://api.test/patient/me');

      expect((result as ApiSuccess).data['id'], 501);
    });

    test('a flat error keeps mapping by status, with no code', () async {
      final client = _clientReturning(
        jsonEncode({'message': 'غير مصرح'}),
        status: 403,
      );

      final failure =
          ((await client.getJson('https://api.test/patient/me')) as ApiError)
              .failure;

      expect(failure.kind, ApiFailureKind.forbidden);
      expect(failure.code, isNull);
    });
  });
}
