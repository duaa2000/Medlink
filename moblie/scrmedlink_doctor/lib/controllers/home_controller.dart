import 'dart:async';

import 'package:get/get.dart';

import '../core/utils/arabic_date.dart';
import '../models/patient_appointment.dart';

/// يحمل قائمة انتظار المرضى وحالة "استقبال المواعيد" للشاشة الرئيسية عبر
/// كل الشاشات (permanent — راجع تسجيله في main.dart). حالات عرض الرئيسية
/// الثلاث (فارغة / قائمة قبل البدء / المريض الحالي بعد البدء) كلها تُشتق
/// من [queue] و[sessionStarted] هنا، لا من ملفات/شاشات منفصلة.
class HomeController extends GetxController {
  /// كل المواعيد بكل التواريخ (الماضية والمستقبلية) — هذا هو مصدر البيانات
  /// المشترك الذي تُصفّيه شاشة "جدول المواعيد" (TableAppointmentsController)
  /// حسب اليوم المعروض هناك. الشاشة الرئيسية نفسها تعرض فقط مواعيد
  /// [today] عبر [todaysQueue] أدناه — إضافة مريض بتاريخ مستقبلي مثلاً لا
  /// يجب أن يظهر في قائمة انتظار اليوم أو يصبح "المريض الحالي".
  final RxList<PatientAppointment> queue = <PatientAppointment>[].obs;
  final RxBool sessionStarted = false.obs;
  final Rx<DateTime> today = DateTime.now().obs;

  Timer? _clockTimer;

  static DateTime _dateOnly(DateTime date) => DateTime(date.year, date.month, date.day);

  /// مواعيد اليوم الحالي فقط (راجع تعليق [queue]).
  List<PatientAppointment> get todaysQueue =>
      queue.where((a) => _dateOnly(a.date) == _dateOnly(today.value)).toList();

  int get totalBooked => todaysQueue.length;

  String get dateLabel => ArabicDate.fullDate(today.value);

  /// المريض الحالي هو أول عنصر في مواعيد اليوم، وفقط بعد الضغط على "ابدأ
  /// استقبال المواعيد".
  PatientAppointment? get currentPatient {
    final today = todaysQueue;
    return sessionStarted.value && today.isNotEmpty ? today.first : null;
  }

  /// بقية مواعيد اليوم (بعد استبعاد المريض الحالي إن كان الاستقبال قد بدأ).
  List<PatientAppointment> get remainingQueue {
    final today = todaysQueue;
    return sessionStarted.value && today.isNotEmpty
        ? today.skip(1).toList()
        : today;
  }

  @override
  void onInit() {
    super.onInit();
    // تحديث تلقائي لتاريخ اليوم (لا حاجة لأسرع من كل دقيقة بما أن المعروض
    // تاريخ فقط بلا وقت، لكن هذا يضمن صحته تلقائيًا لو تُرك التطبيق مفتوحًا
    // عبر منتصف الليل).
    _clockTimer = Timer.periodic(const Duration(minutes: 1), (_) {
      today.value = DateTime.now();
    });
  }

  @override
  void onClose() {
    _clockTimer?.cancel();
    super.onClose();
  }

  void addPatient(PatientAppointment appointment) {
    queue.add(appointment);
  }

  void startReceiving() {
    sessionStarted.value = true;
  }

  void cancelAppointment(PatientAppointment appointment) {
    queue.remove(appointment);
  }

  /// تأجيل موعد واحد أو عدة مواعيد (تأجيل فردي من قائمة مريض، أو تأجيل
  /// جماعي لكل مواعيد اليوم من زر الرئيسية) "ليوم آخر". الاسم/الأسماء
  /// تنتقل فعليًا لليوم الجديد. [newTimes] اختياري: وقت جديد لكل موعد
  /// (بالمرجع نفسه)؛ ما لم يُذكَر فيه موعد يبقى وقته الأصلي كما هو على
  /// اليوم الجديد.
  void postponeToDay({
    required List<PatientAppointment> appointments,
    required DateTime newDate,
    Map<PatientAppointment, String>? newTimes,
  }) {
    for (final appointment in appointments) {
      appointment.date = newDate;
      final newTime = newTimes?[appointment];
      if (newTime != null) appointment.time = newTime;
      appointment.status = AppointmentStatus.postponed;
    }
    queue.refresh();
  }

  /// تأجيل موعد واحد أو عدة مواعيد "لوقت آخر" (نفس اليوم) — كلها تأخذ
  /// [newTime] نفسه.
  void postponeToTime({
    required List<PatientAppointment> appointments,
    required String newTime,
  }) {
    for (final appointment in appointments) {
      appointment.time = newTime;
      appointment.status = AppointmentStatus.postponed;
    }
    queue.refresh();
  }

  /// "معاينة الآن": يجعل هذا المريض هو المريض الحالي فورًا (يُنقَل لمقدمة
  /// القائمة)، ويبدأ الاستقبال تلقائيًا إن لم يكن قد بدأ بعد.
  void moveToCurrent(PatientAppointment appointment) {
    queue.remove(appointment);
    queue.insert(0, appointment);
    sessionStarted.value = true;
  }

  /// "انتهت المعاينة": إنهاء دور المريض الحالي والانتقال تلقائيًا للتالي.
  /// يحذف المريض الحالي بعينه من [queue] (وليس بحسب الفهرس 0 المطلق فيها،
  /// فقد تسبقه مواعيد بتواريخ أخرى — راجع تعليق [queue]).
  void finishCurrentExamination() {
    final current = currentPatient;
    if (current != null) queue.remove(current);
  }

  /// "لم يحضر": المريض الحالي لم يحضر، يُزال ونتابع مع التالي.
  void markCurrentAsNoShow() {
    final current = currentPatient;
    if (current != null) queue.remove(current);
  }

  /// إعادة ترتيب قائمة الانتظار (باستثناء المريض الحالي إن وُجد) بالسحب.
  /// oldIndex/newIndex فهارس ضمن [remainingQueue] (مواعيد اليوم فقط) كما
  /// تراها الواجهة، لا فهارس [queue] الكاملة — فقد تتخللها مواعيد بتواريخ
  /// أخرى، فيُترجَم الموضع فعليًا عبر هوية العنصر بدل الفهرس المطلق.
  void reorderRemaining(int oldIndex, int newIndex) {
    final remaining = remainingQueue;
    if (oldIndex < 0 || oldIndex >= remaining.length) return;

    final item = remaining[oldIndex];
    queue.remove(item);

    final updatedRemaining = remainingQueue;
    final insertBeforeIndex = newIndex.clamp(0, updatedRemaining.length);
    final actualIndex = insertBeforeIndex == updatedRemaining.length
        ? queue.length
        : queue.indexOf(updatedRemaining[insertBeforeIndex]);
    queue.insert(actualIndex, item);
  }
}
