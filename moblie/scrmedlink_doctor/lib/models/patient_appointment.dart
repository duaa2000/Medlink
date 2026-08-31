/// حالة الموعد. حاليًا محلية بالكامل، وستُؤخَذ لاحقًا من الباكند مباشرةً
/// حين يُبنى API المواعيد الحقيقي (لا يوجد بعد).
enum AppointmentStatus { booked, postponed }

class PatientAppointment {
  PatientAppointment({
    required this.name,
    required this.phone,
    DateTime? date,
    this.time = '',
    this.status = AppointmentStatus.booked,
  }) : date = date ?? DateTime.now();

  final String name;
  final String phone;

  /// تاريخ الموعد (بلا وقت — يُستخدم للمقارنة بيوم جدول المواعيد المعروض).
  /// قابل للتعديل: تأجيل الموعد "ليوم آخر" ينقل الاسم فعليًا لليوم الجديد
  /// (راجع HomeController.postponeToDay).
  DateTime date;

  /// وقت الموعد كنص جاهز للعرض (مثل "09:30")، أو فارغ إن لم يُحدَّد وقت.
  /// قابل للتعديل: تأجيل الموعد "لوقت آخر" يُحدّثه (راجع
  /// HomeController.postponeToTime/postponeToDay).
  String time;

  AppointmentStatus status;
}
