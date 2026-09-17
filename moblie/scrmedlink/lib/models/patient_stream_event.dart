/// One decoded frame from the patient SSE channel (PATIENT_SSE_DOCS §7).
///
/// This is a **hint to refresh**, never a data source (§8): a screen may
/// apply a field optimistically, but must always treat the matching REST
/// endpoint as authoritative and re-fetch on reconnect or whenever in doubt.
sealed class PatientStreamEvent {
  const PatientStreamEvent({required this.occurredAt});

  final String? occurredAt;

  /// Returns `null` for a frame this client does not recognise (an unknown
  /// `event` value, or a decode failure) rather than throwing — a forward-
  /// compatible event type must be safely ignorable.
  static PatientStreamEvent? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    return switch (json['event']) {
      'visit.changed' => VisitChangedEvent.tryParse(json),
      'session.queue_recalculated' => QueueRecalculatedEvent.tryParse(json),
      _ => null,
    };
  }
}

/// §7.1 — one of the patient's own appointments was booked, changed status,
/// or was cancelled.
final class VisitChangedEvent extends PatientStreamEvent {
  const VisitChangedEvent({
    required this.changeType,
    required this.visitId,
    required this.status,
    this.queueNumber,
    this.expectedTime,
    super.occurredAt,
  });

  /// `booked` | `status_changed` | `cancelled`.
  final String changeType;
  final int visitId;

  /// The patient-facing status set (PATIENT_API_DOCS §9) — `deferred` is
  /// never sent on this channel, exactly as on the REST contract.
  final String status;

  /// `null` if not yet assigned — same unassigned case as the REST contract.
  final int? queueNumber;

  /// ISO-8601. Only ever moves later, never earlier.
  final String? expectedTime;

  static VisitChangedEvent? tryParse(Map json) {
    final visitId = json['visit_id'];
    final status = json['status'];
    final changeType = json['change_type'];

    if (visitId is! int || status is! String || changeType is! String) {
      return null;
    }

    return VisitChangedEvent(
      changeType: changeType,
      visitId: visitId,
      status: status,
      queueNumber: json['queue_number'] is int ? json['queue_number'] as int : null,
      expectedTime:
          json['expected_time'] is String ? json['expected_time'] as String : null,
      occurredAt: json['occurred_at'] is String ? json['occurred_at'] as String : null,
    );
  }
}

/// One entry inside a [QueueRecalculatedEvent] — always exactly one on the
/// patient channel (§7.2).
class QueueRecalculationChange {
  const QueueRecalculationChange({required this.visitId, required this.expectedTime});

  final int visitId;
  final String expectedTime;

  static QueueRecalculationChange? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    final visitId = json['visit_id'];
    final expectedTime = json['expected_time'];

    if (visitId is! int || expectedTime is! String) {
      return null;
    }

    return QueueRecalculationChange(visitId: visitId, expectedTime: expectedTime);
  }
}

/// §7.2 — something elsewhere in the session recalculated this patient's own
/// Expected Time.
final class QueueRecalculatedEvent extends PatientStreamEvent {
  const QueueRecalculatedEvent({required this.changes, super.occurredAt});

  final List<QueueRecalculationChange> changes;

  static QueueRecalculatedEvent? tryParse(Map json) {
    final rawChanges = json['changes'];

    if (rawChanges is! List) {
      return null;
    }

    return QueueRecalculatedEvent(
      changes: rawChanges
          .map(QueueRecalculationChange.tryParse)
          .whereType<QueueRecalculationChange>()
          .toList(growable: false),
      occurredAt: json['occurred_at'] is String ? json['occurred_at'] as String : null,
    );
  }
}
