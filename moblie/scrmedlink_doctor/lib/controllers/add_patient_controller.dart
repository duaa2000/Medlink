import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../core/utils/arabic_date.dart';
import '../core/utils/validators.dart';
import '../models/patient_appointment.dart';
import 'home_controller.dart';
import 'notifications_controller.dart';

/// يدير حالة شاشة "إضافة مريض": اسم/رقم هاتف المريض، وقسمي "اختر
/// التاريخ"/"اختر الوقت" القابلين للتفعيل/التعطيل (كما في التصميم)، وعند
/// التفعيل يصبح اختيار قيمة منهما مطلوبًا.
///
/// ملاحظة نطاق: لا يوجد بعد أي API فعلي في الباكند لإنشاء مريض/موعد، فهذه
/// الشاشة تُنجز التحقق المحلي فقط، ثم تُسجّل إشعارًا محليًا وتعود للرئيسية
/// — الربط الحقيقي بالباكند خطوة لاحقة منفصلة (تمامًا كما شاشات الإعدادات
/// الحالية).
class AddPatientController extends GetxController {
  final TextEditingController nameController = TextEditingController();
  final TextEditingController phoneController = TextEditingController();

  final RxnString nameError = RxnString();
  final RxnString phoneError = RxnString();
  final RxnString dateError = RxnString();
  final RxnString timeError = RxnString();

  final RxBool hasSubmittedOnce = false.obs;

  final RxBool isDateSectionEnabled = true.obs;
  final RxBool isTimeSectionEnabled = true.obs;

  /// الأيام الستة القادمة ابتداءً من اليوم.
  final List<DateTime> dateOptions = List.generate(
    6,
    (i) => DateTime.now().add(Duration(days: i)),
  );

  static const List<String> timeOptions = [
    '09:00',
    '09:30',
    '10:00',
    '10:30',
    '11:00',
    '11:30',
  ];

  final RxnInt selectedDateIndex = RxnInt();
  final RxnInt selectedTimeIndex = RxnInt(2); // 10:00 مُختار افتراضيًا

  void toggleDateSection(bool value) {
    isDateSectionEnabled.value = value;
    if (!value) dateError.value = null;
  }

  void toggleTimeSection(bool value) {
    isTimeSectionEnabled.value = value;
    if (!value) timeError.value = null;
  }

  void selectDate(int index) {
    selectedDateIndex.value = index;
    dateError.value = null;
  }

  void selectTime(int index) {
    selectedTimeIndex.value = index;
    timeError.value = null;
  }

  void onNameChanged(String value) {
    if (hasSubmittedOnce.value) nameError.value = Validators.patientName(value);
  }

  void onPhoneChanged(String value) {
    if (hasSubmittedOnce.value) phoneError.value = Validators.syrianPhone(value);
  }

  bool _validate() {
    hasSubmittedOnce.value = true;

    nameError.value = Validators.patientName(nameController.text);
    phoneError.value = Validators.syrianPhone(phoneController.text);

    dateError.value = (isDateSectionEnabled.value && selectedDateIndex.value == null)
        ? 'يرجى اختيار تاريخ الموعد'
        : null;

    timeError.value = (isTimeSectionEnabled.value && selectedTimeIndex.value == null)
        ? 'يرجى اختيار وقت الموعد'
        : null;

    return nameError.value == null &&
        phoneError.value == null &&
        dateError.value == null &&
        timeError.value == null;
  }

  /// يُستدعى عند الضغط على "إضافة". يُعيد true عند نجاح التحقق (وعندها
  /// يكون قد سجّل إشعار "تمت الإضافة" في [NotificationsController])، أو
  /// false مع رسائل خطأ تحت الحقول المعنية.
  bool submit() {
    if (!_validate()) return false;

    final selectedDate = isDateSectionEnabled.value && selectedDateIndex.value != null
        ? dateOptions[selectedDateIndex.value!]
        : DateTime.now();

    final patientName = nameController.text.trim();
    final selectedTime =
        isTimeSectionEnabled.value && selectedTimeIndex.value != null
        ? timeOptions[selectedTimeIndex.value!]
        : '';

    // يظهر المريض فعليًا في قائمة انتظار الرئيسية (Home)، وفي جدول
    // المواعيد لنفس اليوم/الوقت المُختارين...
    Get.find<HomeController>().addPatient(
      PatientAppointment(
        name: patientName,
        phone: phoneController.text.trim(),
        date: selectedDate,
        time: selectedTime,
      ),
    );

    // ...ويُسجَّل إشعار بذلك.
    Get.find<NotificationsController>().addPatientAddedNotification(
      patientName: patientName,
      dateLabel: ArabicDate.shortDate(selectedDate),
      dayLabel: ArabicDate.dayName(selectedDate),
    );

    return true;
  }

  @override
  void onClose() {
    nameController.dispose();
    phoneController.dispose();
    super.onClose();
  }
}
