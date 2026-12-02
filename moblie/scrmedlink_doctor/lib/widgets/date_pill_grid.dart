import 'package:flutter/material.dart';

import '../core/constants/app_colors.dart';
import '../core/utils/arabic_date.dart';

/// شبكة اختيار تاريخ (عمودان × 3 صفوف)، كل خانة تعرض اسم اليوم + تاريخه.
/// مشتركة بين "إضافة مريض" و"تأجيل المواعيد".
class DatePillGrid extends StatelessWidget {
  const DatePillGrid({
    super.key,
    required this.options,
    required this.selectedIndex,
    required this.onSelect,
  });

  final List<DateTime> options;
  final int? selectedIndex;
  final ValueChanged<int> onSelect;

  @override
  Widget build(BuildContext context) {
    final rowCount = (options.length / 2).ceil();

    return Column(
      children: List.generate(rowCount, (row) {
        final rightIndex = row * 2;
        final leftIndex = row * 2 + 1;
        final hasLeft = leftIndex < options.length;

        return Padding(
          padding: EdgeInsets.only(bottom: row == rowCount - 1 ? 0 : 10),
          child: Row(
            children: [
              Expanded(
                child: _pill(
                  date: options[rightIndex],
                  isSelected: selectedIndex == rightIndex,
                  onTap: () => onSelect(rightIndex),
                ),
              ),
              if (hasLeft) ...[
                const SizedBox(width: 12),
                Expanded(
                  child: _pill(
                    date: options[leftIndex],
                    isSelected: selectedIndex == leftIndex,
                    onTap: () => onSelect(leftIndex),
                  ),
                ),
              ] else
                const Spacer(),
            ],
          ),
        );
      }),
    );
  }

  Widget _pill({
    required DateTime date,
    required bool isSelected,
    required VoidCallback onTap,
  }) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(12),
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 12),
        decoration: BoxDecoration(
          color: isSelected ? AppColors.navyBlue : AppColors.lightGray,
          borderRadius: BorderRadius.circular(12),
        ),
        child: Column(
          children: [
            Text(
              ArabicDate.dayName(date),
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 14,
                fontWeight: FontWeight.w700,
                color: isSelected ? AppColors.white : AppColors.navyBlue,
              ),
            ),
            const SizedBox(height: 3),
            Text(
              ArabicDate.shortDate(date),
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 12,
                color: isSelected ? AppColors.white : AppColors.navyBlue,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
