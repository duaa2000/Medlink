import 'dart:math';

import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../core/utils/arabic_date.dart';
import '../core/utils/validators.dart';
import '../models/clinic_session.dart';
import '../services/auth_service.dart';
import '../services/clinic_settings_service.dart';
import '../services/session_service.dart';
import 'notifications_controller.dart';
import 'weekly_schedule_controller.dart';

/// نتيجة استدعاء [AddPatientController.submit]/[AddPatientController.confirmOverCapacityAndSubmit].
/// `sealed` حتى تفرض شاشة العرض معالجة كل الحالات (لا حالة منسيّة).
sealed class AddPatientSubmitResult {
  const AddPatientSubmitResult();
}

class AddPatientSubmitSuccess extends AddPatientSubmitResult {
  const AddPatientSubmitSuccess();
}

/// فشل تحقق محلي — رسائل الحقول (nameError/phoneError/…) مملوءة أصلاً،
/// لا حاجة لرسالة عامة إضافية.
class AddPatientSubmitValidationFailed extends AddPatientSubmitResult {
  const AddPatientSubmitValidationFailed();
}

/// السعة ستُتجاوَز — يحمل أرقام `errors.capacity` الخام كما وصلت من الخادم
/// (STAFF_API_DOCS §7.9): `{max_patients, current:{...}, resulting:{...}}`.
/// يجب عرضها للموظف وأخذ تأكيد صريح؛ لا إعادة إرسال تلقائيًا مطلقًا.
class AddPatientSubmitNeedsOverCapacityConfirm extends AddPatientSubmitResult {
  const AddPatientSubmitNeedsOverCapacityConfirm(this.capacityDetails);
  final Map<String, dynamic> capacityDetails;
}

class AddPatientSubmitFailure extends AddPatientSubmitResult {
  const AddPatientSubmitFailure(this.message);
  final String message;
}

/// يدير حالة شاشة "إضافة مريض": اسم/رقم هاتف المريض، وتاريخ/وقت الموعد.
///
/// التاريخ والوقت لم يعودا محليَّين بحتَين: [dateOptions] تُبنى من الجدول
/// الأسبوعي الحقيقي (`WeeklyScheduleController`، مصدره `GET
/// schedule-templates`)، و[timeOptions]/سعة الاستيعاب المعروضة تُشتق من
/// جلسة اليوم المختار فعليًا (`GET sessions/by-date/{date}`،
/// STAFF_API_DOCS §7.1). الحجز نفسه يُرسَل فعليًا عبر
/// `POST sessions/{id}/visits` (§7.9).
///
/// **خارج نطاق هذه الشاشة عمدًا:** لا تستدعي بعد الآن أي شيء من
/// `HomeController` (كانت تضيف للقائمة المحلية سابقًا) — قائمة الرئيسية/جدول
/// المواعيد لا تزالان محليَّتين تمامًا ولن تعكسا هذا الحجز فورًا، إلى أن
/// تُربطا في مرحلة منفصلة لاحقة.
class AddPatientController extends GetxController {
  AddPatientController({
    SessionService? sessionService,
    ClinicSettingsService? clinicSettingsService,
    AuthService? authService,
  }) : _sessions = sessionService ?? SessionService(),
       _clinicSettings = clinicSettingsService ?? ClinicSettingsService(),
       _auth = authService ?? AuthService();

  final SessionService _sessions;
  final ClinicSettingsService _clinicSettings;
  final AuthService _auth;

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
  final RxBool isTimeSectionEnabled = true.obs;

  /// تحميل الجدول الأسبوعي/مدة الفحص القياسية عند فتح الشاشة (راجع [load]).
  final RxBool isLoading = false.obs;
  final RxnString loadError = RxnString();

  /// حفظ الموعد فعليًا على الخادم (راجع [submit]).
  final RxBool isSaving = false.obs;
  final RxnString saveError = RxnString();

  /// أيام قادمة **مفعّلة فعليًا بالجدول الأسبوعي الحقيقي فقط** — لا "6 أيام"
  /// ثابتة كما كانت سابقًا. تُبنى في [load] من
  /// `WeeklyScheduleController.isDayEnabled`.
  final RxList<DateTime> dateOptions = <DateTime>[].obs;

  /// أوقات مشتقة من ساعات جلسة اليوم المختار فعليًا (تُملأ عند اختيار تاريخ،
  /// راجع [_loadSessionForSelectedDate]) — قائمة مرشَّحة تُعرَض على الموظف
  /// لإرسالها كـ`requested_time`؛ **ليست** الترتيب الفعلي في الطابور (ذلك
  /// قرار الخادم وحده عبر مسارات التوزيع الثلاثة، STAFF_API_DOCS §7.9).
  final RxList<String> timeOptions = <String>[].obs;

  final RxnInt selectedDateIndex = RxnInt();
  final RxnInt selectedTimeIndex = RxnInt();

  /// تاريخ يختاره الطاقم خارج الشبكة المعروضة ("أو تاريخ آخر" في الويب) —
  /// يسمح بالحجز ليوم عمل غير ظاهر ضمن الأيام القليلة الأولى.
  final Rxn<DateTime> customDate = Rxn<DateTime>();

  /// الوقت المطلوب كما تكتبه الموظفة بحرّية — الويب تحوّل من قائمة فترات
  /// ثابتة إلى إدخال وقت يدوي عمدًا، لأن `requested_time` طلبٌ يوجّه
  /// الإدراج لا اختيارٌ من فترات محجوزة مسبقًا.
  final Rxn<TimeOfDay> customTime = Rxn<TimeOfDay>();

  /// جلسة التاريخ المختار حاليًا (أو جلسة اليوم إن كان قسم التاريخ معطَّلاً)
  /// — مصدر معرّف الجلسة الذي يُرسَل إليه الموعد، وسعتها للعرض فقط.
  final Rxn<ClinicSession> selectedSession = Rxn<ClinicSession>();
  final RxBool isSessionLoading = false.obs;
  final RxnString sessionLoadError = RxnString();

  int? _standardDurationMinutes;

  /// مفتاح واحد لعمر هذا الـController (فتحة شاشة واحدة = محاولة حجز
  /// منطقية واحدة)، يُعاد استخدامه لأي إعادة محاولة لنفس الطلب — بما فيها
  /// تأكيد تجاوز السعة، فهو امتداد لنفس المحاولة لا محاولة جديدة
  /// (STAFF_API_DOCS §2, §7.9).
  late final String _idempotencyKey = _generateIdempotencyKey();

  static String _generateIdempotencyKey() {
    final timestamp = DateTime.now().microsecondsSinceEpoch;
    final suffix = Random().nextInt(1 << 32);
    return 'add-patient-$timestamp-$suffix';
  }

  static DateTime _dateOnly(DateTime date) =>
      DateTime(date.year, date.month, date.day);

  // ===========================================================================
  // تحميل الجدول الأسبوعي + مدة الفحص القياسية (يُستدعى من الشاشة عند
  // initState، بنفس نمط GeneralSettingsController.load).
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

      final clinicId =
          await _auth.readClinicId() ?? await _auth.fetchAndCacheClinicId();
      final settings = await _clinicSettings.fetch(clinicId);
      _standardDurationMinutes = settings.standardAppointmentDurationMinutes;

      _buildDateOptions();
    } on ApiException catch (e) {
      loadError.value = e.message;
    } on AuthException catch (e) {
      loadError.value = e.message;
    } finally {
      isLoading.value = false;
    }
  }

  /// يفحص الأيام القادمة (نافذة 30 يومًا) ويُبقي فقط ما كان
  /// `isDayEnabled` — بنفس منطق `TableAppointmentsController.selectableDates`
  /// الحالي (إعادة استخدام، لا اختراع منطق جديد)، بحد أقصى معقول لعدد
  /// الخيارات المعروضة في الشبكة.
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
    selectedTimeIndex.value = null;
    customTime.value = null;
    await _loadSessionForSelectedDate();
  }

  /// اختيار تاريخ حرّ: يُلغي اختيار الشبكة ويُحمّل جلسة ذلك اليوم.
  Future<void> selectCustomDate(DateTime date) async {
    customDate.value = _dateOnly(date);
    selectedDateIndex.value = null;
    dateError.value = null;
    selectedTimeIndex.value = null;
    customTime.value = null;
    await _loadSessionForSelectedDate();
  }

  void setCustomTime(TimeOfDay time) {
    customTime.value = time;
    selectedTimeIndex.value = null;
    timeError.value = null;
  }

  /// نص الوقت المختار بصيغة `H:i` التي يقبلها الخادم، أو `null` إن لم
  /// يُحدَّد وقت (فيضع الخادم الموعد في أول مكان شاغر).
  String? get selectedRequestedTime {
    if (!isTimeSectionEnabled.value) return null;
    final manual = customTime.value;
    if (manual != null) {
      return '${manual.hour.toString().padLeft(2, '0')}:'
          '${manual.minute.toString().padLeft(2, '0')}';
    }
    final index = selectedTimeIndex.value;
    return index == null ? null : timeOptions[index];
  }

  Future<void> _loadSessionForSelectedDate() async {
    final date = !isDateSectionEnabled.value
        ? _dateOnly(DateTime.now())
        : customDate.value ??
              (selectedDateIndex.value != null
                  ? dateOptions[selectedDateIndex.value!]
                  : _dateOnly(DateTime.now()));

    selectedSession.value = null;
    timeOptions.clear();
    isSessionLoading.value = true;
    sessionLoadError.value = null;

    try {
      final session = await _sessions.forDate(date);
      selectedSession.value = session;
      timeOptions.assignAll(_generateTimeSlots(session));
    } on ApiException catch (e) {
      sessionLoadError.value = e.message;
    } finally {
      isSessionLoading.value = false;
    }
  }

  /// تقطيع [ClinicSession.startTime]–[ClinicSession.endTime] بخطوة مدة
  /// الفحص القياسية — قائمة أوقات مرشَّحة للعرض فقط (راجع تعليق [timeOptions]).
  List<String> _generateTimeSlots(ClinicSession session) {
    final duration = _standardDurationMinutes ?? 15;
    final start = _parseMinutes(session.startTime);
    final end = _parseMinutes(session.endTime);

    final slots = <String>[];
    for (var minutes = start; minutes < end; minutes += duration) {
      slots.add(_formatMinutes(minutes));
    }
    return slots;
  }

  static int _parseMinutes(String hhmm) {
    final parts = hhmm.split(':');
    return int.parse(parts[0]) * 60 + int.parse(parts[1]);
  }

  static String _formatMinutes(int minutes) {
    final hour = (minutes ~/ 60) % 24;
    final minute = minutes % 60;
    return '${hour.toString().padLeft(2, '0')}:${minute.toString().padLeft(2, '0')}';
  }

  void selectTime(int index) {
    selectedTimeIndex.value = index;
    timeError.value = null;
  }

  void onNameChanged(String value) {
    if (hasSubmittedOnce.value) nameError.value = Validators.patientName(value);
  }

  void onPhoneChanged(String value) {
    if (hasSubmittedOnce.value) phoneError.value = Validators.syrianPhone(value);
  }

  /// نص "المتبقي: X من Y" للعرض فقط — لا استخدام له في أي قرار قبول/رفض
  /// محلي؛ السعة قرار الخادم وحده (§7.9).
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
        (isTimeSectionEnabled.value && selectedRequestedTime == null)
        ? 'يرجى اختيار وقت الموعد'
        : null;

    return nameError.value == null &&
        phoneError.value == null &&
        dateError.value == null &&
        timeError.value == null;
  }

  Future<AddPatientSubmitResult> submit() =>
      _submit(confirmOverCapacity: false);

  /// يُستدعى بعد موافقة صريحة من الموظف على حوار تجاوز السعة — أبدًا
  /// تلقائيًا (STAFF_API_DOCS §7.9: "never auto-retry with
  /// confirm_over_capacity: true").
  Future<AddPatientSubmitResult> confirmOverCapacityAndSubmit() =>
      _submit(confirmOverCapacity: true);

  Future<AddPatientSubmitResult> _submit({
    required bool confirmOverCapacity,
  }) async {
    saveError.value = null;

    // إعادة محاولة تأكيد تجاوز السعة تتخطّى التحقق المحلي (جرى بالفعل في
    // المحاولة الأولى لنفس البيانات نفسها).
    if (!confirmOverCapacity && !_validate()) {
      return const AddPatientSubmitValidationFailed();
    }

    final session = selectedSession.value;
    if (session == null) {
      const message = 'تعذّر تحديد جلسة العمل لهذا اليوم، أعد اختيار التاريخ.';
      saveError.value = message;
      return const AddPatientSubmitFailure(message);
    }

    final requestedTime = selectedRequestedTime;

    isSaving.value = true;
    try {
      await _sessions.addVisit(
        session.id,
        phone: phoneController.text.trim(),
        attendeeName: nameController.text.trim(),
        requestedTime: requestedTime,
        confirmOverCapacity: confirmOverCapacity,
        idempotencyKey: _idempotencyKey,
      );

      final targetDate =
          customDate.value ??
          (isDateSectionEnabled.value && selectedDateIndex.value != null
              ? dateOptions[selectedDateIndex.value!]
              : _dateOnly(DateTime.now()));

      Get.find<NotificationsController>().addPatientAddedNotification(
        patientName: nameController.text.trim(),
        dateLabel: ArabicDate.shortDate(targetDate),
        dayLabel: ArabicDate.dayName(targetDate),
      );

      return const AddPatientSubmitSuccess();
    } on ApiException catch (e) {
      if (e.code == 'OVER_CAPACITY_CONFIRMATION_REQUIRED' &&
          e.capacityDetails != null) {
        return AddPatientSubmitNeedsOverCapacityConfirm(e.capacityDetails!);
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

  @override
  void onClose() {
    nameController.dispose();
    phoneController.dispose();
    super.onClose();
  }
}
