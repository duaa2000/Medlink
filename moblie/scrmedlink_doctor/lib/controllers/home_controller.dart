import 'dart:async';

import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../core/utils/arabic_date.dart';
import '../models/clinic_session.dart';
import '../models/queue_visit.dart';
import '../services/session_service.dart';

/// نتيجة محاولة "معاينة الآن" حين يكون هناك مريض قيد المعاينة بالفعل:
/// الخادم يرفض بـ`409 CURRENT_PATIENT_EXISTS` ويُعيد اسمي المريضين ليقرر
/// الطاقم صراحةً إنهاء معاينة الأول (§8.1a).
class CurrentPatientConflict {
  const CurrentPatientConflict({
    required this.currentPatientName,
    required this.targetPatientName,
  });

  final String currentPatientName;
  final String targetPatientName;
}

/// حالة الشاشة الرئيسية، مقادة بالكامل من الخادم (STAFF_API_DOCS §7).
///
/// **الخادم هو المرجع الوحيد** للترتيب والسعة والحالة: لا يُعاد فرز الطابور
/// محليًا، ولا يُشتق "من هو المريض الحالي" من موضعه في القائمة، ولا يُقرَّر
/// تفعيل زر البدء من ساعة الجهاز. كل هذه تصل جاهزة في الاستجابة.
///
/// **النموذج التشغيلي (2026-09-20):** لا توجد خطوة "نداء". إنهاء معاينة
/// المريض الحالي (`completed`) يُدخل التالي تلقائيًا في نفس العملية، بينما
/// "لم يحضر" (`no_show`) يُفرغ الغرفة **بلا** إدخال أحد — فتظهر حالة "الغرفة
/// شاغرة" وتختار الموظفة التالي بنفسها عبر [examineNow].
class HomeController extends GetxController {
  HomeController({SessionService? sessionService})
    : _sessions = sessionService ?? SessionService();

  final SessionService _sessions;

  final Rx<DateTime> today = DateTime.now().obs;
  final Rxn<ClinicSession> session = Rxn<ClinicSession>();
  final RxList<QueueVisit> visits = <QueueVisit>[].obs;
  final Rxn<QueueVisit> currentPatient = Rxn<QueueVisit>();

  final RxBool isLoading = false.obs;
  final RxBool isBusy = false.obs;
  final RxnString loadError = RxnString();
  final RxnString actionError = RxnString();

  Timer? _clockTimer;

  String get dateLabel => ArabicDate.fullDate(today.value);

  /// إجمالي المحجوز كما يحسبه الخادم — لا يُشتق من طول القائمة، فالقائمة
  /// تستثني الملغاة افتراضيًا بينما العدّاد يعبّر عن الحجوزات النشطة (§7.2).
  int get totalBooked => session.value?.capacity.bookedCount ?? visits.length;

  /// المنتظرون: النشطون عدا من هو قيد المعاينة الآن.
  List<QueueVisit> get waitingQueue => visits
      .where((v) => v.status.isActive && v.status != VisitStatus.inProgress)
      .toList();

  bool get hasSession => session.value != null;

  bool get isSessionStarted => session.value?.isStarted ?? false;

  /// تفعيل زر "ابدأ استقبال المواعيد" يأتي من الخادم وحده (§7.8): الجلسة
  /// مفتوحة، لم تبدأ بعد، وبلغنا وقتها المخطط. لا حساب زمني محلي.
  bool get canStartSession => session.value?.canStart ?? false;

  /// الغرفة شاغرة رغم وجود منتظرين — تحدث بعد "لم يحضر" تحديدًا، لأن
  /// الإدخال التلقائي لا يعمل بعدها عمدًا.
  bool get isRoomFree =>
      isSessionStarted && currentPatient.value == null && waitingQueue.isNotEmpty;

  @override
  void onInit() {
    super.onInit();
    // يبقي التاريخ المعروض صحيحًا لو تُرك التطبيق مفتوحًا عبر منتصف الليل.
    _clockTimer = Timer.periodic(const Duration(minutes: 1), (_) {
      today.value = DateTime.now();
    });
  }

  @override
  void onClose() {
    _clockTimer?.cancel();
    super.onClose();
  }

  // ===========================================================================
  // التحميل
  // ===========================================================================

  Future<void> load() async {
    isLoading.value = true;
    loadError.value = null;

    try {
      final loaded = await _sessions.forDate(today.value);
      session.value = loaded;
      await _refreshQueue(loaded.id);
    } on ApiException catch (e) {
      // لا جدول عمل اليوم ليس خطأ تقنيًا بل يوم عطلة — تعرضه الشاشة كحالة
      // فارغة برسالتها الخاصة لا كفشل اتصال.
      session.value = null;
      visits.clear();
      currentPatient.value = null;
      loadError.value = e.message;
    } finally {
      isLoading.value = false;
    }
  }

  Future<void> _refreshQueue(int sessionId) async {
    final queue = await _sessions.visits(sessionId);
    visits.assignAll(queue.items);
    currentPatient.value = queue.currentPatient;
  }

  /// يُعيد تحميل الجلسة والطابور بعد أي إجراء: كل عملية قد تغيّر أكثر من
  /// حقل دفعةً واحدة (إنهاء معاينة يُدخل التالي، البدء يُجمّد التأخير،
  /// الإلغاء يُحرّك السعة)، فقراءة الحالة من الخادم أدقّ من تعديل محلي.
  Future<void> _reload() async {
    final current = session.value;
    if (current == null) return;
    final refreshed = await _sessions.forDate(today.value);
    session.value = refreshed;
    await _refreshQueue(refreshed.id);
  }

  // ===========================================================================
  // إجراءات الجلسة
  // ===========================================================================

  Future<bool> startSession() =>
      _runAction(() async => _sessions.start(session.value!.id));

  Future<bool> pauseSession() =>
      _runAction(() async => _sessions.pause(session.value!.id));

  Future<bool> resumeSession() =>
      _runAction(() async => _sessions.resume(session.value!.id));

  // ===========================================================================
  // إجراءات المواعيد
  // ===========================================================================

  /// "انتهت المعاينة" — يُنهيها ويُدخل التالي تلقائيًا في عملية واحدة (§8.1).
  Future<bool> completeCurrent() {
    final visit = currentPatient.value;
    if (visit == null) return Future.value(false);
    return _runAction(
      () async => _sessions.updateVisitStatus(visit.id, 'completed'),
    );
  }

  /// "لم يحضر" — يُفرغ الغرفة فقط، بلا إدخال تلقائي لأحد (§8.1).
  Future<bool> markCurrentAsNoShow() {
    final visit = currentPatient.value;
    if (visit == null) return Future.value(false);
    return _runAction(
      () async => _sessions.updateVisitStatus(visit.id, 'no_show'),
    );
  }

  /// "معاينة الآن" (§8.1a). يُعيد [CurrentPatientConflict] — لا خطأ — حين
  /// يكون هناك مريض قيد المعاينة، ليعرض الاستدعاء حوار تأكيد باسمي
  /// المريضين ثم يُعيد النداء بـ`confirmEndCurrent: true`.
  Future<CurrentPatientConflict?> examineNow(
    QueueVisit visit, {
    bool confirmEndCurrent = false,
  }) async {
    isBusy.value = true;
    actionError.value = null;

    try {
      await _sessions.examineNow(visit.id, confirmEndCurrent: confirmEndCurrent);
      await _reload();
      return null;
    } on ApiException catch (e) {
      if (e.code == 'CURRENT_PATIENT_EXISTS') {
        return CurrentPatientConflict(
          currentPatientName:
              _nameFrom(e.details?['current_patient']) ?? 'المريض الحالي',
          targetPatientName:
              _nameFrom(e.details?['target_patient']) ?? visit.patientName,
        );
      }
      actionError.value = e.message;
      return null;
    } finally {
      isBusy.value = false;
    }
  }

  static String? _nameFrom(dynamic patient) =>
      patient is Map<String, dynamic> ? patient['name'] as String? : null;

  /// الإلغاء يتطلب سببًا نصيًا من الطاقم (§8.2).
  Future<bool> cancelVisit(QueueVisit visit, String reason) =>
      _runAction(() async => _sessions.cancelVisit(visit.id, reason));

  /// يوحّد دورة أي إجراء: قفل الأزرار، مسح الخطأ السابق، تنفيذ النداء، ثم
  /// إعادة قراءة الحالة من الخادم عند النجاح.
  Future<bool> _runAction(Future<void> Function() action) async {
    isBusy.value = true;
    actionError.value = null;

    try {
      await action();
      await _reload();
      return true;
    } on ApiException catch (e) {
      actionError.value = e.message;
      return false;
    } finally {
      isBusy.value = false;
    }
  }
}
