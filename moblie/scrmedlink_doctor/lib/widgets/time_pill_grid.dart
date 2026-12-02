import 'package:flutter/material.dart';

import '../core/constants/app_colors.dart';

/// شبكة اختيار وقت (عمودان × 3 صفوف) من قائمة نصية جاهزة (مثل "09:00").
/// مشتركة بين "إضافة مريض" و"تأجيل المواعيد".
class TimePillGrid extends StatelessWidget {
  const TimePillGrid({
    super.key,
    required this.options,
    required this.selectedIndex,
    required this.onSelect,
  });

  final List<String> options;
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
                  label: options[rightIndex],
                  isSelected: selectedIndex == rightIndex,
                  onTap: () => onSelect(rightIndex),
                ),
              ),
              if (hasLeft) ...[
                const SizedBox(width: 12),
                Expanded(
                  child: _pill(
                    label: options[leftIndex],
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
    required String label,
    required bool isSelected,
    required VoidCallback onTap,
  }) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(12),
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 12),
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: isSelected ? AppColors.navyBlue : AppColors.lightGray,
          borderRadius: BorderRadius.circular(12),
        ),
        child: Text(
          label,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 14,
            fontWeight: FontWeight.w600,
            color: isSelected ? AppColors.white : AppColors.navyBlue,
          ),
        ),
      ),
    );
  }
}
