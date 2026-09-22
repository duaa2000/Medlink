// Reference data shared by several `/api/v1` payloads. Parsing stays tolerant
// for the same reason `Patient` does: an unreadable optional field must not fail
// a whole screen.

/// A Syrian governorate, as returned inside a clinic address or a doctor card.
class Governorate {
  const Governorate({required this.id, required this.code, required this.nameAr});

  final int id;
  final String code;

  /// The only name the API returns; there is no English display name.
  final String nameAr;

  static Governorate? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    final id = json['id'];

    if (id is! int) {
      return null;
    }

    return Governorate(
      id: id,
      code: json['code'] is String ? json['code'] as String : '',
      nameAr: json['name_ar'] is String ? json['name_ar'] as String : '',
    );
  }

  static List<Governorate> parseList(Object? json) {
    if (json is! List) {
      return const [];
    }

    return json
        .map(Governorate.tryParse)
        .whereType<Governorate>()
        .toList(growable: false);
  }
}

class Specialization {
  const Specialization({required this.id, required this.name});

  final int id;
  final String name;

  static Specialization? tryParse(Object? json) {
    if (json is! Map) {
      return null;
    }

    final id = json['id'];

    if (id is! int) {
      return null;
    }

    return Specialization(
      id: id,
      name: json['name'] is String ? json['name'] as String : '',
    );
  }
}
