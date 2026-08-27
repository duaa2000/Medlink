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
  final DateTime date;

  /// وقت الموعد كنص جاهز للعرض (مثل "09:30")، أو فارغ إن لم يُحدَّد وقت.
  final String time;

  AppointmentStatus status;
}
