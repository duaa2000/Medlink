import 'package:flutter/material.dart';
import 'package:get/get.dart';

/// يدير حالة شاشة "الإعدادات العامة" (الخطوة 1 من 2). كل الإعدادات هنا
/// مطلوبة (Required) باستثناء حقل "تعليمات للمرضى" الذي يبقى اختياريًا
/// للطبيب. لا يحمل أي إشارة لـ BuildContext — اختيار الوقت (showTimePicker)
/// يبقى مسؤولية الشاشة (View)، والـController يُحدَّث بنتيجته فقط.
class GeneralSettingsController extends GetxController {
  // ===========================================================================
  // إعدادات المواعيد اليومية
  // ===========================================================================

  /// عدد المرضى: يُدخله الطبيب/السكرتيرة يدويًا (لا قيمة افتراضية حقيقية —
  /// أي رقم ظاهر في التصميم هو مثال توضيحي فقط، وليس Default قابلاً للإرسال
  /// دون تدخّل المستخدم).
  final TextEditingController dailyMaxPatientsController =
      TextEditingController();
  final RxnString dailyMaxPatientsError = RxnString();

  final Rx<TimeOfDay> fromTime = const TimeOfDay(hour: 9, minute: 0).obs;
  final Rx<TimeOfDay> toTime = const TimeOfDay(hour: 13, minute: 0).obs;

  // ===========================================================================
  // إعدادات المواعيد السابقة
  // ===========================================================================

  final TextEditingController previousMaxPatientsController =
      TextEditingController();
  final RxnString previousMaxPatientsError = RxnString();

  // ===========================================================================
  // الإعدادات الافتراضية (تعليمات، كلفة المعاينة، مدة الموعد)
  // ===========================================================================

  /// اختياري بالكامل — الطبيب غير مُلزَم بتعبئته.
  final TextEditingController instructionsController = TextEditingController();

  final TextEditingController examinationCostController =
      TextEditingController();
  final RxnString examinationCostError = RxnString();

  /// من 10 دقائق إلى 60 دقيقة (ساعة كاملة)، بفارق 5 دقائق بين كل قيمة والتي
  /// تليها: 10, 15, 20, 25, 30, 35, 40, 45, 50, 55, 60.
  static const List<int> appointmentDurationOptions = [
    10,
    15,
    20,
    25,
    30,
    35,
    40,
    45,
    50,
    55,
    60,
  ];

  final RxInt appointmentDuration = 20.obs;

  void setAppointmentDuration(int minutes) {
    appointmentDuration.value = minutes;
  }

  void setFromTime(TimeOfDay time) => fromTime.value = time;

  void setToTime(TimeOfDay time) => toTime.value = time;

  String formatTime(TimeOfDay time) {
    final hour = time.hourOfPeriod == 0 ? 12 : time.hourOfPeriod;
    final minute = time.minute.toString().padLeft(2, '0');
    final period = time.period == DayPeriod.am ? 'ص' : 'م';
    return '$period ${hour.toString().padLeft(2, '0')}:$minute';
  }

  // ===========================================================================
  // التحقق (كل الحقول مطلوبة عدا instructionsController)
  // ===========================================================================

  String? _requiredPositiveNumber(String value, String emptyMessage) {
    final trimmed = value.trim();
    if (trimmed.isEmpty) return emptyMessage;
    final parsed = int.tryParse(trimmed);
    if (parsed == null || parsed <= 0) return 'قيمة غير صحيحة';
    return null;
  }

  /// يُشغَّل عند الضغط على "المتابعة للجدول الأسبوعي". يُحدّث رسائل الخطأ
  /// تحت كل حقل غير صالح، ويُعيد true فقط إذا كانت كل الحقول المطلوبة
  /// صحيحة (باستثناء تعليمات المرضى، دائمًا صالحة لأنها اختيارية).
  bool validate() {
    dailyMaxPatientsError.value = _requiredPositiveNumber(
      dailyMaxPatientsController.text,
      'عدد المرضى مطلوب',
    );
    previousMaxPatientsError.value = _requiredPositiveNumber(
      previousMaxPatientsController.text,
      'عدد المرضى مطلوب',
    );
    examinationCostError.value = _requiredPositiveNumber(
      examinationCostController.text,
      'كلفة المعاينة مطلوبة',
    );

    return dailyMaxPatientsError.value == null &&
        previousMaxPatientsError.value == null &&
        examinationCostError.value == null;
  }

  @override
  void onClose() {
    dailyMaxPatientsController.dispose();
    previousMaxPatientsController.dispose();
    instructionsController.dispose();
    examinationCostController.dispose();
    super.onClose();
  }
}
