import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;

import '../../models/auth_tokens.dart';
import '../constants/api_constants.dart';
import '../constants/api_error_codes.dart';
import '../storage/secure_token_storage.dart';
import 'api_result.dart';

enum _HttpMethod { get, post }

/// The single place that talks to the Patient API.
///
/// It owns the whole token lifecycle described in the API documentation:
/// attaching the access token, refreshing once on `401`, retrying the original
/// request exactly once, collapsing concurrent refreshes into one call, and
/// deleting credentials when refresh is rejected. Screens must never implement
/// any part of this themselves.
class ApiClient {
  ApiClient({
    required SecureTokenStorage tokenStorage,
    http.Client? httpClient,
  })  : _tokenStorage = tokenStorage,
        _httpClient = httpClient ?? http.Client();

  static const Duration _timeout = Duration(seconds: 20);

  final SecureTokenStorage _tokenStorage;
  final http.Client _httpClient;

  /// In-flight refresh, shared by every request that hit `401` at the same time.
  Future<ApiResult<AuthTokens>>? _refreshOperation;

  /// Invoked once credentials have been deleted because the session is over,
  /// so the app can drop authenticated state and return the patient to Login.
  void Function()? onSessionExpired;

  Future<ApiResult<Map<String, dynamic>>> getJson(
    String url, {
    bool authenticated = true,
    bool refreshOnUnauthorized = true,
  }) {
    return _dispatch(
      _HttpMethod.get,
      url,
      authenticated: authenticated,
      allowRefresh: authenticated && refreshOnUnauthorized,
      enveloped: false,
    );
  }

  /// `GET` on an `/api/v1` route, returning the unwrapped `data` object.
  ///
  /// List endpoints put their payload in `data.items` with `data.pagination`
  /// beside it, so one parser handles both shapes (PATIENT_API_DOCS §4).
  Future<ApiResult<Map<String, dynamic>>> getEnveloped(
    String url, {
    Map<String, String>? query,
    bool authenticated = true,
    bool refreshOnUnauthorized = true,
  }) {
    return _dispatch(
      _HttpMethod.get,
      _withQuery(url, query),
      authenticated: authenticated,
      allowRefresh: authenticated && refreshOnUnauthorized,
      enveloped: true,
    );
  }

  /// `POST` on an `/api/v1` route, returning the unwrapped `data` object.
  ///
  /// [extraHeaders] exists for the one route that needs a header beyond the
  /// standard set: booking creation's required `Idempotency-Key`
  /// (PATIENT_API_DOCS §3, §7.8).
  Future<ApiResult<Map<String, dynamic>>> postEnveloped(
    String url, {
    Map<String, dynamic>? body,
    Map<String, String>? extraHeaders,
    bool authenticated = true,
    bool refreshOnUnauthorized = true,
  }) {
    return _dispatch(
      _HttpMethod.post,
      url,
      body: body,
      extraHeaders: extraHeaders,
      authenticated: authenticated,
      allowRefresh: authenticated && refreshOnUnauthorized,
      enveloped: true,
    );
  }

  String _withQuery(String url, Map<String, String>? query) {
    if (query == null || query.isEmpty) {
      return url;
    }

    return Uri.parse(url).replace(queryParameters: query).toString();
  }

  Future<ApiResult<Map<String, dynamic>>> postJson(
    String url, {
    Map<String, dynamic>? body,
    bool authenticated = false,
    bool refreshOnUnauthorized = true,
  }) {
    return _dispatch(
      _HttpMethod.post,
      url,
      body: body,
      authenticated: authenticated,
      allowRefresh: authenticated && refreshOnUnauthorized,
      enveloped: false,
    );
  }

  Future<ApiResult<Map<String, dynamic>>> _dispatch(
    _HttpMethod method,
    String url, {
    Map<String, dynamic>? body,
    Map<String, String>? extraHeaders,
    required bool authenticated,
    required bool allowRefresh,
    required bool enveloped,
  }) async {
    String? accessToken;

    if (authenticated) {
      accessToken = await _tokenStorage.readAccessToken();

      // A stored refresh token can still revive a session whose access token
      // is already gone, so refresh is attempted before giving up.
      if (accessToken == null) {
        if (!allowRefresh) {
          return const ApiError(ApiFailure.sessionExpired());
        }

        return _refreshThenRetry(
          method,
          url,
          body: body,
          extraHeaders: extraHeaders,
          enveloped: enveloped,
        );
      }
    }

    final http.Response response;

    try {
      response = await _perform(
        method,
        url,
        body: body,
        extraHeaders: extraHeaders,
        accessToken: accessToken,
      );
    } on TimeoutException {
      return const ApiError(ApiFailure.network());
    } on SocketException {
      return const ApiError(ApiFailure.network());
    } on HandshakeException {
      return const ApiError(ApiFailure.network());
    } on http.ClientException {
      return const ApiError(ApiFailure.network());
    }

    if (authenticated && response.statusCode == 401 && allowRefresh) {
      return _refreshThenRetry(
        method,
        url,
        body: body,
        extraHeaders: extraHeaders,
        enveloped: enveloped,
      );
    }

    return enveloped ? _mapEnvelope(response) : _mapResponse(response);
  }

  Future<ApiResult<Map<String, dynamic>>> _refreshThenRetry(
    _HttpMethod method,
    String url, {
    Map<String, dynamic>? body,
    Map<String, String>? extraHeaders,
    required bool enveloped,
  }) async {
    final refreshResult = await _refreshTokens();

    return switch (refreshResult) {
      ApiSuccess<AuthTokens>() => await _dispatch(
          method,
          url,
          body: body,
          extraHeaders: extraHeaders,
          authenticated: true,
          // The original request is retried exactly once.
          allowRefresh: false,
          enveloped: enveloped,
        ),
      ApiError<AuthTokens>(failure: final failure) => ApiError(failure),
    };
  }

  /// Collapses parallel refreshes: callers that arrive while a refresh is
  /// running await the same operation instead of starting another one.
  Future<ApiResult<AuthTokens>> _refreshTokens() {
    final inFlight = _refreshOperation;

    if (inFlight != null) {
      return inFlight;
    }

    final operation = _performRefresh();
    _refreshOperation = operation;

    return operation.whenComplete(() {
      if (identical(_refreshOperation, operation)) {
        _refreshOperation = null;
      }
    });
  }

  Future<ApiResult<AuthTokens>> _performRefresh() async {
    final refreshToken = await _tokenStorage.readRefreshToken();

    if (refreshToken == null) {
      await _endSession();

      return const ApiError(ApiFailure.sessionExpired());
    }

    final http.Response response;

    try {
      response = await _perform(
        _HttpMethod.post,
        ApiConstants.refresh,
        body: {'refresh_token': refreshToken},
      );
    } on TimeoutException {
      return const ApiError(ApiFailure.network());
    } on SocketException {
      return const ApiError(ApiFailure.network());
    } on HandshakeException {
      return const ApiError(ApiFailure.network());
    } on http.ClientException {
      return const ApiError(ApiFailure.network());
    }

    if (response.statusCode == 200) {
      final tokens = AuthTokens.tryParse(_decodeJsonObject(response.body));

      if (tokens == null) {
        await _endSession();

        return const ApiError(ApiFailure.sessionExpired());
      }

      await _tokenStorage.save(tokens);

      return ApiSuccess(tokens);
    }

    // A rejected refresh token is terminal: the pair is deleted and the patient
    // must log in again. Temporary failures keep the credentials untouched.
    if (response.statusCode == 401 || response.statusCode == 422) {
      await _endSession();

      return const ApiError(ApiFailure.sessionExpired());
    }

    final mapped = _mapResponse(response);

    return ApiError(
      mapped.failureOrNull ??
          const ApiFailure(kind: ApiFailureKind.unexpected),
    );
  }

  Future<void> _endSession() async {
    await _tokenStorage.clear();
    onSessionExpired?.call();
  }

  Future<http.Response> _perform(
    _HttpMethod method,
    String url, {
    Map<String, dynamic>? body,
    Map<String, String>? extraHeaders,
    String? accessToken,
  }) async {
    final uri = Uri.parse(url);
    final headers = <String, String>{
      'Accept': 'application/json',
      if (body != null) 'Content-Type': 'application/json',
      if (accessToken != null) 'Authorization': 'Bearer $accessToken',
      if (extraHeaders != null) ...extraHeaders,
    };

    final request = switch (method) {
      _HttpMethod.get => _httpClient.get(uri, headers: headers),
      _HttpMethod.post => _httpClient.post(
          uri,
          headers: headers,
          body: body == null ? null : jsonEncode(body),
        ),
    };

    final response = await request.timeout(_timeout);

    // Only the route and status are traced; bodies carry tokens and patient data.
    if (kDebugMode) {
      debugPrint('MedLink API ${method.name.toUpperCase()} '
          '${uri.path} -> ${response.statusCode}');
    }

    return response;
  }

  ApiResult<Map<String, dynamic>> _mapResponse(http.Response response) {
    final status = response.statusCode;
    final json = _decodeJsonObject(response.body);

    if (status >= 200 && status < 300) {
      return ApiSuccess(json ?? const {});
    }

    final kind = switch (status) {
      401 => ApiFailureKind.unauthorized,
      403 => ApiFailureKind.forbidden,
      422 => ApiFailureKind.validation,
      429 => ApiFailureKind.rateLimited,
      _ => status >= 500 ? ApiFailureKind.server : ApiFailureKind.unexpected,
    };

    return ApiError(
      ApiFailure(
        kind: kind,
        statusCode: status,
        message: json?['message'] is String ? json!['message'] as String : null,
        fieldErrors: _parseFieldErrors(json),
        retryAfterSeconds: _parseRetryAfter(response),
      ),
    );
  }

  /// Maps an `/api/v1` envelope response (PATIENT_API_DOCS §4).
  ///
  /// Success unwraps `data`; failure carries `errors.code` through so a screen
  /// can tell apart the several codes that share one [ApiFailureKind].
  ApiResult<Map<String, dynamic>> _mapEnvelope(http.Response response) {
    final status = response.statusCode;
    final json = _decodeJsonObject(response.body);

    // An envelope route that did not return one is not a partial success: the
    // body cannot be trusted, so it is a failure rather than empty data.
    if (json == null) {
      return ApiError(
        ApiFailure(kind: ApiFailureKind.unexpected, statusCode: status),
      );
    }

    if (status >= 200 && status < 300 && json['success'] == true) {
      final data = json['data'];

      return ApiSuccess(data is Map<String, dynamic> ? data : const {});
    }

    final errors = json['errors'];
    final code = errors is Map && errors['code'] is String
        ? errors['code'] as String
        : null;

    return ApiError(
      ApiFailure(
        kind: _kindForCode(code, status),
        statusCode: status,
        code: code,
        message: json['message'] is String ? json['message'] as String : null,
        fieldErrors: _parseDetails(errors is Map ? errors['details'] : null),
        retryAfterSeconds: _parseRetryAfter(response),
      ),
    );
  }

  /// Translates an envelope error code into the existing failure vocabulary.
  ///
  /// `PHONE_NOT_VERIFIED` maps to [ApiFailureKind.forbidden] deliberately: that
  /// kind already reports `isSessionOver`, which is exactly the documented
  /// handling — clear the session and restart the OTP flow (§7.1). Codes with no
  /// distinct kind stay `unexpected` and are distinguished by [ApiFailure.code],
  /// so no screen switching exhaustively on the enum is disturbed.
  ApiFailureKind _kindForCode(String? code, int status) {
    return switch (code) {
      ApiErrorCodes.validationFailed => ApiFailureKind.validation,
      ApiErrorCodes.unauthenticated => ApiFailureKind.unauthorized,
      ApiErrorCodes.phoneNotVerified ||
      ApiErrorCodes.forbidden ||
      ApiErrorCodes.patientBanned => ApiFailureKind.forbidden,
      ApiErrorCodes.rateLimited => ApiFailureKind.rateLimited,
      ApiErrorCodes.serverError => ApiFailureKind.server,
      // Includes NOT_FOUND, CONFLICT, SESSION_NOT_ACTIVE,
      // INVALID_STATUS_TRANSITION, CANCELLATION_NOT_ALLOWED,
      // METHOD_NOT_ALLOWED and SCHEDULING_RULE_NOT_SPECIFIED.
      _ => switch (status) {
          401 => ApiFailureKind.unauthorized,
          403 => ApiFailureKind.forbidden,
          422 => ApiFailureKind.validation,
          429 => ApiFailureKind.rateLimited,
          _ => status >= 500 ? ApiFailureKind.server : ApiFailureKind.unexpected,
        },
    };
  }

  /// `errors.details` is an object keyed by field name, each value a list of
  /// messages. The backend encodes an empty map as `{}`, never `[]`.
  Map<String, List<String>> _parseDetails(Object? details) {
    if (details is! Map) {
      return const {};
    }

    final parsed = <String, List<String>>{};

    details.forEach((key, value) {
      final messages = value is List
          ? value.whereType<String>().toList()
          : (value is String ? <String>[value] : const <String>[]);

      if (messages.isNotEmpty) {
        parsed['$key'] = messages;
      }
    });

    return parsed;
  }

  Map<String, dynamic>? _decodeJsonObject(String body) {
    if (body.isEmpty) {
      return null;
    }

    try {
      final decoded = jsonDecode(body);

      return decoded is Map<String, dynamic> ? decoded : null;
    } on FormatException {
      return null;
    }
  }

  Map<String, List<String>> _parseFieldErrors(Map<String, dynamic>? json) {
    final errors = json?['errors'];

    if (errors is! Map) {
      return const {};
    }

    final parsed = <String, List<String>>{};

    errors.forEach((key, value) {
      final messages = value is List
          ? value.whereType<String>().toList()
          : (value is String ? <String>[value] : const <String>[]);

      if (messages.isNotEmpty) {
        parsed['$key'] = messages;
      }
    });

    return parsed;
  }

  int? _parseRetryAfter(http.Response response) {
    final header = response.headers['retry-after'];

    if (header == null) {
      return null;
    }

    return int.tryParse(header);
  }
}
