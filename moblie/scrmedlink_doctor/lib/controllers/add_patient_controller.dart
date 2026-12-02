import 'dart:math';

import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../core/utils/arabic_date.dart';
import '../core/utils/validators.dart';
import '../core/utils/wall_clock.dart';
import '../models/available_slots.dart';
import '../models/booking_confirmations.dart';
import '../models/booking_prompt.dart';
import '../models/clinic_session.dart';
import '../models/queue_visit.dart';
import '../services/session_service.dart';
import 'notifications_controller.dart';
import 'weekly_schedule_controller.dart';

/// نتيجة [AddPatientController.submit]/[AddPatientController.confirmAndSubmit].
/// `sealed` حتى تفرض شاشة العرض معالجة كل الحالات (لا حالة منسيّة).
sealed class AddPatientSubmitResult {
  const AddPatientSubmitResult();
}

/// [message] يذكر الرقم الحقيقي من ردّ الخادم، أو أنه سيُعطى عند المناداة.
class AddPatientSubmitSuccess extends AddPatientSubmitResult {
  const AddPatientSubmitSuccess(this.message);
  final String message;
}

/// فشل تحقق محلي — رسائل الحقول (nameError/phoneError/…) مملوءة أصلاً،
/// لا حاجة لرسالة عامة إضافية.
class AddPatientSubmitValidationFailed extends AddPatientSubmitResult {
  const AddPatientSubmitValidationFailed();
}

/// الخادم يطلب تأكيدًا صريحًا (سعة، وقت مختلف عن المطلوب، حصة المسبق).
/// لا إعادة إرسال تلقائيًا مطلقًا (§7.9).
class AddPatientSubmitNeedsConfirmation extends AddPatientSubmitResult {
  const AddPatientSubmitNeedsConfirmation(this.prompt);
  final BookingPrompt prompt;
}

class AddPatientSubmitFailure extends AddPatientSubmitResult {
  const AddPatientSubmitFailure(this.message);
  final String message;
}

/// يدير حالة شاشة "إضافة مريض": اسم/رقم هاتف المريض، وتاريخ/وقت الموعد.
///
/// [dateOptions] تُبنى من الجدول الأسبوعي الحقيقي، والأوقات المعروضة هي
/// **قائمة الخادم** (`GET sessions/{id}/available-slots`، §7.9a) لا تقطيعًا
/// محليًا لساعات الدوام: كل وقت فيها يمكن حجزه فعلًا، وهو نفس الوقت الذي
/// سيُنشر به الحجز. "تحديد وقت آخر" يبقى متاحًا لإدخال وقت يدويًا.
class AddPatientController extends GetxController {
  AddPatientController({SessionService? sessionService})
    : _sessions = sessionService ?? SessionService();

  final SessionService _sessions;

  WeeklyScheduleController get _weeklySchedule =>
      Get.find<WeeklyScheduleController>();

  final TextEditingController nameController = TextEditingController();
  final TextEditingController phoneController = TextEditingController();

  final RxnString nameError = RxnString();
  final RxnString phoneError = RxnString();
  final RxnString dateError = RxnString();
  final RxnString timeError = RxnString();

  final RxBool hasSubmittedOnce = false.obs;

  final RxBool isDateSectionEnabled = true.obs;

  /// معطَّل افتراضيًا: الخادم يضع الموعد في أول مكان شاغر حين لا يُطلَب
  /// وقت — وهو نفسه الوقت الافتراضي في قائمة الأوقات المتاحة (§7.9a).
  final RxBool isTimeSectionEnabled = false.obs;

  /// تحميل الجدول الأسبوعي عند فتح الشاشة (راجع [load]).
  final RxBool isLoading = false.obs;
  final RxnString loadError = RxnString();

  /// حفظ الموعد فعليًا على الخادم (راجع [submit]).
  final RxBool isSaving = false.obs;
  final RxnString saveError = RxnString();

  /// أيام قادمة **مفعّلة فعليًا بالجدول الأسبوعي الحقيقي فقط**.
  final RxList<DateTime> dateOptions = <DateTime>[].obs;

  final RxnInt selectedDateIndex = RxnInt();

  /// تاريخ يختاره الطاقم خارج الشبكة المعروضة ("أو تاريخ آخر" في الويب).
  final Rxn<DateTime> customDate = Rxn<DateTime>();

  /// جلسة التاريخ المختار حاليًا (أو جلسة اليوم إن كان قسم التاريخ معطَّلاً).
  final Rxn<ClinicSession> selectedSession = Rxn<ClinicSession>();
  final RxBool isSessionLoading = false.obs;
  final RxnString sessionLoadError = RxnString();

  /// آخر قائمة أوقات من الخادم — لقطة لا احتجاز، في الذاكرة فقط (§7.9a).
  final Rxn<AvailableSlots> availableSlots = Rxn<AvailableSlots>();

  /// `false` حين لا يعرف الخادم الميزة بعد (404/405): تُخفى القائمة ويبقى
  /// الإدخال اليدوي وحده.
  final RxBool slotsSupported = true.obs;

  /// الجلسة لا تقبل حجوزات الآن (متوقفة/منتهية) — تُعرض رسالة لا قائمة فارغة.
  final RxnString bookingClosedMessage = RxnString();

  /// الموضع المختار من القائمة، والوقت المكتوب يدويًا — **متنافيان**:
  /// اختيار أحدهما يمسح الآخر، ولا يُرسَل الاثنان معًا أبدًا (§7.9a).
  final RxnInt selectedSlotKey = RxnInt();
  final Rxn<TimeOfDay> customTime = Rxn<TimeOfDay>();

  /// أعلام التأكيد المتراكمة لمحاولة الحجز الجارية — تُصفَّر مع كل ضغطة
  /// "إضافة" جديدة.
  BookingConfirmations _confirmations = const BookingConfirmations();

  /// مفتاح لكل محاولة منطقية: يُعاد استخدامه لإعادة المحاولة أو التأكيد على
  /// **نفس** البيانات، ويُولَّد جديدًا متى تغيّر المريض أو الاسم أو الموضع
  /// أو الوقت، وبعد كل نجاح — مفتاح قديم مع `slot_key` مختلف يُردّ بـ409.
  String? _idempotencyKey;
  String? _idempotencySignature;

  static String _generateIdempotencyKey() {
    final timestamp = DateTime.now().microsecondsSinceEpoch;
    final suffix = Random().nextInt(1 << 32);
    return 'add-patient-$timestamp-$suffix';
  }

  String _idempotencyKeyFor(String signature) {
    if (_idempotencyKey == null || signature != _idempotencySignature) {
      _idempotencyKey = _generateIdempotencyKey();
      _idempotencySignature = signature;
    }
    return _idempotencyKey!;
  }

  static DateTime _dateOnly(DateTime date) =>
      DateTime(date.year, date.month, date.day);

  // ===========================================================================
  // التحميل
  // ===========================================================================

  Future<void> load() async {
    isLoading.value = true;
    loadError.value = null;

    try {
      await _weeklySchedule.load();
      final weeklyError = _weeklySchedule.loadError.value;
      if (weeklyError != null) {
        loadError.value = weeklyError;
        return;
      }
      _buildDateOptions();
    } on ApiException catch (e) {
      loadError.value = e.message;
    } finally {
      isLoading.value = false;
    }

    // سحب للتحديث يُعيد قراءة جلسة اليوم المختار وأوقاته أيضًا.
    if (selectedSession.value != null) await _loadSessionForSelectedDate();
  }

  /// يفحص الأيام القادمة (نافذة 30 يومًا) ويُبقي فقط ما كان `isDayEnabled`.
  void _buildDateOptions() {
    const scanWindowDays = 30;
    const maxOptions = 12;

    final result = <DateTime>[];
    var cursor = _dateOnly(DateTime.now());
    var scanned = 0;

    while (scanned < scanWindowDays && result.length < maxOptions) {
      if (_weeklySchedule.isDayEnabled(cursor)) result.add(cursor);
      cursor = cursor.add(const Duration(days: 1));
      scanned++;
    }
    dateOptions.assignAll(result);
  }

  DateTime get _targetDate {
    if (!isDateSectionEnabled.value) return _dateOnly(DateTime.now());
    final index = selectedDateIndex.value;
    return customDate.value ??
        (index != null ? dateOptions[index] : _dateOnly(DateTime.now()));
  }

  Future<void> _loadSessionForSelectedDate() async {
    selectedSession.value = null;
    _clearSlots();
    isSessionLoading.value = true;
    sessionLoadError.value = null;

    try {
      final session = await _sessions.forDate(_targetDate);
      selectedSession.value = session;
      await reloadSlots();
    } on ApiException catch (e) {
      sessionLoadError.value = e.message;
    } finally {
      isSessionLoading.value = false;
    }
  }

  void _clearSlots() {
    availableSlots.value = null;
    bookingClosedMessage.value = null;
    selectedSlotKey.value = null;
  }

  /// يجلب قائمة الأوقات من جديد ويحدّد الافتراضي مسبقًا ليبقى الحجز
  /// الاعتيادي ضغطة واحدة — إلا إن كانت الموظفة كتبت وقتًا بنفسها.
  Future<void> reloadSlots() async {
    final session = selectedSession.value;
    if (session == null || !slotsSupported.value) return;

    try {
      final slots = await _sessions.availableSlots(session.id);
      if (slots == null) {
        slotsSupported.value = false;
        _clearSlots();
        return;
      }
      bookingClosedMessage.value = null;
      availableSlots.value = slots;
      final keepSelection = slots.slots.any(
        (s) => s.slotKey == selectedSlotKey.value,
      );
      if (!keepSelection && customTime.value == null) {
        selectedSlotKey.value = slots.defaultSlotKey;
      } else if (!keepSelection) {
        selectedSlotKey.value = null;
      }
    } on ApiException catch (e) {
      availableSlots.value = null;
      selectedSlotKey.value = null;
      if (e.code == 'SESSION_NOT_ACTIVE') {
        bookingClosedMessage.value = e.message;
      } else {
        sessionLoadError.value = e.message;
      }
    }
  }

  // ===========================================================================
  // اختيار تاريخ/وقت
  // ===========================================================================

  void toggleDateSection(bool value) {
    isDateSectionEnabled.value = value;
    if (!value) {
      dateError.value = null;
      selectedDateIndex.value = null;
      // القسم معطَّل يعني "اليوم" ضمنيًا — نحمّل جلسته لعرض أوقاتها وسعتها.
      _loadSessionForSelectedDate();
    }
  }

  void toggleTimeSection(bool value) {
    isTimeSectionEnabled.value = value;
    if (!value) timeError.value = null;
  }

  Future<void> selectDate(int index) async {
    selectedDateIndex.value = index;
    customDate.value = null;
    dateError.value = null;
    customTime.value = null;
    await _loadSessionForSelectedDate();
  }

  /// اختيار تاريخ حرّ: يُلغي اختيار الشبكة ويُحمّل جلسة ذلك اليوم.
  Future<void> selectCustomDate(DateTime date) async {
    customDate.value = _dateOnly(date);
    selectedDateIndex.value = null;
    dateError.value = null;
    customTime.value = null;
    await _loadSessionForSelectedDate();
  }

  /// نصوص الأوقات بترتيب الخادم — أوقات فقط، بلا مفتاح ولا سبب (§7.9a).
  List<String> get slotLabels => [
    for (final slot in availableSlots.value?.slots ?? const <AvailableSlot>[])
      WallClock.format(slot.time),
  ];

  int? get selectedSlotIndex {
    final key = selectedSlotKey.value;
    final slots = availableSlots.value?.slots;
    if (key == null || slots == null) return null;
    final index = slots.indexWhere((s) => s.slotKey == key);
    return index == -1 ? null : index;
  }

  void selectSlot(int index) {
    selectedSlotKey.value = availableSlots.value!.slots[index].slotKey;
    customTime.value = null;
    timeError.value = null;
  }

  void setCustomTime(TimeOfDay time) {
    customTime.value = time;
    selectedSlotKey.value = null;
    timeError.value = null;
  }

  int? get _requestedSlotKey =>
      isTimeSectionEnabled.value ? selectedSlotKey.value : null;

  /// الوقت المكتوب بصيغة `H:i` التي يقبلها الخادم، أو `null`.
  String? get _requestedTime {
    if (!isTimeSectionEnabled.value) return null;
    final manual = customTime.value;
    if (manual == null) return null;
    return '${manual.hour.toString().padLeft(2, '0')}:'
        '${manual.minute.toString().padLeft(2, '0')}';
  }

  void onNameChanged(String value) {
    if (hasSubmittedOnce.value) nameError.value = Validators.patientName(value);
  }

  void onPhoneChanged(String value) {
    if (hasSubmittedOnce.value) {
      phoneError.value = Validators.syrianPhone(value);
    }
  }

  /// نص "المتبقي: X من Y" للعرض فقط — السعة قرار الخادم وحده (§7.9).
  String? get remainingCapacityLabel {
    final capacity = selectedSession.value?.capacity;
    if (capacity == null) return null;
    return 'المتبقي: ${capacity.remainingCapacity} من ${capacity.maxPatients}';
  }

  // ===========================================================================
  // الحفظ
  // ===========================================================================

  bool _validate() {
    hasSubmittedOnce.value = true;

    nameError.value = Validators.patientName(nameController.text);
    phoneError.value = Validators.syrianPhone(phoneController.text);

    dateError.value =
        (isDateSectionEnabled.value &&
            selectedDateIndex.value == null &&
            customDate.value == null)
        ? 'يرجى اختيار تاريخ الموعد'
        : null;

    timeError.value =
        (isTimeSectionEnabled.value &&
            _requestedSlotKey == null &&
            _requestedTime == null)
        ? 'يرجى اختيار وقت الموعد'
        : null;

    return nameError.value == null &&
        phoneError.value == null &&
        dateError.value == null &&
        timeError.value == null;
  }

  Future<AddPatientSubmitResult> submit() async {
    saveError.value = null;
    if (!_validate()) return const AddPatientSubmitValidationFailed();
    _confirmations = const BookingConfirmations();
    return _send();
  }

  /// يُستدعى فقط بعد موافقة صريحة على حوار [prompt] — أبدًا تلقائيًا.
  Future<AddPatientSubmitResult> confirmAndSubmit(BookingPrompt prompt) {
    _confirmations = prompt.next;
    return _send();
  }

  Future<AddPatientSubmitResult> _send() async {
    saveError.value = null;

    final session = selectedSession.value;
    if (session == null) {
      const message = 'تعذّر تحديد جلسة العمل لهذا اليوم، أعد اختيار التاريخ.';
      saveError.value = message;
      return const AddPatientSubmitFailure(message);
    }

    final phone = phoneController.text.trim();
    final name = nameController.text.trim();
    final slotKey = _requestedSlotKey;
    final requestedTime = _requestedTime;
    final key = _idempotencyKeyFor(
      '${session.id}|$phone|$name|$slotKey|$requestedTime',
    );

    isSaving.value = true;
    try {
      final data = await _sessions.addVisit(
        session.id,
        phone: phone,
        attendeeName: name,
        idempotencyKey: key,
        slotKey: slotKey,
        requestedTime: requestedTime,
        confirmations: _confirmations,
      );
      _idempotencyKey = null;

      final targetDate = _targetDate;
      Get.find<NotificationsController>().addPatientAddedNotification(
        patientName: name,
        dateLabel: ArabicDate.shortDate(targetDate),
        dayLabel: ArabicDate.dayName(targetDate),
      );

      return AddPatientSubmitSuccess(_successMessage(name, data));
    } on ApiException catch (e) {
      final prompt = BookingPrompt.fromException(e, _confirmations);
      if (prompt != null) return AddPatientSubmitNeedsConfirmation(prompt);

      if (e.code == 'SLOT_NO_LONGER_AVAILABLE') {
        // ليس طريقًا مسدودًا: قائمة جديدة، ويبقى ما كُتب في الحقول.
        selectedSlotKey.value = null;
        await reloadSlots();
      }

      final phoneFieldError = e.fieldErrors?['phone'];
      final nameFieldError = e.fieldErrors?['attendee_name'];
      if (phoneFieldError != null) phoneError.value = phoneFieldError;
      if (nameFieldError != null) nameError.value = nameFieldError;

      saveError.value = e.message;
      return AddPatientSubmitFailure(e.message);
    } finally {
      isSaving.value = false;
    }
  }

  /// الرقم الحقيقي من ردّ الخادم — لا رقم مؤقت ولا فهرس قائمة (§7.9a).
  static String _successMessage(String name, Map<String, dynamic> data) {
    final visit = QueueVisit.fromJson(data);
    final number = visit.queueNumber;
    final time = visit.expectedTime;
    final timePart = time == null
        ? ''
        : '، الوقت المتوقع ${WallClock.format(time)}';
    return number == null
        ? 'تمت إضافة $name$timePart، وسيحصل على رقمه عند المناداة.'
        : 'تمت إضافة $name — الرقم $number$timePart.';
  }

  @override
  void onClose() {
    nameController.dispose();
    phoneController.dispose();
    super.onClose();
  }
}
