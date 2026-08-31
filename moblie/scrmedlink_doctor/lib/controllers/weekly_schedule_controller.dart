import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../models/day_schedule.dart';

/// يحمل الجدول الأسبوعي (أيام العمل المفعّلة وفتراتها الزمنية) عبر كل
/// شاشات التطبيق (permanent — راجع تسجيله في main.dart). كان محليًا داخل
/// شاشة setting2 فقط؛ رُفع لمستوى Controller مشترك لأن شاشة "جدول
/// المواعيد" تحتاج معرفة الأيام المفعّلة أيضًا (لقائمة "اختر تاريخ").
class WeeklyScheduleController extends GetxController {
  /// كل الأيام معطّلة افتراضيًا عند الوصول لهذه الشاشة أول مرة (الحالة
  /// الابتدائية للجدول الأسبوعي — لا يوجد يوم مفعّل قبل أن يختار المستخدم).
  final RxList<DaySchedule> days = <DaySchedule>[
    DaySchedule(weekday: DateTime.saturday, name: 'السبت'),
    DaySchedule(weekday: DateTime.sunday, name: 'الأحد'),
    DaySchedule(weekday: DateTime.monday, name: 'الاثنين'),
    DaySchedule(weekday: DateTime.tuesday, name: 'الثلاثاء'),
    DaySchedule(weekday: DateTime.wednesday, name: 'الأربعاء'),
    DaySchedule(weekday: DateTime.thursday, name: 'الخميس'),
    DaySchedule(weekday: DateTime.friday, name: 'الجمعة'),
  ].obs;

  /// نسخة من GeneralSettingsController.isDailySettingsEnabled (شاشة
  /// setting1)، تُمرَّر عند الضغط على "المتابعة" هناك (راجع
  /// GeneralSettingsScreen._handleContinuePressed) — وليست قراءة حيّة عبر
  /// الشاشتين. عند التعطيل: "عدد المرضى الكلي" لكل يوم يصبح غير قابل
  /// للتعديل ويُشتق تلقائيًا من "عدد المرضى المسبق" (راجع
  /// onAdvancePatientsChanged).
  final RxBool isDailySettingsEnabled = false.obs;

  void setDailySettingsEnabled(bool value) =>
      isDailySettingsEnabled.value = value;

  bool isDayEnabled(DateTime date) {
    return days.firstWhere((d) => d.weekday == date.weekday).isEnabled;
  }

  void setDayEnabled(int dayIndex, bool value) {
    days[dayIndex].isEnabled = value;
    days.refresh();
  }

  void setTime({
    required int dayIndex,
    required bool isFrom,
    required TimeOfDay time,
  }) {
    final day = days[dayIndex];
    final old = day.range;
    day.range = isFrom
        ? TimeRange(from: time, to: old.to)
        : TimeRange(from: old.from, to: time);
    days.refresh();
  }

  void clearPatientsErrors(int dayIndex) {
    final day = days[dayIndex];
    if (day.totalPatientsError == null && day.advancePatientsError == null) {
      return;
    }
    day.totalPatientsError = null;
    day.advancePatientsError = null;
    days.refresh();
  }

  /// "عدد المرضى المسبق" تغيّر. عندما تكون "الإعدادات اليومية" (setting1)
  /// معطّلة، "عدد المرضى الكلي" ليس حقلاً مستقلاً — يُطابق نفس القيمة
  /// المُدخَلة هنا تلقائيًا (راجع تعليق [isDailySettingsEnabled]).
  void onAdvancePatientsChanged(int dayIndex) {
    final day = days[dayIndex];
    if (!isDailySettingsEnabled.value) {
      day.totalPatientsController.text = day.advancePatientsController.text;
    }
    clearPatientsErrors(dayIndex);
  }

  String? _requiredPositiveNumber(String value) {
    final trimmed = value.trim();
    if (trimmed.isEmpty) return 'قيمة مطلوبة';
    final parsed = int.tryParse(trimmed);
    if (parsed == null || parsed <= 0) return 'قيمة غير صحيحة';
    return null;
  }

  /// يُستدعى عند الضغط على "حفظ البيانات". يتحقق فقط من الأيام المفعّلة
  /// (عدد المرضى الكلي/المسبق مطلوبان لكل يوم مفعّل)، ويُعيد true فقط إذا
  /// كانت كل الأيام المفعّلة صحيحة.
  bool validate() {
    var isValid = true;
    for (final day in days) {
      if (!day.isEnabled) {
        day.totalPatientsError = null;
        day.advancePatientsError = null;
        continue;
      }
      day.totalPatientsError = _requiredPositiveNumber(
        day.totalPatientsController.text,
      );
      day.advancePatientsError = _requiredPositiveNumber(
        day.advancePatientsController.text,
      );
      if (day.totalPatientsError != null || day.advancePatientsError != null) {
        isValid = false;
      }
    }
    days.refresh();
    return isValid;
  }

  @override
  void onClose() {
    for (final day in days) {
      day.dispose();
    }
    super.onClose();
  }
}
