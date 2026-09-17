import 'dart:async';

import 'package:get/get.dart';

import '../core/network/api_result.dart';
import '../models/appointment.dart';
import '../models/patient_stream_event.dart';
import '../services/appointment_service.dart';
import '../services/patient_event_stream_manager.dart';

/// Keeps one appointment's `queue_number` and `expected_time` live without
/// the patient pulling to refresh (US-P19).
///
/// Real-time updates arrive over the patient SSE channel
/// (`docs/PATIENT_SSE_DOCS.md`) — an event naming this appointment triggers
/// an immediate re-fetch of `GET /api/v1/patient/visits/{visit}` (§7.6). The
/// stream is a **hint to refresh, never a data source** (§8): a slower
/// background poll is kept running alongside it as the documented
/// reconciliation path for a missed event (§8, §12), since the stream gives
/// no delivery guarantee (§13). Scoped to a single `QueueTrackingScreen`
/// visit; call [dispose] when the screen is torn down.
class QueueTrackingController {
  QueueTrackingController({
    required this.appointmentId,
    AppointmentService? appointmentService,
    PatientEventStreamManager? eventStreamManager,
  })  : _appointmentService = appointmentService ?? AppointmentService(),
        _eventStream = eventStreamManager ?? PatientEventStreamManager();

  final int appointmentId;
  final AppointmentService _appointmentService;
  final PatientEventStreamManager _eventStream;

  // The stream reconnects near-instantly on its own (see
  // PatientEventStreamManager), so this is a reconciliation fallback only,
  // not the primary update path — its interval can stay wide.
  static const Duration _pollInterval = Duration(seconds: 30);

  final RxBool isLoading = false.obs;
  final RxnString errorMessage = RxnString();
  final Rxn<Appointment> appointment = Rxn<Appointment>();

  Timer? _pollTimer;
  StreamSubscription<PatientStreamEvent>? _eventSubscription;

  /// Loads once, then keeps refreshing (via the event stream and a slower
  /// fallback poll) until [dispose] is called.
  Future<void> start() async {
    await _refresh(showLoadingSpinner: true);

    _eventSubscription = _eventStream.events.listen(_onStreamEvent);
    _eventStream.start();

    _pollTimer = Timer.periodic(
      _pollInterval,
      (_) => _refresh(showLoadingSpinner: false),
    );
  }

  /// Re-fetches only when the event actually names this appointment — the
  /// patient channel carries all of the patient's own appointments, not just
  /// the one this screen tracks (PATIENT_SSE_DOCS §6).
  void _onStreamEvent(PatientStreamEvent event) {
    final concernsThisVisit = switch (event) {
      VisitChangedEvent(visitId: final visitId) => visitId == appointmentId,
      QueueRecalculatedEvent(changes: final changes) =>
        changes.any((change) => change.visitId == appointmentId),
    };

    if (concernsThisVisit) {
      _refresh(showLoadingSpinner: false);
    }
  }

  /// For a manual retry after the first load failed.
  Future<void> refreshNow() =>
      _refresh(showLoadingSpinner: appointment.value == null);

  Future<void> _refresh({required bool showLoadingSpinner}) async {
    if (showLoadingSpinner) {
      isLoading.value = true;
      errorMessage.value = null;
    }

    final result = await _appointmentService.fetchAppointment(appointmentId);

    if (showLoadingSpinner) {
      isLoading.value = false;
    }

    switch (result) {
      case ApiSuccess(data: final fetched):
        appointment.value = fetched;
        errorMessage.value = null;

      case ApiError(failure: final failure):
        // A background poll failing keeps showing the last good data — only a
        // failure on the very first load blocks the screen.
        if (appointment.value == null) {
          errorMessage.value = switch (failure.kind) {
            ApiFailureKind.network =>
              'لا يوجد اتصال بالإنترنت، يرجى المحاولة مرة أخرى',
            ApiFailureKind.server => 'الخدمة غير متاحة حاليًا، حاول مرة أخرى',
            _ => failure.serverMessage ?? 'تعذر تحميل بيانات الموعد',
          };
        }
    }
  }

  void dispose() {
    _pollTimer?.cancel();
    _eventSubscription?.cancel();
    _eventStream.dispose();
    isLoading.close();
    errorMessage.close();
    appointment.close();
  }
}
