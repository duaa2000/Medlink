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

/// أثر تعديل قالب (`PATCH`) على الجلسات المستقبلية المولَّدة منه سلفًا
/// (STAFF_API_DOCS §6.2) — إعلامي بحت، لا يُعيق نجاح الحفظ. يُعرض كتنبيه
/// عابر بعد الحفظ حين يكون هناك مواعيد فعلاً متأثرة.
class ScheduleTemplateCascadeSummary {
  const ScheduleTemplateCascadeSummary({
    required this.sessionsAffected,
    required this.appointmentsAffected,
    required this.appointmentsDelayed,
    required this.appointmentsPostponed,
  });

  factory ScheduleTemplateCascadeSummary.fromJson(Map<String, dynamic> json) {
    return ScheduleTemplateCascadeSummary(
      sessionsAffected: json['sessions_affected'] as int? ?? 0,
      appointmentsAffected: json['appointments_affected'] as int? ?? 0,
      appointmentsDelayed: json['appointments_delayed'] as int? ?? 0,
      appointmentsPostponed: json['appointments_postponed'] as int? ?? 0,
    );
  }

  final int sessionsAffected;
  final int appointmentsAffected;
  final int appointmentsDelayed;
  final int appointmentsPostponed;
}

/// نتيجة `PATCH` قالب: القالب المحدَّث وأثره على الجلسات القادمة معًا —
/// الخادم يُعيدهما في نداء واحد (STAFF_API_DOCS §6.2)، خلافًا لِـ`POST`
/// الذي يُعيد القالب وحده (لا جلسات مولَّدة بعد لقالب جديد).
class ScheduleTemplateUpdateResult {
  const ScheduleTemplateUpdateResult({required this.template, this.cascade});

  final ScheduleTemplate template;
  final ScheduleTemplateCascadeSummary? cascade;
}
