import 'package:flutter/material.dart';

import '../../../../core/constants/app_colors.dart';
import '../../../../core/utils/date_formatters.dart';
import '../../../../models/availability.dart';

/// The "اختر اليوم" list shown under the "اختيار الموعد يدوياً" option.
///
/// Only days are offered, never a time: the backend deliberately does not
/// implement selectable slot times (`AvailabilityWindowService` §12 —
/// distribution is server-only and still UNRESOLVED for the general case), so
/// there is nothing to let the patient choose beyond the day.
class AvailableDaysList extends StatelessWidget {
  const AvailableDaysList({
    super.key,
    required this.days,
    required this.selectedDate,
    required this.onSelect,
  });

  final List<AvailabilityDay> days;
  final String? selectedDate;
  final ValueChanged<String> onSelect;

  @override
  Widget build(BuildContext context) {
    if (days.isEmpty) {
      return Container(
        width: double.infinity,
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: AppColors.lightGray,
          borderRadius: BorderRadius.circular(16),
        ),
        child: Text(
          'لا تتوفر مواعيد حاليًا، يرجى المحاولة لاحقًا',
          textAlign: TextAlign.center,
          style: TextStyle(fontSize: 13, color: Colors.grey.shade600),
        ),
      );
    }

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(vertical: 6),
      decoration: BoxDecoration(
        color: AppColors.lightGray,
        borderRadius: BorderRadius.circular(16),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(14, 8, 14, 4),
            child: Row(
              children: [
                const Text(
                  'اختر اليوم',
                  style: TextStyle(
                    fontSize: 13,
                    fontWeight: FontWeight.w600,
                    color: AppColors.navyBlue,
                  ),
                ),
                const Spacer(),
                Text(
                  DateFormatters.monthAndYear(days.first.date),
                  style: TextStyle(fontSize: 12.5, color: Colors.grey.shade600),
                ),
              ],
            ),
          ),
          for (final day in days)
            _DayRow(
              day: day,
              isSelected: day.date == selectedDate,
              onTap: () => onSelect(day.date),
            ),
          const SizedBox(height: 4),
        ],
      ),
    );
  }
}

class _DayRow extends StatelessWidget {
  const _DayRow({required this.day, required this.isSelected, required this.onTap});

  final AvailabilityDay day;
  final bool isSelected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(12),
        child: Container(
          width: double.infinity,
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
          decoration: BoxDecoration(
            color: AppColors.white,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(
              color: isSelected ? AppColors.green : Colors.transparent,
              width: 1.5,
            ),
          ),
          child: Row(
            children: [
              Text(
                DateFormatters.arabicDayOfWeek(day.dayOfWeek),
                style: TextStyle(
                  fontSize: 14,
                  fontWeight: isSelected ? FontWeight.bold : FontWeight.w500,
                  color: AppColors.navyBlue,
                ),
              ),
              const Spacer(),
              Text(
                DateFormatters.dayAndMonth(day.date),
                style: TextStyle(fontSize: 13, color: Colors.grey.shade600),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
