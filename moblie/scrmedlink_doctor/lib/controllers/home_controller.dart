import 'dart:async';

import 'package:get/get.dart';

import '../core/utils/arabic_date.dart';
import '../models/patient_appointment.dart';

/// يحمل قائمة انتظار المرضى وحالة "استقبال المواعيد" للشاشة الرئيسية عبر
/// كل الشاشات (permanent — راجع تسجيله في main.dart). حالات عرض الرئيسية
/// الثلاث (فارغة / قائمة قبل البدء / المريض الحالي بعد البدء) كلها تُشتق
/// من [queue] و[sessionStarted] هنا، لا من ملفات/شاشات منفصلة.
class HomeController extends GetxController {
  final RxList<PatientAppointment> queue = <PatientAppointment>[].obs;
  final RxBool sessionStarted = false.obs;
  final Rx<DateTime> today = DateTime.now().obs;

  Timer? _clockTimer;

  int get totalBooked => queue.length;

  String get dateLabel => ArabicDate.fullDate(today.value);

  /// المريض الحالي هو أول عنصر في القائمة، وفقط بعد الضغط على "ابدأ
  /// استقبال المواعيد".
  PatientAppointment? get currentPatient =>
      sessionStarted.value && queue.isNotEmpty ? queue.first : null;

  /// بقية القائمة (بعد استبعاد المريض الحالي إن كان الاستقبال قد بدأ).
  List<PatientAppointment> get remainingQueue =>
      sessionStarted.value && queue.isNotEmpty
      ? queue.skip(1).toList()
      : queue.toList();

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

  /// يُستدعى من شاشة "تأجيل المواعيد" بعد الحفظ — يضع شارة "مؤجل" على
  /// الموعد في القائمة (اليوم/الوقت الجديدان يُستخدمان فقط لنص الإشعار
  /// حاليًا، لا يوجد بعد حقل تاريخ/وقت مخزَّن على النموذج نفسه).
  void postponeAppointment(PatientAppointment appointment) {
    appointment.status = AppointmentStatus.postponed;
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
  void finishCurrentExamination() {
    if (queue.isNotEmpty) queue.removeAt(0);
  }

  /// "لم يحضر": المريض الحالي لم يحضر، يُزال ونتابع مع التالي.
  void markCurrentAsNoShow() {
    if (queue.isNotEmpty) queue.removeAt(0);
  }

  /// إعادة ترتيب قائمة الانتظار (باستثناء المريض الحالي إن وُجد) بالسحب —
  /// أرقام الأدوار المعروضة تُشتق من الموضع الجديد تلقائيًا فور إعادة
  /// البناء، فلا حاجة لتحديثها يدويًا. تُستخدم كـ onReorderItem
  /// (Flutter الحديث)، الذي يُمرِّر newIndex مُصحَّحًا مسبقًا بعد حذف
  /// العنصر من oldIndex.
  void reorderRemaining(int oldIndex, int newIndex) {
    final offset = sessionStarted.value && queue.isNotEmpty ? 1 : 0;
    final item = queue.removeAt(oldIndex + offset);
    queue.insert(newIndex + offset, item);
  }
}
