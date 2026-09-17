import 'dart:async';

import '../core/network/api_result.dart';
import '../models/patient_stream_event.dart';
import 'patient_events_service.dart';

/// Owns the ticket-mint-then-connect-then-reconnect loop described end to end
/// in `docs/PATIENT_SSE_DOCS.md` §4 and §9, so a screen only ever sees a
/// stream of decoded [PatientStreamEvent]s and never touches a ticket.
///
/// Whenever the stream closes for any reason — the ~120s max lifetime, a
/// heartbeat timeout, or a network drop — a fresh ticket is minted and the
/// stream is reopened (§9). This is routine and never surfaced as an error
/// (§12); [start] simply keeps retrying, with a short backoff between
/// attempts so a sustained outage does not spin in a tight loop.
class PatientEventStreamManager {
  PatientEventStreamManager({PatientEventsService? eventsService})
      : _service = eventsService ?? PatientEventsService();

  static const Duration _retryBackoff = Duration(seconds: 5);

  final PatientEventsService _service;
  final StreamController<PatientStreamEvent> _controller =
      StreamController<PatientStreamEvent>.broadcast();

  bool _stopped = true;
  Future<void>? _loop;

  Stream<PatientStreamEvent> get events => _controller.stream;

  /// Starts the reconnect loop if it is not already running. Safe to call
  /// more than once.
  void start() {
    if (!_stopped) {
      return;
    }

    _stopped = false;
    _loop = _runLoop();
  }

  /// Stops reconnecting and lets the current stream (if any) end naturally.
  Future<void> stop() async {
    _stopped = true;
    await _loop;
  }

  Future<void> _runLoop() async {
    while (!_stopped) {
      final ticketResult = await _service.mintTicket();

      switch (ticketResult) {
        case ApiError(failure: final failure):
          // A session that is genuinely over is the screen's concern, not a
          // stream-reconnect concern — the shared ApiClient already routes
          // that to Login via onSessionExpired. Anything else (network,
          // server hiccup) is retried after a short pause.
          if (failure.isSessionOver) {
            _stopped = true;
            return;
          }

          await _sleep();

        case ApiSuccess(data: final ticket):
          final connectedAt = DateTime.now();

          await for (final event in _service.openStream(ticket.ticket)) {
            if (_stopped) {
              return;
            }

            _controller.add(event);
          }

          // The stream ended (server cutoff or a drop) — loop around and
          // mint a new ticket. A same-ticket retry is never valid (§4). Only
          // pause first if the connection failed almost immediately (e.g. a
          // rejected ticket) — a normal ~120s-lifetime cutoff reconnects
          // right away, so the patient sees no gap in updates.
          final connectionLasted = DateTime.now().difference(connectedAt);

          if (!_stopped && connectionLasted < const Duration(seconds: 2)) {
            await _sleep();
          }
      }
    }
  }

  Future<void> _sleep() => Future<void>.delayed(_retryBackoff);

  void dispose() {
    _stopped = true;
    _service.dispose();
    _controller.close();
  }
}
