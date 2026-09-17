import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;

import '../core/constants/api_constants.dart';
import '../core/network/api_client.dart';
import '../core/network/api_result.dart';
import '../core/storage/secure_token_storage.dart';
import '../models/patient_stream_event.dart';
import '../models/patient_stream_ticket.dart';

/// Patient real-time updates, as documented in `docs/PATIENT_SSE_DOCS.md`.
///
/// Ticket minting reuses [ApiClient] — it is an ordinary authenticated
/// `/api/v1` call and gets the same refresh-on-401 handling as every other
/// endpoint (§5.1, §12). Opening the stream itself cannot go through
/// [ApiClient]: that client always awaits a full response body, but the
/// stream is a long-lived `text/event-stream` connection, so this uses its
/// own [http.Client] and a manually-parsed [http.StreamedResponse] (§10).
class PatientEventsService {
  factory PatientEventsService({ApiClient? apiClient, http.Client? httpClient}) {
    return PatientEventsService._(
      apiClient ?? ApiClient(tokenStorage: SecureTokenStorage()),
      httpClient ?? http.Client(),
    );
  }

  PatientEventsService._(this._apiClient, this._httpClient);

  final ApiClient _apiClient;
  final http.Client _httpClient;

  static const Duration _connectTimeout = Duration(seconds: 20);

  /// `POST /api/v1/patient/events/ticket` (§5.1).
  Future<ApiResult<PatientStreamTicket>> mintTicket() async {
    final result = await _apiClient.postEnveloped(ApiConstants.patientEventsTicket);

    return switch (result) {
      ApiError(failure: final failure) => ApiError(failure),
      ApiSuccess(data: final data) => switch (PatientStreamTicket.tryParse(data)) {
          null => const ApiError(ApiFailure(kind: ApiFailureKind.unexpected)),
          final ticket => ApiSuccess(ticket),
        },
    };
  }

  /// Opens `GET /api/v1/patient/events?ticket=...` (§5.2) and yields decoded
  /// events as they arrive.
  ///
  /// Ends normally when the server closes the connection — the documented
  /// ~120s max lifetime, a heartbeat timeout, or a network drop (§9) — with
  /// no distinction made between them, since the caller's reaction is the
  /// same in every case: mint a fresh ticket and reopen (§9, §12). [ticket]
  /// is single-use regardless of outcome; the caller must never pass the
  /// same one twice.
  Stream<PatientStreamEvent> openStream(String ticket) async* {
    final request =
        http.Request('GET', Uri.parse(ApiConstants.patientEventsStream(ticket)))
          ..headers['Accept'] = 'text/event-stream';

    final http.StreamedResponse response;

    try {
      response = await _httpClient.send(request).timeout(_connectTimeout);
    } catch (error) {
      if (kDebugMode) {
        debugPrint('MedLink SSE connect failed: $error');
      }
      return;
    }

    if (response.statusCode != 200) {
      if (kDebugMode) {
        debugPrint('MedLink SSE rejected -> ${response.statusCode}');
      }
      return;
    }

    final lines = response.stream.transform(utf8.decoder).transform(const LineSplitter());

    try {
      await for (final line in lines) {
        // Blank lines separate SSE frames; `:`-prefixed lines are comments,
        // including the `: hb` heartbeat (§9) — both carry no data.
        if (line.isEmpty || line.startsWith(':') || !line.startsWith('data:')) {
          continue;
        }

        final payload = line.substring(5).trim();
        final decoded = _decodeJson(payload);
        final event = decoded == null ? null : PatientStreamEvent.tryParse(decoded);

        if (event != null) {
          yield event;
        }
      }
    } catch (error) {
      if (kDebugMode) {
        debugPrint('MedLink SSE stream error: $error');
      }
    }
  }

  Object? _decodeJson(String payload) {
    try {
      return jsonDecode(payload);
    } on FormatException {
      return null;
    }
  }

  void dispose() {
    _httpClient.close();
  }
}
