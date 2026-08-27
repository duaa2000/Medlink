import 'package:flutter/material.dart';

class TimeRange {
  const TimeRange({required this.from, required this.to});

  final TimeOfDay from;
  final TimeOfDay to;
}

/// جدول يوم واحد من أيام الأسبوع (مطابق لِـ setting2 — الجدول الأسبوعي).
class DaySchedule {
  DaySchedule({
    required this.weekday,
    required this.name,
    this.isEnabled = false,
    List<TimeRange>? ranges,
  }) : ranges =
           ranges ??
           [
             const TimeRange(
               from: TimeOfDay(hour: 9, minute: 0),
               to: TimeOfDay(hour: 13, minute: 0),
             ),
           ];

  /// حسب اصطلاح DateTime.weekday في Dart: 1=الاثنين ... 7=الأحد.
  final int weekday;
  final String name;
  bool isEnabled;
  final List<TimeRange> ranges;
}
