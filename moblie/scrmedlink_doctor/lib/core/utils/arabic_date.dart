/// تنسيق تواريخ ميلادية بأسماء أيام/أشهر عربية، لعرضها في الشاشات (بلا أي
/// اعتماد على حزمة intl خارجية).
class ArabicDate {
  ArabicDate._();

  static const List<String> _dayNames = [
    'الاثنين', // DateTime.weekday == 1
    'الثلاثاء',
    'الأربعاء',
    'الخميس',
    'الجمعة',
    'السبت',
    'الأحد', // DateTime.weekday == 7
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

  static String dayName(DateTime date) => _dayNames[date.weekday - 1];

  /// مثال: "12 سبتمبر"
  static String shortDate(DateTime date) =>
      '${date.day} ${_monthNames[date.month - 1]}';

  /// مثال: "السبت، 25 أكتوبر"
  static String fullDate(DateTime date) =>
      '${dayName(date)}، ${shortDate(date)}';
}
