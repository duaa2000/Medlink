import 'package:flutter/material.dart';

class AppColors {
  static const Color green = Color(0xFF399391);
  static const Color navyBlue = Color(0xFF0F2E4A);
  static const Color lightGreen = Color(0xFFE5F5F4);
  static const Color white = Color(0xFFFFFFFF);
  static const Color lightGray = Color(0xFFF3F4F5);
  static const Color darkGray = Color(0xFFC4CBCC);
  static const Color dark1Green = Color(0xFF256868);
  static const Color dark2Green = Color(0xFF004655);

  /// كحلي أخفّ لتلميحات الحقول والعناصر المعطَّلة — بديل الرمادي الباهت في
  /// النصوص (طلب صريح)، ويبقى التلميح مميَّزًا عن القيمة المكتوبة فعلًا.
  static const Color navyHint = Color(0x8C0F2E4A);

  /// نفس تدرّج زر "تسجيل الدخول" — مُوحَّد الآن لكل الأزرار الرئيسية، وهو ما
  /// يُبقي حضور الأخضر متناسقًا عبر التطبيق رغم أن الترويسات كحلي مسطَّح.
  static const Gradient buttonGradient = LinearGradient(
    begin: Alignment.centerRight,
    end: Alignment.centerLeft,
    colors: [dark2Green, navyBlue],
  );
}
