/// Converts the phone number typed by the patient into the E.164 form the
/// Patient API expects: `+963` followed by nine national digits starting with 9.
///
/// The server remains the authority on whether a number is acceptable; this
/// only prevents obviously malformed values from reaching the API.
class PhoneNormalizer {
  const PhoneNormalizer._();

  static const String countryCode = '963';
  static const int _nationalLength = 9;
  static const String _nationalPrefix = '9';

  /// Returns `+963XXXXXXXXX`, or `null` when the input cannot be a valid number.
  ///
  /// Accepts the local (`09XXXXXXXX`), bare national (`9XXXXXXXX`) and
  /// international (`+963…`, `00963…`) forms the patient may type.
  static String? toE164(String rawInput) {
    var digits = rawInput.replaceAll(RegExp(r'\D'), '');

    if (digits.isEmpty) {
      return null;
    }

    if (digits.startsWith('00')) {
      digits = digits.substring(2);
    }

    // The country code is only stripped when doing so leaves a valid national
    // number behind, so a national number that happens to start with 963 is
    // not mangled.
    final candidates = <String>[
      if (digits.startsWith(countryCode)) digits.substring(countryCode.length),
      digits,
    ];

    for (final candidate in candidates) {
      final national =
          candidate.startsWith('0') ? candidate.substring(1) : candidate;

      if (national.length == _nationalLength &&
          national.startsWith(_nationalPrefix)) {
        return '+$countryCode$national';
      }
    }

    return null;
  }

  static bool isValid(String rawInput) => toE164(rawInput) != null;
}
