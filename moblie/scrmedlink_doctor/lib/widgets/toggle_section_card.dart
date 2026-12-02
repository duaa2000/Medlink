import 'package:flutter/material.dart';

import '../core/constants/app_colors.dart';

/// بطاقة قسم بعنوان في شريط رمادي، مع محتوى أبيض تحته. تدعم نمطين:
/// - [showSwitch] = true: الشريط يحوي مفتاح تفعيل/تعطيل، والمحتوى يظهر
///   فقط عند [enabled] (مثل قسمي "اختر التاريخ/الوقت" في إضافة مريض).
/// - [showSwitch] = false: عنوان ثابت بلا مفتاح، والمحتوى ظاهر دائمًا
///   (مثل قسم "اختر التاريخ" في تأجيل المواعيد).
///
/// مُستخرَجة كمكوّن مشترك حتى لا يتكرر نفس البناء بين أكثر من شاشة.
class ToggleSectionCard extends StatelessWidget {
  const ToggleSectionCard({
    super.key,
    required this.title,
    required this.child,
    this.showSwitch = true,
    this.enabled = true,
    this.onToggle,
    this.errorText,
  }) : assert(
         !showSwitch || onToggle != null,
         'onToggle مطلوب عندما showSwitch=true',
       );

  final String title;
  final Widget child;
  final bool showSwitch;
  final bool enabled;
  final ValueChanged<bool>? onToggle;
  final String? errorText;

  @override
  Widget build(BuildContext context) {
    final isBodyVisible = !showSwitch || enabled;

    return Container(
      width: double.infinity,
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: const Color(0xFFE4E4E4)),
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Container(
            height: 46,
            padding: const EdgeInsets.symmetric(horizontal: 14),
            decoration: const BoxDecoration(color: Color(0xFFF4F4F4)),
            child: Row(
              children: [
                Text(
                  title,
                  textDirection: TextDirection.rtl,
                  textAlign: TextAlign.right,
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 16,
                    fontWeight: FontWeight.w600,
                    color: AppColors.navyBlue,
                  ),
                ),
                const Spacer(),
                if (showSwitch)
                  Switch(
                    value: enabled,
                    thumbColor: const WidgetStatePropertyAll(AppColors.white),
                    activeTrackColor: AppColors.green,
                    onChanged: onToggle,
                  ),
              ],
            ),
          ),
          if (isBodyVisible)
            Padding(padding: const EdgeInsets.all(14), child: child),
          if (errorText != null && errorText!.isNotEmpty)
            Padding(
              padding: const EdgeInsetsDirectional.only(
                start: 14,
                end: 14,
                bottom: 12,
              ),
              child: Text(
                errorText!,
                textDirection: TextDirection.rtl,
                textAlign: TextAlign.right,
                style: const TextStyle(
                  color: Color(0xFFD32F2F),
                  fontSize: 12,
                  fontWeight: FontWeight.w600,
                ),
              ),
            ),
        ],
      ),
    );
  }
}
