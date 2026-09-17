/// Arabic calendar-date display formatting for the booking screen.
///
/// Pure presentation over dates the server already returned — nothing here
/// computes or infers a date, and no timezone conversion is performed; a
/// `YYYY-MM-DD` string from the API is the clinic's own calendar day already.
class DateFormatters {
  const DateFormatters._();

  /// The device's local calendar date as `YYYY-MM-DD`.
  ///
  /// Not the clinic's own timezone — resolving an IANA zone needs a timezone
  /// database the app does not bundle. The difference only matters near
  /// midnight; every other value in this file renders what the server already
  /// sent, never converting it.
  static String todayIso() {
    final now = DateTime.now();

    return '${now.year.toString().padLeft(4, '0')}-'
        '${now.month.toString().padLeft(2, '0')}-'
        '${now.day.toString().padLeft(2, '0')}';
  }

  static const List<String> _weekdayNames = [
    'الاثنين',
    'الثلاثاء',
    'الأربعاء',
    'الخميس',
    'الجمعة',
    'السبت',
    'الأحد',
  ];

  static const List<String> _monthNames = [
    'يناير',
    'فبراير',
    'مارس',
    'أبريل',
    'مايو',
    'يونيو',
    'يوليو',
    'أغسطس',
    'سبتمبر',
    'أكتوبر',
    'نوفمبر',
    'ديسمبر',
  ];

  /// `"2026-08-23"` → `DateTime(2026, 8, 23)`, or `null` if unparseable.
  static DateTime? parseIsoDate(String isoDate) {
    final parts = isoDate.split('-');

    if (parts.length != 3) {
      return null;
    }

    final year = int.tryParse(parts[0]);
    final month = int.tryParse(parts[1]);
    final day = int.tryParse(parts[2]);

    if (year == null || month == null || day == null) {
      return null;
    }

    return DateTime(year, month, day);
  }

  /// `"2026-08-23"` → `"الأحد، 23 أغسطس"`.
  static String weekdayAndDay(String isoDate) {
    final date = parseIsoDate(isoDate);

    if (date == null) {
      return isoDate;
    }

    return '${_weekdayNames[date.weekday - 1]}، ${date.day} ${_monthNames[date.month - 1]}';
  }

  /// `"2026-08-23"` → `"23 أغسطس"`, with no weekday.
  static String dayAndMonth(String isoDate) {
    final date = parseIsoDate(isoDate);

    if (date == null) {
      return isoDate;
    }

    return '${date.day} ${_monthNames[date.month - 1]}';
  }

  /// `"2026-08-23"` → `"أغسطس 2026"`, for a list header.
  static String monthAndYear(String isoDate) {
    final date = parseIsoDate(isoDate);

    if (date == null) {
      return isoDate;
    }

    return '${_monthNames[date.month - 1]} ${date.year}';
  }

  static const Map<String, String> _arabicWeekdays = {
    'sunday': 'الأحد',
    'monday': 'الاثنين',
    'tuesday': 'الثلاثاء',
    'wednesday': 'الأربعاء',
    'thursday': 'الخميس',
    'friday': 'الجمعة',
    'saturday': 'السبت',
  };

  /// `"sunday"` → `"الأحد"`. Falls back to the raw value for an unrecognised
  /// day rather than hiding it.
  static String arabicDayOfWeek(String dayOfWeek) =>
      _arabicWeekdays[dayOfWeek] ?? dayOfWeek;

  /// `"2026-08-23T15:30:00+03:00"` → `"2026-08-23"`.
  ///
  /// Reads the characters directly rather than going through `DateTime.parse`,
  /// which would convert the value to UTC and silently shift the wall-clock
  /// date/time away from what the clinic's own offset means (PATIENT_API_DOCS
  /// §8 — render exactly what the server sent).
  static String? isoDatePart(String? isoDateTime) {
    if (isoDateTime == null || isoDateTime.length < 10) {
      return null;
    }

    return isoDateTime.substring(0, 10);
  }

  /// `"2026-08-23T15:30:00+03:00"` → `"15:30"`. See [isoDatePart] for why this
  /// reads the string directly instead of parsing it as a `DateTime`.
  static String? isoTimePart(String? isoDateTime) {
    if (isoDateTime == null || isoDateTime.length < 16 || isoDateTime[10] != 'T') {
      return null;
    }

    return isoDateTime.substring(11, 16);
  }

  /// Whole minutes from now until [isoDateTime], or `null` if unparseable.
  ///
  /// Unlike the wall-clock helpers above, this **should** go through
  /// `DateTime.parse`: computing a duration is instant-based arithmetic, which
  /// `DateTime` always gets right regardless of which zone a value displays
  /// in — only reading its `.hour`/`.day` fields would be wrong.
  static int? minutesUntil(String? isoDateTime) {
    if (isoDateTime == null) {
      return null;
    }

    final target = DateTime.tryParse(isoDateTime);

    if (target == null) {
      return null;
    }

    return target.difference(DateTime.now()).inMinutes;
  }
}
