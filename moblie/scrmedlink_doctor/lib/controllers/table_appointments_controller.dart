import 'package:get/get.dart';

import '../models/patient_appointment.dart';
import 'home_controller.dart';
import 'weekly_schedule_controller.dart';

/// يدير حالة شاشة "جدول المواعيد": اليوم المعروض حاليًا، والتنقّل
/// بينه وبين الأيام التالية/السابقة، والبحث باسم المريض. يقرأ قائمة
/// المواعيد من [HomeController] نفسه (نفس مصدر بيانات الرئيسية، مُفلترة
/// حسب اليوم المعروض) بدل الاحتفاظ بنسخة منفصلة.
class TableAppointmentsController extends GetxController {
  final Rx<DateTime> viewedDate = _dateOnly(DateTime.now()).obs;
  final RxString searchQuery = ''.obs;

  static DateTime _dateOnly(DateTime date) => DateTime(date.year, date.month, date.day);

  HomeController get _home => Get.find<HomeController>();
  WeeklyScheduleController get _schedule => Get.find<WeeklyScheduleController>();

  bool get isViewingToday => viewedDate.value == _dateOnly(DateTime.now());

  /// حسب الطلب: يظهر سهم "اليوم التالي" دائمًا، بينما سهم "اليوم السابق"
  /// يظهر فقط بعد التحرك للأمام عن اليوم الحالي (لا يمكن الرجوع لما قبل
  /// اليوم).
  bool get canGoToPreviousDay => !isViewingToday;

  List<PatientAppointment> get appointmentsForViewedDate {
    final matching = _home.queue.where((a) => _dateOnly(a.date) == viewedDate.value);
    final query = searchQuery.value.trim();
    if (query.isEmpty) return matching.toList();
    return matching.where((a) => a.name.contains(query)).toList();
  }

  int get bookedCount => appointmentsForViewedDate.length;

  void goToNextDay() {
    viewedDate.value = viewedDate.value.add(const Duration(days: 1));
  }

  void goToPreviousDay() {
    if (!canGoToPreviousDay) return;
    viewedDate.value = viewedDate.value.subtract(const Duration(days: 1));
  }

  void goToToday() {
    viewedDate.value = _dateOnly(DateTime.now());
  }

  void goToDate(DateTime date) {
    viewedDate.value = _dateOnly(date);
  }

  void setSearchQuery(String value) {
    searchQuery.value = value;
  }

  /// الأيام القادمة (بدءًا من اليوم) التي تقع ضمن الجدول الأسبوعي المفعَّل
  /// فقط — لقائمة "اختر تاريخ".
  List<DateTime> get enabledUpcomingDates {
    final result = <DateTime>[];
    var cursor = _dateOnly(DateTime.now());
    var scanned = 0;
    while (result.length < 14 && scanned < 60) {
      if (_schedule.isDayEnabled(cursor)) result.add(cursor);
      cursor = cursor.add(const Duration(days: 1));
      scanned++;
    }
    return result;
  }
}
