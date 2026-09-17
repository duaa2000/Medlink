/// A single-use SSE stream ticket, minted by
/// `POST /api/v1/patient/events/ticket` (PATIENT_SSE_DOCS §5.1).
///
/// Valid for [expiresIn] seconds and consumed on first use — never reused
/// across reconnects (§4).
class PatientStreamTicket {
  const PatientStreamTicket({required this.ticket, required this.expiresIn});

  final String ticket;
  final int expiresIn;

  static PatientStreamTicket? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    final ticket = json['ticket'];

    if (ticket is! String || ticket.isEmpty) {
      return null;
    }

    return PatientStreamTicket(
      ticket: ticket,
      expiresIn: json['expires_in'] is int ? json['expires_in'] as int : 60,
    );
  }
}
