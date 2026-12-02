import 'package:flutter/material.dart';

import '../core/constants/app_colors.dart';

/// زر بتدرّج لوني موحَّد (`AppColors.buttonGradient`) — بديل عن
/// `ElevatedButton` أحادي اللون، لتطابق كل الأزرار الرئيسية في التطبيق تدرّج
/// زر "تسجيل الدخول".
///
/// افتراضيًا يبقى بنفس التدرّج حتى عند `onPressed: null` (حالة انشغال مؤقتة
/// تعرض مؤشر دوران بدل النص، لا حالة "غير متاح"). مرّر [dimWhenDisabled]
/// للأزرار التي تملك حالة تعطُّل حقيقية (كزر لم يحن وقته بعد) فتُعتّم
/// بصريًا عند `onPressed: null`، مطابقةً لما كانت تفعله بـ`disabledBackgroundColor`
/// قبل هذا الاستبدال.
class GradientButton extends StatelessWidget {
  const GradientButton({
    super.key,
    required this.onPressed,
    required this.child,
    this.borderRadius = 18,
    this.dimWhenDisabled = false,
  });

  final VoidCallback? onPressed;
  final Widget child;
  final double borderRadius;
  final bool dimWhenDisabled;

  @override
  Widget build(BuildContext context) {
    final dimmed = dimWhenDisabled && onPressed == null;

    return Opacity(
      opacity: dimmed ? 0.4 : 1.0,
      child: Material(
        color: Colors.transparent,
        clipBehavior: Clip.antiAlias,
        borderRadius: BorderRadius.circular(borderRadius),
        elevation: 2,
        shadowColor: Colors.black26,
        child: Ink(
          decoration: BoxDecoration(
            gradient: AppColors.buttonGradient,
            borderRadius: BorderRadius.circular(borderRadius),
          ),
          child: InkWell(
            onTap: onPressed,
            borderRadius: BorderRadius.circular(borderRadius),
            child: Center(child: child),
          ),
        ),
      ),
    );
  }
}
