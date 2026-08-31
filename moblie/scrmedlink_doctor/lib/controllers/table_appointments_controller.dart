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

  /// سهم "اليوم التالي" يظهر دائمًا. سهم "اليوم السابق" يظهر دائمًا أثناء
  /// التنقّل للأمام (للعودة نحو اليوم الحالي)، وأيضًا من اليوم الحالي نفسه
  /// إن وُجدت مواعيد سابقة له فعلاً (معاينات سابقة منجزة أو غير منجزة) —
  /// حتى يمكن مراجعتها، لا حجب أي تاريخ فيه بيانات فعلية.
  bool get canGoToPreviousDay {
    if (!isViewingToday) return true;
    final dayBefore = viewedDate.value.subtract(const Duration(days: 1));
    return _home.queue.any((a) => !_dateOnly(a.date).isAfter(dayBefore));
  }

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

  /// لقائمة "اختر تاريخ": اتحاد (أ) الأيام القادمة المفعّلة بالجدول
  /// الأسبوعي (للحجز المستقبلي، حتى بلا مواعيد فيها بعد) و(ب) كل يوم فيه
  /// موعد فعليًا — ماضيًا أو مستقبلًا، مفعّلاً بالجدول الأسبوعي أو لا —
  /// حتى لا يُحجب أي يوم فيه حجوزات فعلية عن هذه القائمة.
  List<DateTime> get selectableDates {
    final result = <DateTime>{};

    var cursor = _dateOnly(DateTime.now());
    var scanned = 0;
    while (scanned < 60) {
      if (_schedule.isDayEnabled(cursor)) result.add(cursor);
      cursor = cursor.add(const Duration(days: 1));
      scanned++;
    }

    for (final appointment in _home.queue) {
      result.add(_dateOnly(appointment.date));
    }

    return result.toList()..sort();
  }
}
