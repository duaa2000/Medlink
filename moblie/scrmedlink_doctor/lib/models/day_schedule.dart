import 'package:flutter/material.dart';

class TimeRange {
  const TimeRange({required this.from, required this.to});

  final TimeOfDay from;
  final TimeOfDay to;
}

/// جدول يوم واحد من أيام الأسبوع (مطابق لِـ setting2 — الجدول الأسبوعي).
/// كل يوم مفعّل له فترة زمنية واحدة ثابتة (لا تعدد فترات)، وعدد مرضى
/// كلي/مسبق خاصّين به (حسب التصميم الجديد — راجع screen_secrtary/setting2.jpg).
class DaySchedule {
  DaySchedule({
    required this.weekday,
    required this.name,
    this.isEnabled = false,
    TimeRange? range,
    int totalPatients = 20,
    int advancePatients = 20,
  }) : range =
           range ??
           const TimeRange(
             from: TimeOfDay(hour: 9, minute: 0),
             to: TimeOfDay(hour: 13, minute: 0),
           ),
       totalPatientsController = TextEditingController(text: '$totalPatients'),
       advancePatientsController = TextEditingController(
         text: '$advancePatients',
       );

  /// حسب اصطلاح DateTime.weekday في Dart: 1=الاثنين ... 7=الأحد.
  final int weekday;
  final String name;
  bool isEnabled;

  /// معرّف القالب على الخادم (`schedule_templates.id`)، أو `null` إن لم يكن
  /// لهذا اليوم قالب بعد. هو ما يميّز عند الحفظ بين إنشاء قالب جديد وتعديل
  /// قالب قائم أو حذفه (STAFF_API_DOCS §6.2).
  int? templateId;
  TimeRange range;

  /// "عدد المرضى الكلي" — مطلوب لكل يوم مفعّل.
  final TextEditingController totalPatientsController;
  String? totalPatientsError;

  /// "عدد المرضى المسبق" — مطلوب لكل يوم مفعّل.
  final TextEditingController advancePatientsController;
  String? advancePatientsError;

  /// تغيّر حقل واحد على الأقل منذ آخر تحميل/حفظ ناجح لهذا اليوم تحديدًا —
  /// كل يوم يُحفَظ بزرّه الخاص، لا حفظ دفعي واحد لكل الأيام (مطابقةً للوحة
  /// الويب: `schedule-templates.js` — بطاقة كل يوم تحفظ نفسها).
  bool isDirty = false;

  /// حفظ/فتح/إغلاق هذا اليوم بعينه قيد التنفيذ — لا يُعطِّل بقية الأيام.
  bool isSaving = false;

  void dispose() {
    totalPatientsController.dispose();
    advancePatientsController.dispose();
  }
}
