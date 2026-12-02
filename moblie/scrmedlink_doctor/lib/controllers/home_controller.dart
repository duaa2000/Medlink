import 'dart:async';

import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import 'notifications_controller.dart';
import '../core/utils/arabic_date.dart';
import '../core/utils/wall_clock.dart';
import '../models/clinic_session.dart';
import '../models/queue_visit.dart';
import '../services/auth_service.dart';
import '../services/session_service.dart';
import '../services/staff_events_service.dart';

/// تأكيد يطلبه الخادم قبل "معاينة الآن" (§8.1a)، مبني كله من
/// `errors.details` لا من حالة محلية — نسخة الجلسة على الجهاز قد تكون قديمة.
///
/// [confirmSessionActivation] و[confirmEndCurrent] هما الأعلام التي تُرسَل
/// كاملةً عند الموافقة: ما سبق تأكيده في هذا التبادل يبقى مرفوعًا.
class ExamineNowPrompt {
  const ExamineNowPrompt({
    required this.targetName,
    required this.confirmSessionActivation,
    required this.confirmEndCurrent,
    this.requiredAction,
    this.currentName,
  });

  final String targetName;

  /// `start` أو `resume` حين تحتاج الجلسة تفعيلًا، وإلا `null`.
  final String? requiredAction;

  /// المريض الذي ستنتهي معاينته، إن كان في الغرفة أحد.
  final String? currentName;

  final bool confirmSessionActivation;
  final bool confirmEndCurrent;

  bool get _isResume => requiredAction == 'resume';

  // نصوص الحوار مطابقة للوحة الويب (MOBILE_STAFF_API_SSE_CHANGES §3a).
  String get title {
    if (requiredAction == null) return 'إنهاء المعاينة الحالية؟';
    return _isResume
        ? 'استئناف الجلسة ومعاينة المريض؟'
        : 'بدء الجلسة ومعاينة المريض؟';
  }

  String get body {
    if (requiredAction == null) {
      return 'سينهي هذا استشارة $currentName ويبدأ استشارة $targetName.';
    }
    if (!_isResume) return 'ستبدأ الجلسة الآن، ثم تبدأ معاينة $targetName.';
    if (currentName == null) {
      return 'ستُستأنف الجلسة، ثم تبدأ معاينة $targetName.';
    }
    return 'ستُستأنف الجلسة، وتنتهي معاينة $currentName، ثم تبدأ معاينة $targetName.';
  }

  String get confirmLabel {
    if (requiredAction == null) return 'تأكيد';
    return _isResume ? 'استئناف ومعاينة' : 'بدء ومعاينة';
  }
}

/// نتيجة نداء واحد لـ"معاينة الآن".
sealed class ExamineNowOutcome {
  const ExamineNowOutcome();
}

final class ExamineNowDone extends ExamineNowOutcome {
  const ExamineNowDone();
}

/// فشل نهائي لهذا التبادل — رسالته في [HomeController.actionError] والحالة
/// أُعيد جلبها؛ لا يُعاد الإرسال.
final class ExamineNowFailed extends ExamineNowOutcome {
  const ExamineNowFailed();
}

final class ExamineNowNeedsConfirmation extends ExamineNowOutcome {
  const ExamineNowNeedsConfirmation(this.prompt);

  final ExamineNowPrompt prompt;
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
  HomeController({
    SessionService? sessionService,
    StaffEventsService? eventsService,
  }) : _sessions = sessionService ?? SessionService(),
       _events = eventsService ?? StaffEventsService();

  final SessionService _sessions;
  final StaffEventsService _events;

  final Rx<DateTime> today = DateTime.now().obs;
  final Rxn<ClinicSession> session = Rxn<ClinicSession>();
  final RxList<QueueVisit> visits = <QueueVisit>[].obs;
  final Rxn<QueueVisit> currentPatient = Rxn<QueueVisit>();

  /// بحث باسم المريض داخل طابور اليوم (مطابقة للوحة الويب).
  final RxString searchQuery = ''.obs;

  final RxBool isLoading = false.obs;
  final RxBool isBusy = false.obs;
  final RxnString loadError = RxnString();
  final RxnString actionError = RxnString();

  Timer? _clockTimer;
  Timer? _reconcileTimer;

  /// يمنع تدافع إعادة القراءة حين تصل عدة أحداث متتابعة (تغيير حالة يولّد
  /// `visit.changed` و`session.queue_recalculated` معًا مثلًا).
  Timer? _refreshDebounce;
  bool _liveUpdatesStarted = false;

  String get dateLabel => ArabicDate.fullDate(today.value);

  /// إجمالي المحجوز كما يحسبه الخادم — لا يُشتق من طول القائمة، فالقائمة
  /// تستثني الملغاة افتراضيًا بينما العدّاد يعبّر عن الحجوزات النشطة (§7.2).
  int get totalBooked => session.value?.capacity.bookedCount ?? visits.length;

  /// المنتظرون: النشطون عدا من هو قيد المعاينة الآن.
  List<QueueVisit> get waitingQueue => visits
      .where((v) => v.status.isActive && v.status != VisitStatus.inProgress)
      .toList();

  /// المنتظرون بعد تطبيق البحث — العرض فقط؛ الترتيب يبقى ترتيب الخادم.
  List<QueueVisit> get filteredQueue {
    final query = searchQuery.value.trim();
    if (query.isEmpty) return waitingQueue;
    return waitingQueue.where((v) => v.matchesSearch(query)).toList();
  }

  /// "تمت معاينتهم" — يُحتسب من حالات المواعيد كما وصلت من الخادم.
  int get completedCount =>
      visits.where((v) => v.status == VisitStatus.completed).length;

  void setSearchQuery(String value) => searchQuery.value = value;

  bool get hasSession => session.value != null;

  bool get isSessionStarted => session.value?.isStarted ?? false;

  /// تفعيل زر "ابدأ استقبال المواعيد" يأتي من الخادم وحده (§7.8): الجلسة
  /// مفتوحة، لم تبدأ بعد، وبلغنا وقتها المخطط. لا حساب زمني محلي.
  bool get canStartSession => session.value?.canStart ?? false;

  /// الغرفة شاغرة رغم وجود منتظرين — تحدث بعد "لم يحضر" تحديدًا، لأن
  /// الإدخال التلقائي لا يعمل بعدها عمدًا.
  bool get isRoomFree =>
      isSessionStarted &&
      currentPatient.value == null &&
      waitingQueue.isNotEmpty;

  @override
  void onInit() {
    super.onInit();
    // يبقي التاريخ المعروض صحيحًا لو تُرك التطبيق مفتوحًا عبر منتصف الليل.
    _clockTimer = Timer.periodic(const Duration(minutes: 1), (_) {
      today.value = DateTime.now();
    });
  }

  /// يُشغَّل **بعد أول تحميل ناجح** لا عند الإقلاع: هذا المتحكم دائم ويُنشأ
  /// في main.dart قبل تسجيل الدخول، وفتح القناة حينها يعني محاولة سحب
  /// تذكرة بلا توكن ثم دورة إعادة اتصال بلا طائل.
  void _ensureLiveUpdates() {
    if (_liveUpdatesStarted) return;
    _liveUpdatesStarted = true;

    _connectLiveUpdates();

    // شبكة أمان: البثّ بلا ضمان تسليم وقد يضيع حدث (STAFF_SSE_DOCS §8, §13)،
    // فتُصالَح الحالة دوريًا من REST بغضّ النظر عن القناة. ويُحدَّث معها سجل
    // الإشعارات ليضيء مؤشر التنبيه لِما يولّده الخادم نفسه.
    _reconcileTimer = Timer.periodic(const Duration(minutes: 2), (_) {
      if (isBusy.value || isLoading.value) return;
      load();
      Get.find<NotificationsController>().load();
    });
  }

  /// أحداث القناة تلميح لإعادة القراءة لا مصدر حقيقة: لا يُحسب منها ترتيب
  /// ولا سعة ولا وقت متوقَّع، وتُستخدم فقط لتقرير متى نُحدّث (§8).
  void _connectLiveUpdates() {
    _events.connect(
      onEvent: (event) {
        switch (event.type) {
          case 'visit.changed':
          case 'session.lifecycle_changed':
          case 'session.queue_recalculated':
          case 'session.delay_ticked':
            _scheduleRefresh();
            break;
        }
      },
      // انقطاع القناة روتيني (إغلاق بعد ~120 ثانية) ولا يُعرَض للمستخدمة؛
      // الخدمة تُعيد الاتصال بتذكرة جديدة وحدها (§9، §12).
      onError: (_) {},
    );
  }

  void _scheduleRefresh() {
    _refreshDebounce?.cancel();
    _refreshDebounce = Timer(const Duration(milliseconds: 400), () {
      if (!isBusy.value) load();
    });
  }

  @override
  void onClose() {
    _clockTimer?.cancel();
    _reconcileTimer?.cancel();
    _refreshDebounce?.cancel();
    _events.disconnect();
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
      _ensureLiveUpdates();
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

  /// إعادة قراءة بعد فشل إجراء: فشلها لا يُخفي رسالة الإجراء الأصلية.
  Future<void> _quietReload() async {
    try {
      await _reload();
    } catch (_) {}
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

  /// "معاينة الآن" (§8.1a). المحاولة الأولى بلا أعلام؛ حين يطلب الخادم
  /// تأكيدًا يُعاد [ExamineNowNeedsConfirmation] ليعرض الاستدعاء الحوار ثم
  /// يُعيد النداء بأعلام [ExamineNowPrompt] نفسها.
  ///
  /// **لا حلقات:** إن عاد الخادم يسأل عن شيء أُرسل تأكيده في هذا التبادل
  /// يُعامَل كفشل — تُعرض الرسالة وتُعاد قراءة الحالة ولا يُفتح الحوار ثانية.
  Future<ExamineNowOutcome> examineNow(
    QueueVisit visit, {
    bool confirmSessionActivation = false,
    bool confirmEndCurrent = false,
  }) async {
    isBusy.value = true;
    actionError.value = null;

    try {
      await _sessions.examineNow(
        visit.id,
        confirmSessionActivation: confirmSessionActivation,
        confirmEndCurrent: confirmEndCurrent,
      );
      await _reload();
      return const ExamineNowDone();
    } on ApiException catch (e) {
      final prompt = _examinePromptFrom(
        e,
        visit,
        activationSent: confirmSessionActivation,
        endCurrentSent: confirmEndCurrent,
      );
      if (prompt != null) return ExamineNowNeedsConfirmation(prompt);

      actionError.value = _examineErrorMessage(e);
      // الجلسة أُغلقت أو الموعد لم يعد منتظرًا أو تغيّر شيء بين القراءة
      // والطلب — نسختنا قديمة في كل الحالات.
      await _quietReload();
      return const ExamineNowFailed();
    } catch (_) {
      actionError.value = 'حدث خطأ غير متوقَّع، حاول مرة أخرى.';
      return const ExamineNowFailed();
    } finally {
      isBusy.value = false;
    }
  }

  static ExamineNowPrompt? _examinePromptFrom(
    ApiException e,
    QueueVisit visit, {
    required bool activationSent,
    required bool endCurrentSent,
  }) {
    final details = e.details;
    final target = _nameFrom(details?['target_patient']) ?? visit.displayName;
    final current = _nameFrom(details?['current_patient']);

    if (e.code == 'SESSION_ACTIVATION_REQUIRED' && !activationSent) {
      // جلسة متوقفة ومريض في الغرفة: حوار واحد وإعادة واحدة بالعلمين معًا —
      // علم التفعيل وحده يُرجعه الخادم ويردّ بـCURRENT_PATIENT_EXISTS.
      return ExamineNowPrompt(
        targetName: target,
        requiredAction: details?['required_action'] as String? ?? 'start',
        currentName: current,
        confirmSessionActivation: true,
        confirmEndCurrent: endCurrentSent || current != null,
      );
    }
    if (e.code == 'CURRENT_PATIENT_EXISTS' && !endCurrentSent) {
      return ExamineNowPrompt(
        targetName: target,
        currentName: current ?? 'المريض الحالي',
        confirmSessionActivation: activationSent,
        confirmEndCurrent: true,
      );
    }
    return null;
  }

  /// `422` قبل البدء المخطط ليس تأكيدًا: رسالة تسمّي وقت البدء (§8.1a).
  static String _examineErrorMessage(ApiException e) {
    final plannedStart = WallClock.parse(
      e.details?['planned_start_at'] as String?,
    );
    if (e.code == 'VALIDATION_FAILED' && plannedStart != null) {
      return 'لا يمكن المعاينة قبل بدء الدوام المخطط الساعة '
          '${WallClock.format(plannedStart)}.';
    }
    return e.message;
  }

  static String? _nameFrom(dynamic patient) =>
      patient is Map<String, dynamic> ? patient['name'] as String? : null;

  /// السبب اختياري (§8.2): نص فارغ يعني إلغاءً بلا سبب.
  Future<bool> cancelVisit(QueueVisit visit, {String? reason}) async {
    final cancelled = await _runAction(
      () async => _sessions.cancelVisit(visit.id, reason: reason),
    );
    if (cancelled) {
      Get.find<NotificationsController>().addAppointmentCancelledNotification(
        patientName: visit.displayName,
        reason: reason,
      );
    }
    return cancelled;
  }

  /// يُبدّل صفًّا واحدًا بعد تصحيح بيانات المريض (§8.3): الخادم لا يغيّر
  /// شيئًا آخر في الطابور، فلا حاجة لإعادة جلبه كله.
  void replaceVisit(QueueVisit updated) {
    final index = visits.indexWhere((v) => v.id == updated.id);
    if (index != -1) visits[index] = updated;
  }

  /// تسجيل الخروج: يُنهي البثّ الحيّ والمؤقتات ويمسح حالة الجلسة، ثم
  /// يُبطل التوكنين على الخادم ويمسحهما محليًا.
  ///
  /// التنظيف ضروري لأن هذا المتحكم **دائم** (permanent) ولا يُعاد إنشاؤه
  /// عند تسجيل دخول موظفة أخرى — فبدونه تبقى قناة الأحداث مفتوحة على
  /// عيادة الجلسة السابقة ويظهر طابورها للموظفة الجديدة.
  Future<void> logout() async {
    _events.disconnect();
    _reconcileTimer?.cancel();
    _refreshDebounce?.cancel();
    _liveUpdatesStarted = false;

    session.value = null;
    visits.clear();
    currentPatient.value = null;
    loadError.value = null;
    actionError.value = null;

    await AuthService().logout();
  }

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
      // رفض الخادم يعني غالبًا أن نسختنا قديمة (إيقاف مكرّر يُردّ بـ
      // SESSION_NOT_ACTIVE مثلًا، §7.4) — تُحدَّث بلا إعادة محاولة.
      await _quietReload();
      return false;
    } catch (e) {
      // أي خطأ غير متوقَّع (شبكة منقطعة، استجابة مشوَّهة، إلخ) يجب ألا
      // يُسقط الشاشة الحمراء — يُعرض كخطأ عادي بدل ذلك.
      actionError.value = 'حدث خطأ غير متوقَّع، حاول مرة أخرى.';
      return false;
    } finally {
      isBusy.value = false;
    }
  }
}
