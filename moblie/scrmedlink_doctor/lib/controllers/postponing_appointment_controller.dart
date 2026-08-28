import 'package:get/get.dart';

import '../core/utils/arabic_date.dart';
import '../models/patient_appointment.dart';
import 'home_controller.dart';
import 'notifications_controller.dart';

/// أي تبويب مفعّل حاليًا في شاشة "تأجيل المواعيد": ليوم آخر (تُعرض معه
/// إمكانية اختيار وقت أيضًا، اختياريًا) أو لوقت آخر فقط (نفس اليوم).
enum PostponeMode { day, time }

/// يدير حالة شاشة "تأجيل المواعيد" لموعد مريض واحد محدَّد [patient].
class PostponingAppointmentController extends GetxController {
  PostponingAppointmentController({required this.patient});

  final PatientAppointment patient;

  final Rx<PostponeMode> mode = PostponeMode.day.obs;

  /// الأيام الستة القادمة ابتداءً من الغد (تأجيل "ليوم آخر" منطقيًا لا
  /// يشمل اليوم نفسه).
  final List<DateTime> dateOptions = List.generate(
    6,
    (i) => DateTime.now().add(Duration(days: i + 1)),
  );

  static const List<String> timeOptions = [
    '09:00',
    '09:30',
    '10:00',
    '10:30',
    '11:00',
    '11:30',
  ];

  // تبويب "ليوم آخر": التاريخ مطلوب دائمًا، والوقت اختياري (Switch).
  final RxnInt selectedDateIndex = RxnInt();
  final RxBool isTimeOptionalSectionEnabled = false.obs;
  final RxnInt selectedTimeIndexForDay = RxnInt();

  // تبويب "لوقت آخر": الوقت وحده مطلوب.
  final RxnInt selectedTimeIndexOnly = RxnInt();

  final RxnString dateError = RxnString();
  final RxnString timeError = RxnString();

  void setMode(PostponeMode value) {
    mode.value = value;
    dateError.value = null;
    timeError.value = null;
  }

  void toggleTimeOptionalSection(bool value) {
    isTimeOptionalSectionEnabled.value = value;
    if (!value) timeError.value = null;
  }

  void selectDate(int index) {
    selectedDateIndex.value = index;
    dateError.value = null;
  }

  void selectTimeForDay(int index) {
    selectedTimeIndexForDay.value = index;
    timeError.value = null;
  }

  void selectTimeOnly(int index) {
    selectedTimeIndexOnly.value = index;
    timeError.value = null;
  }

  bool _validate() {
    if (mode.value == PostponeMode.day) {
      dateError.value = selectedDateIndex.value == null ? 'يرجى اختيار اليوم الجديد' : null;
      timeError.value =
          (isTimeOptionalSectionEnabled.value && selectedTimeIndexForDay.value == null)
          ? 'يرجى اختيار الوقت الجديد'
          : null;
      return dateError.value == null && timeError.value == null;
    }

    timeError.value = selectedTimeIndexOnly.value == null ? 'يرجى اختيار الوقت الجديد' : null;
    return timeError.value == null;
  }

  /// يُستدعى عند "حفظ". يُعيد true عند النجاح (وعندها يكون قد حدَّث حالة
  /// الموعد إلى "مؤجل" في [HomeController] وسجَّل إشعارًا)، أو false مع
  /// رسائل خطأ تحت الحقول المعنية.
  bool save() {
    if (!_validate()) return false;

    Get.find<HomeController>().postponeAppointment(patient);

    final notifications = Get.find<NotificationsController>();

    if (mode.value == PostponeMode.day) {
      final date = dateOptions[selectedDateIndex.value!];
      final timeLabel =
          isTimeOptionalSectionEnabled.value && selectedTimeIndexForDay.value != null
          ? ' الساعة ${timeOptions[selectedTimeIndexForDay.value!]}'
          : '';
      notifications.addCustom(
        'تم تأجيل موعد ${patient.name} إلى يوم ${ArabicDate.dayName(date)} '
        'بتاريخ ${ArabicDate.shortDate(date)}$timeLabel.',
      );
    } else {
      final time = timeOptions[selectedTimeIndexOnly.value!];
      notifications.addCustom('تم تأجيل موعد ${patient.name} لوقت $time.');
    }

    return true;
  }
}
