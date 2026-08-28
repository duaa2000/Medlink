import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../models/day_schedule.dart';

/// يحمل الجدول الأسبوعي (أيام العمل المفعّلة وفتراتها الزمنية) عبر كل
/// شاشات التطبيق (permanent — راجع تسجيله في main.dart). كان محليًا داخل
/// شاشة setting2 فقط؛ رُفع لمستوى Controller مشترك لأن شاشة "جدول
/// المواعيد" تحتاج معرفة الأيام المفعّلة أيضًا (لقائمة "اختر تاريخ").
class WeeklyScheduleController extends GetxController {
  final RxList<DaySchedule> days = <DaySchedule>[
    DaySchedule(weekday: DateTime.saturday, name: 'السبت', isEnabled: true),
    DaySchedule(weekday: DateTime.sunday, name: 'الأحد', isEnabled: true),
    DaySchedule(weekday: DateTime.monday, name: 'الاثنين', isEnabled: true),
    DaySchedule(weekday: DateTime.tuesday, name: 'الثلاثاء'),
    DaySchedule(weekday: DateTime.wednesday, name: 'الأربعاء'),
    DaySchedule(weekday: DateTime.thursday, name: 'الخميس'),
    DaySchedule(weekday: DateTime.friday, name: 'الجمعة'),
  ].obs;

  bool isDayEnabled(DateTime date) {
    return days.firstWhere((d) => d.weekday == date.weekday).isEnabled;
  }

  void setDayEnabled(int dayIndex, bool value) {
    days[dayIndex].isEnabled = value;
    days.refresh();
  }

  void setRangeTime({
    required int dayIndex,
    required int rangeIndex,
    required bool isFrom,
    required TimeOfDay time,
  }) {
    final day = days[dayIndex];
    final old = day.ranges[rangeIndex];
    day.ranges[rangeIndex] = isFrom
        ? TimeRange(from: time, to: old.to)
        : TimeRange(from: old.from, to: time);
    days.refresh();
  }

  void addRange(int dayIndex) {
    days[dayIndex].ranges.add(
      const TimeRange(
        from: TimeOfDay(hour: 9, minute: 0),
        to: TimeOfDay(hour: 13, minute: 0),
      ),
    );
    days.refresh();
  }

  void removeRange(int dayIndex, int rangeIndex) {
    final ranges = days[dayIndex].ranges;
    if (ranges.length == 1) {
      ranges[0] = const TimeRange(
        from: TimeOfDay(hour: 9, minute: 0),
        to: TimeOfDay(hour: 13, minute: 0),
      );
    } else {
      ranges.removeAt(rangeIndex);
    }
    days.refresh();
  }
}
