/// فترة عمل أسبوعية متكررة (STAFF_API_DOCS.md §6.1). الجلسات الفعلية
/// (ClinicSession) تُولَّد منها يوميًا، وتُلقِط قيمها (السعة والفترة) وقت
/// التوليد — تعديل Template لاحقًا لا يغيّر يومًا سبق توليده.
class ScheduleTemplate {
  const ScheduleTemplate({
    required this.id,
    required this.dayOfWeek,
    required this.startTime,
    required this.endTime,
    required this.maxPatients,
    this.advanceBookingQuota,
  });

  factory ScheduleTemplate.fromJson(Map<String, dynamic> json) {
    return ScheduleTemplate(
      id: json['id'] as int,
      dayOfWeek: json['day_of_week'] as String,
      startTime: json['start_time'] as String,
      endTime: json['end_time'] as String,
      maxPatients: json['max_patients'] as int,
      advanceBookingQuota: json['advance_booking_quota'] as int?,
    );
  }

  final int id;

  /// أحد: sunday, monday, tuesday, wednesday, thursday, friday, saturday.
  final String dayOfWeek;

  /// بصيغة "HH:mm".
  final String startTime;
  final String endTime;

  final int maxPatients;
  final int? advanceBookingQuota;
}
