/// أوقات العيادة كما يرسلها الخادم: توقيت العيادة المحلي حرفيًا بلاحقة إزاحة
/// للتوضيح فقط (`2026-08-23T11:45:00+03:00`)، لا توقيتًا عالميًا يحتاج تحويلًا
/// لتوقيت الجهاز ("Respect the clinic timezone for interpreting dates and
/// times only").
///
/// `DateTime.parse` يحوّل أي لاحقة إزاحة صريحة إلى UTC تلقائيًا، فتُقرأ الساعة
/// بعدها أبكر بمقدار إزاحة دمشق (+3). لذا تُقرأ الأرقام الحرفية من النص
/// مباشرة — مطابقةً لتطبيق المريض ولوحة الويب اللذين يقرآن النص بلا أي تحويل.
class WallClock {
  WallClock._();

  /// `null` لأي قيمة غائبة أو لا تبدأ بـ`YYYY-MM-DDTHH:MM:SS`.
  static DateTime? parse(String? iso) {
    if (iso == null || iso.length < 19 || iso[10] != 'T') return null;
    final year = int.tryParse(iso.substring(0, 4));
    final month = int.tryParse(iso.substring(5, 7));
    final day = int.tryParse(iso.substring(8, 10));
    final hour = int.tryParse(iso.substring(11, 13));
    final minute = int.tryParse(iso.substring(14, 16));
    final second = int.tryParse(iso.substring(17, 19));
    if (year == null ||
        month == null ||
        day == null ||
        hour == null ||
        minute == null ||
        second == null) {
      return null;
    }
    return DateTime(year, month, day, hour, minute, second);
  }

  /// "ص 09:30" / "م 02:15" — صيغة العرض الموحَّدة في كل شاشات الطاقم.
  static String format(DateTime time) {
    final hour = time.hour % 12 == 0 ? 12 : time.hour % 12;
    final minute = time.minute.toString().padLeft(2, '0');
    final period = time.hour < 12 ? 'ص' : 'م';
    return '$period ${hour.toString().padLeft(2, '0')}:$minute';
  }

  /// "HH:mm" بنظام 24 ساعة — صيغة `H:i` التي يقبلها الخادم في الطلبات.
  static String hhmm(DateTime time) =>
      '${time.hour.toString().padLeft(2, '0')}:'
      '${time.minute.toString().padLeft(2, '0')}';
}
