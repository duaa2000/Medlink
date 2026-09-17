import '../../models/doctor.dart';

/// A run of consecutive weekdays that share the same hours.
class WorkingHoursGroup {
  const WorkingHoursGroup({required this.daysLabel, required this.timeLabel});

  /// e.g. `الأحد إلى الخميس`, or a single day name.
  final String daysLabel;

  /// e.g. `9:00 ص - 1:00 م`.
  final String timeLabel;
}

/// Display formatting for clinic data.
///
/// Pure presentation: every value here is derived from what the server already
/// sent. Nothing is inferred about availability, capacity or bookability — those
/// come only from the API's own flags.
class ClinicFormatters {
  const ClinicFormatters._();

  /// Sunday-first, matching the order the API returns.
  static const List<String> _weekOrder = [
    'sunday',
    'monday',
    'tuesday',
    'wednesday',
    'thursday',
    'friday',
    'saturday',
  ];

  static const Map<String, String> _arabicDays = {
    'sunday': 'الأحد',
    'monday': 'الاثنين',
    'tuesday': 'الثلاثاء',
    'wednesday': 'الأربعاء',
    'thursday': 'الخميس',
    'friday': 'الجمعة',
    'saturday': 'السبت',
  };

  /// Collapses the weekly schedule into runs of consecutive days with identical
  /// hours, so `الأحد…الخميس 09:00-13:00` reads as one line instead of five.
  ///
  /// A clinic with two sessions on the same day keeps them as separate groups,
  /// because their hours differ.
  static List<WorkingHoursGroup> groupWorkingHours(List<WorkingHours> hours) {
    final entries = hours
        .where((entry) => entry.startTime != null && entry.endTime != null)
        .map(
          (entry) => (
            dayIndex: _weekOrder.indexOf(entry.dayOfWeek),
            start: entry.startTime!,
            end: entry.endTime!,
          ),
        )
        .where((entry) => entry.dayIndex >= 0)
        .toList()
      ..sort((a, b) {
        final byDay = a.dayIndex.compareTo(b.dayIndex);

        return byDay != 0 ? byDay : a.start.compareTo(b.start);
      });

    final groups = <WorkingHoursGroup>[];
    var index = 0;

    while (index < entries.length) {
      final first = entries[index];
      var last = first;
      var next = index + 1;

      // Extend the run while the following day has exactly the same hours.
      while (next < entries.length &&
          entries[next].start == first.start &&
          entries[next].end == first.end &&
          entries[next].dayIndex == last.dayIndex + 1) {
        last = entries[next];
        next++;
      }

      final firstDay = _arabicDays[_weekOrder[first.dayIndex]] ?? '';
      final lastDay = _arabicDays[_weekOrder[last.dayIndex]] ?? '';

      groups.add(
        WorkingHoursGroup(
          daysLabel: first.dayIndex == last.dayIndex
              ? firstDay
              : '$firstDay إلى $lastDay',
          timeLabel: '${formatTime(first.start)} - ${formatTime(first.end)}',
        ),
      );

      index = next;
    }

    return groups;
  }

  /// `"13:00"` → `"1:00 م"`. The value is already in the clinic's timezone, so
  /// it is reformatted, never converted.
  static String formatTime(String? time) => _formatTime(time, long: false);

  /// `"13:00"` → `"1:00 مساءً"`. Same value as [formatTime], spelled out for
  /// the booking screen's larger, standalone time display.
  static String formatTimeLong(String? time) => _formatTime(time, long: true);

  static String _formatTime(String? time, {required bool long}) {
    if (time == null || time.length < 4) {
      return '';
    }

    final parts = time.split(':');
    final hour = int.tryParse(parts.first);

    if (hour == null) {
      return time;
    }

    final minute = parts.length > 1 ? parts[1].padLeft(2, '0') : '00';
    final period = long
        ? (hour < 12 ? 'صباحاً' : 'مساءً')
        : (hour < 12 ? 'ص' : 'م');
    final hour12 = hour % 12 == 0 ? 12 : hour % 12;

    return '$hour12:$minute $period';
  }

  /// `"50000.00"` → `"50,000 ل.س"`.
  ///
  /// The API sends a decimal string and names no currency; the unit is the
  /// project's own decision, applied only here.
  static String? formatFee(String? examinationFee) {
    if (examinationFee == null || examinationFee.isEmpty) {
      return null;
    }

    final whole = examinationFee.split('.').first;
    final digits = whole.replaceAll(RegExp(r'[^0-9]'), '');

    if (digits.isEmpty) {
      return null;
    }

    final grouped = StringBuffer();

    for (var i = 0; i < digits.length; i++) {
      if (i > 0 && (digits.length - i) % 3 == 0) {
        grouped.write(',');
      }

      grouped.write(digits[i]);
    }

    return '$grouped ل.س';
  }

  static const List<String> _ordinals = [
    'الأولى',
    'الثانية',
    'الثالثة',
    'الرابعة',
    'الخامسة',
    'السادسة',
  ];

  /// The API gives clinics no name, but their order is stable across requests,
  /// so a positional label is safe and matches the approved design.
  static String clinicLabel(int index) {
    return index < _ordinals.length
        ? 'العيادة ${_ordinals[index]}'
        : 'العيادة ${index + 1}';
  }
}
