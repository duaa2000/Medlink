import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../models/queue_visit.dart';
import '../services/session_service.dart';
import 'weekly_schedule_controller.dart';

/// شاشة "جدول المواعيد": تعرض طابور أي يوم يختاره الطاقم، مقروءًا من
/// الخادم مباشرة (`GET /sessions/by-date/{date}` ثم `/visits`، §7.1/§7.3).
///
/// لا تحتفظ بنسخة محلية من المواعيد: كل تغيير يوم هو نداء جديد، فالطابور
/// المعروض هو حالة الخادم الحقيقية لذلك اليوم لا لقطة قديمة.
class TableAppointmentsController extends GetxController {
  TableAppointmentsController({SessionService? sessionService})
    : _sessions = sessionService ?? SessionService();

  final SessionService _sessions;

  final Rx<DateTime> viewedDate = _dateOnly(DateTime.now()).obs;
  final RxString searchQuery = ''.obs;

  final RxList<QueueVisit> visits = <QueueVisit>[].obs;
  final RxBool isLoading = false.obs;
  final RxnString loadError = RxnString();

  static DateTime _dateOnly(DateTime date) =>
      DateTime(date.year, date.month, date.day);

  WeeklyScheduleController get _schedule => Get.find<WeeklyScheduleController>();

  bool get isViewingToday => viewedDate.value == _dateOnly(DateTime.now());

  /// التنقّل للخلف متاح دومًا: مراجعة يوم ماضٍ قراءة مشروعة، والخادم يرفض
  /// توليد جلسة لتاريخ ماضٍ لم يعمل أصلًا فيظهر كيوم بلا دوام.
  bool get canGoToPreviousDay => true;

  List<QueueVisit> get appointmentsForViewedDate {
    final query = searchQuery.value.trim();
    if (query.isEmpty) return visits.toList();
    return visits.where((v) => v.patientName.contains(query)).toList();
  }

  int get bookedCount => appointmentsForViewedDate.length;

  @override
  void onInit() {
    super.onInit();
    load();
  }

  Future<void> load() async {
    isLoading.value = true;
    loadError.value = null;

    try {
      final session = await _sessions.forDate(viewedDate.value);
      final queue = await _sessions.visits(session.id);
      visits.assignAll(queue.items);
    } on ApiException catch (e) {
      // يوم بلا دوام ليس فشلًا تقنيًا — يُعرض كرسالة لا كخطأ اتصال.
      visits.clear();
      loadError.value = e.message;
    } finally {
      isLoading.value = false;
    }
  }

  void goToNextDay() {
    viewedDate.value = viewedDate.value.add(const Duration(days: 1));
    load();
  }

  void goToPreviousDay() {
    viewedDate.value = viewedDate.value.subtract(const Duration(days: 1));
    load();
  }

  void goToToday() {
    viewedDate.value = _dateOnly(DateTime.now());
    load();
  }

  void goToDate(DateTime date) {
    viewedDate.value = _dateOnly(date);
    load();
  }

  void setSearchQuery(String value) {
    searchQuery.value = value;
  }

  /// أيام العمل القادمة حسب الجدول الأسبوعي الحقيقي للعيادة — اليوم غير
  /// المفعّل لا جلسة له أصلًا فلا معنى لعرضه للاختيار.
  List<DateTime> get selectableDates {
    final result = <DateTime>[];
    var cursor = _dateOnly(DateTime.now());

    for (var scanned = 0; scanned < 60; scanned++) {
      if (_schedule.isDayEnabled(cursor)) result.add(cursor);
      cursor = cursor.add(const Duration(days: 1));
    }

    if (!result.contains(viewedDate.value)) result.add(viewedDate.value);
    result.sort();
    return result;
  }
}
