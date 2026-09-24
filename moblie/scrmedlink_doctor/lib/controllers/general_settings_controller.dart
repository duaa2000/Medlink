import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../models/clinic_settings.dart';
import '../services/auth_service.dart';
import '../services/clinic_settings_service.dart';

/// يدير حالة شاشة "الإعدادات العامة" (الخطوة 1 من 2)، ومربوطة بـ
/// `GET|PATCH /api/v1/staff/clinics/{clinic}/settings` (STAFF_API_DOCS §5).
///
/// **"من الساعة" مربوط الآن** بـ`daily_booking_opens_at` — وهو وقت مطلق
/// "HH:mm" أضافه الخادم في 2026-09-16 ليعبّر عمّا عجز عنه
/// `daily_booking_opens_minutes_before` (إزاحة نسبية لبدء كل جلسة، فتقع عند
/// ساعة مختلفة كل يوم). حين يُضبَط فهو **المرجع**، ويرافقه
/// `daily_booking_opens_days_before` (0 صباح اليوم نفسه، 1 مساء اليوم السابق).
///
/// **حقول ما زالت محلية، وسببها:**
/// - "إلى الساعة": لا مقابل حقيقي له. الإغلاق يقرره الخادم تلقائيًا كأبكر
///   ثلاثة أحداث (منتصف الجلسة، إيقاف الموظف للاستقبال، اكتمال السعة
///   اليومية — STAFF_API_DOCS §7.2)، و`daily_booking_closes_minutes_before`
///   "لم يعد يحكم الإغلاق" ومصيره (إعادة توظيف أو إلغاء) قرار مفتوح في §5.1.
///   ربطه به سيوهم الموظفة بتحكّم لا وجود له، لذا بقي محليًا حتى يُحسم.
/// - "عدد المرضى" (لم يعد لهما حقل في هذه الشاشة) ينتميان أصلًا إلى
///   `schedule-templates` (لكل يوم أسبوع سعته الخاصة)، لا إلى إعدادات
///   العيادة العامة هنا.
class GeneralSettingsController extends GetxController {
  GeneralSettingsController({
    ClinicSettingsService? clinicSettingsService,
    AuthService? authService,
  }) : _settings = clinicSettingsService ?? ClinicSettingsService(),
       _auth = authService ?? AuthService();

  final ClinicSettingsService _settings;
  final AuthService _auth;

  int? _clinicId;

  /// آخر إعدادات وصلت من الخادم — منها تُعاد قيم الإزاحة المحفوظة التي لا
  /// تُعدَّل من هذه الشاشة (راجع [ClinicSettings.hasStoredOffset]).
  ClinicSettings? _loaded;

  final RxBool isLoading = false.obs;
  final RxBool isSaving = false.obs;
  final RxnString loadError = RxnString();
  final RxnString saveError = RxnString();

  // ===========================================================================
  // إعدادات المواعيد اليومية — daily_booking_enabled
  // ===========================================================================

  final RxBool isDailySettingsEnabled = false.obs;

  /// "من الساعة" — يُحفَظ في `daily_booking_opens_at`.
  final Rx<TimeOfDay> fromTime = const TimeOfDay(hour: 9, minute: 0).obs;

  /// مدة نافذة الحجز المسبق بالأيام (`advance_booking_window_days`، 1-180).
  final TextEditingController advanceDaysController = TextEditingController();
  final RxnString advanceDaysError = RxnString();

  /// `daily_booking_opens_days_before`: 0 صباح يوم الجلسة، 1 مساء اليوم
  /// السابق. الخادم لا يقبل غيرهما.
  final RxInt opensDaysBefore = 0.obs;

  void setOpensDaysBefore(int value) => opensDaysBefore.value = value;

  void toggleDailySettings(bool value) => isDailySettingsEnabled.value = value;

  // ===========================================================================
  // الإعدادات الافتراضية — patient_notes / examination_fee /
  // standard_appointment_duration_minutes
  // ===========================================================================

  /// اختياري بالكامل على الخادم أيضًا (`nullable`) — الطبيب غير مُلزَم
  /// بتعبئته.
  final TextEditingController instructionsController = TextEditingController();

  final TextEditingController examinationCostController =
      TextEditingController();
  final RxnString examinationCostError = RxnString();

  /// من 10 دقائق إلى 60 دقيقة (ساعة كاملة)، بفارق 5 دقائق بين كل قيمة والتي
  /// تليها. الخادم يقبل مجالًا أوسع (5-120)؛ هذا تبسيط مقصود للواجهة.
  static const List<int> appointmentDurationOptions = [
    10,
    15,
    20,
    25,
    30,
    35,
    40,
    45,
    50,
    55,
    60,
  ];

  final RxInt appointmentDuration = 20.obs;

  void setAppointmentDuration(int minutes) {
    appointmentDuration.value = minutes;
  }

  void setFromTime(TimeOfDay time) => fromTime.value = time;

  String formatTime(TimeOfDay time) {
    final hour = time.hourOfPeriod == 0 ? 12 : time.hourOfPeriod;
    final minute = time.minute.toString().padLeft(2, '0');
    final period = time.period == DayPeriod.am ? 'ص' : 'م';
    return '$period ${hour.toString().padLeft(2, '0')}:$minute';
  }

  /// أقرب قيمة ضمن [appointmentDurationOptions] لقيمة الخادم — فقد يعيد
  /// الخادم قيمة صالحة عنده (5-120) لا تطابق شبكة الـ5-دقائق المبسَّطة هنا.
  int _nearestDurationOption(int minutes) {
    return appointmentDurationOptions.reduce(
      (a, b) => (b - minutes).abs() < (a - minutes).abs() ? b : a,
    );
  }

  // ===========================================================================
  // تحميل الإعدادات الحالية من الخادم
  // ===========================================================================

  Future<void> load() async {
    isLoading.value = true;
    loadError.value = null;

    try {
      _clinicId ??= await _auth.readClinicId() ?? await _auth.fetchAndCacheClinicId();
      final settings = await _settings.fetch(_clinicId!);
      _applyToFields(settings);
    } on ApiException catch (e) {
      loadError.value = e.message;
    } on AuthException catch (e) {
      loadError.value = e.message;
    } finally {
      isLoading.value = false;
    }
  }

  void _applyToFields(ClinicSettings settings) {
    instructionsController.text = settings.patientNotes ?? '';
    examinationCostController.text =
        settings.examinationFeeAsInt?.toString() ?? '';
    appointmentDuration.value = _nearestDurationOption(
      settings.standardAppointmentDurationMinutes,
    );
    advanceDaysController.text = '${settings.advanceBookingWindowDays}';
    _loaded = settings;
    isDailySettingsEnabled.value = settings.dailyBookingEnabled;

    // وقت مطلق فقط؛ العيادة التي ما زالت تعتمد الإزاحة النسبية تصل بـnull
    // فنُبقي القيمة المعروضة كما هي بدل اختلاق ساعة لا تعبّر عن إعداداتها.
    final opensAt = _parseHhMm(settings.dailyBookingOpensAt);
    if (opensAt != null) fromTime.value = opensAt;
    opensDaysBefore.value = settings.dailyBookingOpensDaysBefore;
  }

  static TimeOfDay? _parseHhMm(String? value) {
    if (value == null || value.isEmpty) return null;
    final parts = value.split(':');
    if (parts.length < 2) return null;
    final hour = int.tryParse(parts[0]);
    final minute = int.tryParse(parts[1]);
    if (hour == null || minute == null) return null;
    return TimeOfDay(hour: hour, minute: minute);
  }

  static String _formatHhMm(TimeOfDay time) =>
      '${time.hour.toString().padLeft(2, '0')}:'
      '${time.minute.toString().padLeft(2, '0')}';

  // ===========================================================================
  // الحفظ — كل الحقول هنا مطلوبة عدا instructionsController
  // ===========================================================================

  String? _requiredPositiveNumber(String value, String emptyMessage) {
    final trimmed = value.trim();
    if (trimmed.isEmpty) return emptyMessage;
    final parsed = int.tryParse(trimmed);
    if (parsed == null || parsed <= 0) return 'قيمة غير صحيحة';
    return null;
  }

  bool _validateLocally() {
    examinationCostError.value = _requiredPositiveNumber(
      examinationCostController.text,
      'كلفة المعاينة مطلوبة',
    );

    final days = int.tryParse(advanceDaysController.text.trim());
    advanceDaysError.value = (days == null || days < 1 || days > 180)
        ? 'من 1 إلى 180 يومًا'
        : null;

    return examinationCostError.value == null && advanceDaysError.value == null;
  }

  /// يُستدعى عند الضغط على "المتابعة للجدول الأسبوعي". يُعيد true فقط عند
  /// نجاح التحقق المحلي **و** نجاح الحفظ الفعلي على الخادم.
  Future<bool> save() async {
    if (!_validateLocally()) return false;
    if (_clinicId == null) {
      saveError.value = 'تعذّر تحديد العيادة، أعد فتح الشاشة.';
      return false;
    }

    isSaving.value = true;
    saveError.value = null;

    try {
      await _settings.update(
        _clinicId!,
        patientNotes: instructionsController.text.trim().isEmpty
            ? null
            : instructionsController.text.trim(),
        examinationFee: int.parse(examinationCostController.text.trim()),
        standardAppointmentDurationMinutes: appointmentDuration.value,
        dailyBookingEnabled: isDailySettingsEnabled.value,
        dailyBookingOpensAt: _formatHhMm(fromTime.value),
        dailyBookingOpensDaysBefore: opensDaysBefore.value,
        advanceBookingWindowDays: int.parse(advanceDaysController.text.trim()),
        includeStoredOffset: _loaded?.hasStoredOffset ?? false,
        dailyBookingOpensMinutesBefore: _loaded?.dailyBookingOpensMinutesBefore,
        dailyBookingClosesMinutesBefore:
            _loaded?.dailyBookingClosesMinutesBefore,
      );
      return true;
    } on ApiException catch (e) {
      final feeError = e.fieldErrors?['examination_fee'];
      if (feeError != null) examinationCostError.value = feeError;
      saveError.value = e.message;
      return false;
    } finally {
      isSaving.value = false;
    }
  }

  @override
  void onClose() {
    instructionsController.dispose();
    examinationCostController.dispose();
    advanceDaysController.dispose();
    super.onClose();
  }
}
