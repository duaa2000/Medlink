import 'dart:math';

import 'package:flutter/material.dart' show TimeOfDay;
import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../core/utils/wall_clock.dart';
import '../models/booking_confirmations.dart';
import '../models/booking_prompt.dart';
import '../models/clinic_session.dart';
import '../models/queue_visit.dart';
import '../services/session_service.dart';
import 'notifications_controller.dart';
import 'weekly_schedule_controller.dart';

/// معاينة موعد واحد كما يصفها الخادم قبل التنفيذ: وقته المنشور الآن وما
/// سيصير إليه (STAFF_API_DOCS §7.7).
class PostponePreviewItem {
  const PostponePreviewItem({
    required this.queueNumber,
    required this.from,
    required this.to,
  });

  factory PostponePreviewItem.fromJson(Map<String, dynamic> json) {
    final expected = json['expected_time'] as Map<String, dynamic>?;
    // ساعة العيادة حرفيًا لا تحويل UTC — وإلا ظهرت المعاينة بفارق 3 ساعات.
    return PostponePreviewItem(
      queueNumber: json['queue_number'] as int?,
      from: WallClock.parse(expected?['from'] as String?),
      to: WallClock.parse(expected?['to'] as String?),
    );
  }

  final int? queueNumber;
  final DateTime? from;
  final DateTime? to;
}

/// ما يحتاجه حوار التأكيد الإلزامي قبل تنفيذ التأجيل.
class PostponePreview {
  const PostponePreview({required this.affectedCount, required this.items});

  factory PostponePreview.fromJson(Map<String, dynamic> json) {
    final visits = json['visits'] as List<dynamic>? ?? const [];
    return PostponePreview(
      affectedCount: json['affected_count'] as int? ?? visits.length,
      items: visits
          .map(
            (item) =>
                PostponePreviewItem.fromJson(item as Map<String, dynamic>),
          )
          .toList(),
    );
  }

  final int affectedCount;
  final List<PostponePreviewItem> items;
}

/// `needsConfirm`: معاينة التأجيل الإلزامية (§7.7). `needsBookingConfirm`:
/// تأكيد سعة أو وقت مختلف عن المطلوب أو حصة المسبق ([PostponeResult.prompt]).
enum PostponeOutcome { done, needsConfirm, needsBookingConfirm, failed }

class PostponeResult {
  const PostponeResult(this.outcome, {this.preview, this.prompt, this.message});

  final PostponeOutcome outcome;
  final PostponePreview? preview;
  final BookingPrompt? prompt;
  final String? message;
}

/// يدير شاشة "تأجيل المواعيد"، مربوطة بـ
/// POST /api/v1/staff/sessions/{session}/postpone (STAFF_API_DOCS §7.7).
///
/// مطابقة لآلية لوحة الويب حرفيا (postpone.js): لا تبويب فردي/جماعي ولا
/// تبويب نفس-اليوم/يوم-آخر. الموظفة تفتح يوم المصدر، وتحدد بمربعات اختيار
/// أي المواعيد تؤجل من قائمة كاملة، و mode يشتق من عدد المحدد (واحد = فردي،
/// أكثر = جماعي)، ثم تختار الوجهة من شبكة أيام أولها يوم المصدر نفسه، و
/// sameDay/differentDay يشتقان من كون الوجهة تساوي المصدر أم لا.
///
/// قيد جوهري من العقد: المحدد يجب أن يكون متتاليا في قائمة المواعيد
/// القابلة للتأجيل (بلا موعد غير محدد بينها) — فجوة في التحديد لا مقابل
/// لها في from_time/to_time (نطاق واحد لا يعبر عن فجوة).
///
/// قيد آخر من العقد: التأجيل لا يحرك موضع الموعد؛ يلغى في مكانه محتفظا
/// بمفتاحه (ويفقد رقمه، Spec v8) فيبقى مكانه محجوزًا، ويُنشأ موعد جديد
/// بالوقت الجديد برقم دور جديد دائما.
class PostponingAppointmentController extends GetxController {
  PostponingAppointmentController({
    required this.initialSourceDate,
    this.preselectedVisitId,
    SessionService? sessionService,
  }) : _sessions = sessionService ?? SessionService();

  final DateTime initialSourceDate;

  /// موعد فُتحت الشاشة من أجله تحديدا (من قائمة خيارات مريض) — يُحدَّد
  /// تلقائيا مرة واحدة فقط عند أول تحميل، تماما كمعامل ?visit= في الويب.
  final int? preselectedVisitId;

  final SessionService _sessions;

  WeeklyScheduleController get _weeklySchedule =>
      Get.find<WeeklyScheduleController>();

  static DateTime _dateOnly(DateTime date) =>
      DateTime(date.year, date.month, date.day);

  // ===========================================================================
  // يوم المصدر: التاريخ، جلسته، ومواعيده
  // ===========================================================================

  late final Rx<DateTime> sourceDate = _dateOnly(initialSourceDate).obs;

  final Rxn<ClinicSession> sourceSession = Rxn<ClinicSession>();
  final RxList<QueueVisit> sourceVisits = <QueueVisit>[].obs;
  final RxBool isSourceLoading = false.obs;
  final RxnString sourceLoadError = RxnString();

  bool _preselectionApplied = false;

  /// المواعيد القابلة للتأجيل: غير منتهية، ولها وقت متوقع منشور — نفس شرط
  /// الويب (eligibleVisits: !Ui.isTerminal(status) && expected_time).
  List<QueueVisit> get eligibleVisits => sourceVisits
      .where((v) => !v.status.isTerminal && v.expectedTime != null)
      .toList();

  final RxSet<int> selectedIds = <int>{}.obs;

  void toggleSelected(int visitId) {
    if (selectedIds.contains(visitId)) {
      selectedIds.remove(visitId);
    } else {
      selectedIds.add(visitId);
    }
  }

  /// المحدد، فقط إن شكّل تتاليا واحدا بلا فجوة ضمن eligibleVisits — أي لا
  /// موعد قابل للتأجيل غير محدد يقع بين موعدين محددين. null حين لا شيء
  /// محدد أو حين يوجد فجوة: لا نطاق زمني واحد يعبر عن فجوة (§7.7).
  List<QueueVisit>? get contiguousGroupRun {
    final eligible = eligibleVisits;
    final indices = <int>[
      for (var i = 0; i < eligible.length; i++)
        if (selectedIds.contains(eligible[i].id)) i,
    ];
    if (indices.isEmpty) return null;

    final min = indices.reduce((a, b) => a < b ? a : b);
    final max = indices.reduce((a, b) => a > b ? a : b);
    if (max - min + 1 != indices.length) return null;

    return eligible.sublist(min, max + 1);
  }

  bool get isGroup => (contiguousGroupRun?.length ?? 0) > 1;

  String get submitLabel => selectedIds.length > 1
      ? 'تأجيل الـ${selectedIds.length} مواعيد'
      : 'تأجيل الموعد';

  Future<void> changeSourceDate(DateTime date) async {
    sourceDate.value = _dateOnly(date);
    selectedIds.clear();
    targetDate.value = null;
    targetSession.value = null;
    await _loadSource();
  }

  Future<void> _loadSource() async {
    isSourceLoading.value = true;
    sourceLoadError.value = null;
    sourceSession.value = null;
    sourceVisits.clear();

    try {
      final session = await _sessions.forDate(sourceDate.value);
      sourceSession.value = session;
      final queue = await _sessions.visits(session.id);
      sourceVisits.assignAll(queue.items);

      if (!_preselectionApplied && preselectedVisitId != null) {
        if (queue.items.any((v) => v.id == preselectedVisitId)) {
          selectedIds.add(preselectedVisitId!);
        }
        _preselectionApplied = true;
      }
    } on ApiException catch (e) {
      sourceLoadError.value = e.message;
    } finally {
      isSourceLoading.value = false;
    }
  }

  // ===========================================================================
  // يوم الوجهة: شبكة أيام أولها يوم المصدر نفسه ("نفس اليوم")
  // ===========================================================================

  final RxList<DateTime> targetDateOptions = <DateTime>[].obs;
  final Rxn<DateTime> targetDate = Rxn<DateTime>();
  final Rxn<ClinicSession> targetSession = Rxn<ClinicSession>();
  final RxBool isTargetLoading = false.obs;
  final RxnString targetLoadError = RxnString();

  bool get isSameDay =>
      targetDate.value != null && targetDate.value == sourceDate.value;

  bool get isDifferentDay =>
      targetDate.value != null && targetDate.value != sourceDate.value;

  void _buildTargetDateOptions() {
    const scanWindowDays = 30;
    const maxOptions = 12;

    final result = <DateTime>[sourceDate.value];
    var cursor = sourceDate.value.add(const Duration(days: 1));
    var scanned = 0;

    while (scanned < scanWindowDays && result.length < maxOptions) {
      if (_weeklySchedule.isDayEnabled(cursor)) result.add(cursor);
      cursor = cursor.add(const Duration(days: 1));
      scanned++;
    }
    targetDateOptions.assignAll(result);
  }

  Future<void> selectTargetDate(DateTime date) async {
    targetDate.value = _dateOnly(date);
    sameDaySingleTime.value = null;
    groupFirstTime.value = null;
    differentDayTimeEnabled.value = false;
    differentDayTime.value = null;

    if (isSameDay) {
      targetSession.value = sourceSession.value;
      return;
    }

    // جلسة الوجهة هنا لعرض ساعات عملها فقط (ملخص)؛ طلب التأجيل نفسه يعيد
    // تحليل الجلسة وقت الإرسال بصرف النظر (مطابقة postpone.js).
    isTargetLoading.value = true;
    targetLoadError.value = null;
    targetSession.value = null;
    try {
      targetSession.value = await _sessions.forDate(targetDate.value!);
    } on ApiException catch (e) {
      targetLoadError.value = e.message;
    } finally {
      isTargetLoading.value = false;
    }
  }

  // ===========================================================================
  // إدخال الوقت — واحد من ثلاثة بحسب الحالة المشتقة (مطابقة renderTimeSection)
  // ===========================================================================

  /// نفس اليوم + فردي: وقت مطلوب دائما.
  final Rxn<TimeOfDay> sameDaySingleTime = Rxn<TimeOfDay>();

  /// نفس اليوم + جماعي: وقت أول موعد محدد فقط؛ البقية تُزاح بنفس الإزاحة.
  final Rxn<TimeOfDay> groupFirstTime = Rxn<TimeOfDay>();

  /// يوم آخر (فردي أو جماعي): تبديل اختياري — بلا تفعيل يقرر الخادم الموضع.
  final RxBool differentDayTimeEnabled = false.obs;
  final Rxn<TimeOfDay> differentDayTime = Rxn<TimeOfDay>();

  void setSameDaySingleTime(TimeOfDay time) => sameDaySingleTime.value = time;

  void setGroupFirstTime(TimeOfDay time) => groupFirstTime.value = time;

  void toggleDifferentDayTime(bool value) {
    differentDayTimeEnabled.value = value;
    if (!value) differentDayTime.value = null;
  }

  void setDifferentDayTime(TimeOfDay time) => differentDayTime.value = time;

  /// الإزاحة بالدقائق بين الوقت المنشور حاليا لأول موعد محدد والوقت
  /// المُدخَل — تُحسَب هنا لا تُدخَل مباشرة (مطابقة computeShiftMinutes).
  int? get groupShiftMinutes {
    final run = contiguousGroupRun;
    final picked = groupFirstTime.value;
    if (run == null || run.isEmpty || picked == null) return null;

    final published = run.first.expectedTime;
    if (published == null) return null;

    final publishedMinutes = published.hour * 60 + published.minute;
    final pickedMinutes = picked.hour * 60 + picked.minute;
    return pickedMinutes - publishedMinutes;
  }

  /// رسالة توضح لماذا الزر معطل الآن — نفس نصوص الويب حرفيا (blocker).
  String? get blockerMessage {
    if (sourceSession.value == null) return 'لا دوام في هذا اليوم.';
    if (selectedIds.isEmpty) return 'اختر المواعيد المراد تأجيلها.';
    if (contiguousGroupRun == null) {
      return 'يجب أن تكون المواعيد المحددة متتالية في القائمة دون ترك موعد بينها غير محدد.';
    }
    if (targetDate.value == null) return 'اختر اليوم الجديد.';

    if (isSameDay && !isGroup && sameDaySingleTime.value == null) {
      return 'اختر الوقت الجديد.';
    }
    if (isSameDay && isGroup) {
      if (groupFirstTime.value == null) {
        return 'اختر الوقت الجديد لأول موعد محدَّد.';
      }
      final shift = groupShiftMinutes;
      if (shift == null || shift < 1) {
        return 'الوقت الجديد يجب أن يكون بعد الوقت المتوقع الحالي لأول موعد محدَّد.';
      }
    }
    return null;
  }

  // ===========================================================================
  // الإرسال
  // ===========================================================================

  final RxBool isSaving = false.obs;
  final RxnString saveError = RxnString();

  late final String _idempotencyKey = _generateIdempotencyKey();

  static String _generateIdempotencyKey() {
    final timestamp = DateTime.now().microsecondsSinceEpoch;
    final suffix = Random().nextInt(1 << 32);
    return 'postpone-$timestamp-$suffix';
  }

  static String _formatClock(TimeOfDay time) =>
      '${time.hour.toString().padLeft(2, '0')}:'
      '${time.minute.toString().padLeft(2, '0')}';

  static String _clockOf(DateTime time) =>
      '${time.hour.toString().padLeft(2, '0')}:'
      '${time.minute.toString().padLeft(2, '0')}';

  /// [confirm] و[confirmations] تتراكم عبر حوارات التبادل الواحد: كل
  /// موافقة تُضاف لما سبقها في المحاولة التالية (§7.7).
  Future<PostponeResult> save({
    bool confirm = false,
    BookingConfirmations confirmations = const BookingConfirmations(),
  }) async {
    final blocker = blockerMessage;
    if (!confirm && blocker != null) {
      return PostponeResult(PostponeOutcome.failed, message: blocker);
    }

    final run = contiguousGroupRun;
    final session = sourceSession.value;
    if (run == null || session == null) {
      return const PostponeResult(PostponeOutcome.failed);
    }

    isSaving.value = true;
    saveError.value = null;

    try {
      int? targetSessionId;
      if (isDifferentDay) {
        // إعادة تحليل جلسة الوجهة لحظة الإرسال — لا نثق بالنسخة المعروضة
        // (قد تغيّرت)، مطابقة resolveTargetSession في الويب.
        final resolved = await _sessions.forDate(targetDate.value!);
        targetSessionId = resolved.id;
      }

      final grouped = run.length > 1;

      await _sessions.postpone(
        session.id,
        mode: grouped ? 'group' : 'single',
        idempotencyKey: _idempotencyKey,
        visitId: grouped ? null : run.first.id,
        fromTime: grouped ? _clockOf(run.first.expectedTime!) : null,
        toTime: grouped ? _clockOf(run.last.expectedTime!) : null,
        targetSessionId: targetSessionId,
        targetTime: _resolvedTargetTime(grouped),
        shiftMinutes: (isSameDay && grouped) ? groupShiftMinutes : null,
        confirm: confirm,
        confirmations: confirmations,
      );

      _recordNotification(run);
      return const PostponeResult(PostponeOutcome.done);
    } on ApiException catch (e) {
      final prompt = BookingPrompt.fromException(e, confirmations);
      if (prompt != null) {
        return PostponeResult(
          PostponeOutcome.needsBookingConfirm,
          prompt: prompt,
        );
      }

      switch (e.code) {
        // بعد إرسال `confirm` لا يُعاد عرض المعاينة — حلقة لا تنتهي.
        case 'POSTPONE_CONFIRMATION_REQUIRED' when !confirm:
          final raw = e.postponement;
          return PostponeResult(
            PostponeOutcome.needsConfirm,
            preview: raw == null ? null : PostponePreview.fromJson(raw),
          );
        case 'POSTPONE_WOULD_MOVE_EARLIER':
          final parsed = WallClock.parse(
            e.details?['published_expected_time'] as String?,
          );
          final label = parsed == null
              ? ''
              : ' الساعة ${WallClock.format(parsed)}';
          saveError.value =
              'هذا المريض موعود له بالفعل$label. اختر وقتًا لاحقًا لهذا الموعد.';
          return PostponeResult(
            PostponeOutcome.failed,
            message: saveError.value,
          );
        default:
          saveError.value = e.message;
          return PostponeResult(PostponeOutcome.failed, message: e.message);
      }
    } finally {
      isSaving.value = false;
    }
  }

  String? _resolvedTargetTime(bool grouped) {
    if (isSameDay) {
      if (grouped) {
        return null; // نفس اليوم/جماعي يُرسَل shift_minutes لا target_time.
      }
      final time = sameDaySingleTime.value;
      return time == null ? null : _formatClock(time);
    }
    // يوم آخر: التبديل مُطفأ يعني "دع الخادم يقرر" — لا يُرسَل الحقل إطلاقًا.
    if (!differentDayTimeEnabled.value) return null;
    final time = differentDayTime.value;
    return time == null ? null : _formatClock(time);
  }

  void _recordNotification(List<QueueVisit> run) {
    final notifications = Get.find<NotificationsController>();
    final count = run.length;
    final target = targetDate.value!;
    final dayLabel = isSameDay
        ? 'نفس اليوم'
        : 'يوم ${target.day}/${target.month}';

    notifications.addCustom(
      count > 1
          ? 'تم تأجيل $count مواعيد إلى $dayLabel.'
          : 'تم تأجيل موعد ${run.first.displayName} إلى $dayLabel.',
    );
  }

  // ===========================================================================
  // دورة الحياة
  // ===========================================================================

  @override
  void onInit() {
    super.onInit();
    _initialize();
  }

  Future<void> _initialize() async {
    await _weeklySchedule.load();
    _buildTargetDateOptions();
    await _loadSource();
  }

  /// إعادة تحميل يدوية (زر التحديث في الترويسة) — نفس تسلسل الإقلاع تمامًا.
  /// اسمها `reload` لا `refresh`: الأخيرة عضو موروث من GetxController بدلالة
  /// مختلفة تمامًا (إعادة رسم GetBuilder)، فتسميتها بنفس الاسم تُضلِّل.
  Future<void> reload() => _initialize();
}
