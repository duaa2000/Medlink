import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../models/day_schedule.dart';
import '../models/schedule_template.dart';
import '../services/schedule_template_service.dart';

/// نتيجة فتح/إغلاق/حفظ يوم واحد — تُعرض كتنبيه عابر (SnackBar) على الشاشة،
/// لا كحالة دائمة (نفس نمط toast/toastError في لوحة الويب).
class DayActionResult {
  const DayActionResult({this.errorMessage, this.successMessage, this.cascade});

  final String? errorMessage;
  final String? successMessage;
  final ScheduleTemplateCascadeSummary? cascade;

  bool get isSuccess => errorMessage == null;
}

/// يحمل الجدول الأسبوعي (أيام العمل المفعّلة وفتراتها الزمنية) عبر كل
/// شاشات التطبيق (permanent — راجع تسجيله في main.dart). كان محليًا داخل
/// شاشة setting2 فقط؛ رُفع لمستوى Controller مشترك لأن شاشة "جدول
/// المواعيد" تحتاج معرفة الأيام المفعّلة أيضًا (لقائمة "اختر تاريخ").
class WeeklyScheduleController extends GetxController {
  WeeklyScheduleController({ScheduleTemplateService? scheduleTemplateService})
    : _templates = scheduleTemplateService ?? ScheduleTemplateService();

  final ScheduleTemplateService _templates;

  final RxBool isLoading = false.obs;
  final RxnString loadError = RxnString();

  /// كل الأيام معطّلة افتراضيًا عند الوصول لهذه الشاشة أول مرة (الحالة
  /// الابتدائية للجدول الأسبوعي — لا يوجد يوم مفعّل قبل أن يختار المستخدم).
  final RxList<DaySchedule> days = <DaySchedule>[
    DaySchedule(weekday: DateTime.saturday, name: 'السبت'),
    DaySchedule(weekday: DateTime.sunday, name: 'الأحد'),
    DaySchedule(weekday: DateTime.monday, name: 'الاثنين'),
    DaySchedule(weekday: DateTime.tuesday, name: 'الثلاثاء'),
    DaySchedule(weekday: DateTime.wednesday, name: 'الأربعاء'),
    DaySchedule(weekday: DateTime.thursday, name: 'الخميس'),
    DaySchedule(weekday: DateTime.friday, name: 'الجمعة'),
  ].obs;

  /// نسخة من GeneralSettingsController.isDailySettingsEnabled (شاشة
  /// setting1)، تُمرَّر عند الضغط على "المتابعة" هناك (راجع
  /// GeneralSettingsScreen._handleContinuePressed) — وليست قراءة حيّة عبر
  /// الشاشتين. عند التعطيل: "عدد المرضى الكلي" لكل يوم يصبح غير قابل
  /// للتعديل ويُشتق تلقائيًا من "عدد المرضى المسبق" (راجع
  /// onAdvancePatientsChanged).
  final RxBool isDailySettingsEnabled = false.obs;

  void setDailySettingsEnabled(bool value) =>
      isDailySettingsEnabled.value = value;

  /// day_of_week (نص من الخادم) → DateTime.weekday (رقم Dart: 1=الاثنين
  /// … 7=الأحد).
  static const Map<String, int> _weekdayByName = {
    'monday': DateTime.monday,
    'tuesday': DateTime.tuesday,
    'wednesday': DateTime.wednesday,
    'thursday': DateTime.thursday,
    'friday': DateTime.friday,
    'saturday': DateTime.saturday,
    'sunday': DateTime.sunday,
  };

  static final Map<int, String> _nameByWeekday = {
    for (final entry in _weekdayByName.entries) entry.value: entry.key,
  };

  static TimeOfDay _parseTime(String hhmm) {
    final parts = hhmm.split(':');
    return TimeOfDay(hour: int.parse(parts[0]), minute: int.parse(parts[1]));
  }

  /// `H:i` كما يشترط الخادم (§6.2) — لا صيغة 12 ساعة ولا ثوانٍ.
  static String _formatTime(TimeOfDay time) =>
      '${time.hour.toString().padLeft(2, '0')}:'
      '${time.minute.toString().padLeft(2, '0')}';

  /// يجلب الجدول الأسبوعي الحقيقي من الخادم (STAFF_API_DOCS §6.1) ويُحدِّث
  /// [days] بناءً عليه: كل يوم له Template مطابق يُصبح مفعّلاً بفترته
  /// وسعته الحقيقيتين، وأي يوم بلا Template يُصبح معطَّلاً. **قراءة فقط** —
  /// لا يمسّ إنشاء/تعديل/حذف Template المحلي في setting2 (خارج نطاق هذه
  /// الدالة تمامًا).
  Future<void> load() async {
    isLoading.value = true;
    loadError.value = null;

    try {
      // لا حاجة لمعرّف العيادة هنا: نطاق هذا الـendpoint مُشتق من التوكن
      // مباشرة (بلا {clinic} في المسار)، خلافًا لإعدادات العيادة (§5).
      final templates = await _templates.list();
      final templatesByWeekday = {
        for (final template in templates)
          if (_weekdayByName.containsKey(template.dayOfWeek))
            _weekdayByName[template.dayOfWeek]!: template,
      };

      for (final day in days) {
        // حالة كل يوم العابرة (تعديل غير محفوظ، أخطاء حقول) تُصفَّر عند كل
        // تحميل — القيم التي وصلت للتو من الخادم هي الحقيقة الآن.
        day.isDirty = false;
        day.totalPatientsError = null;
        day.advancePatientsError = null;

        final template = templatesByWeekday[day.weekday];
        if (template == null) {
          day.isEnabled = false;
          day.templateId = null;
          continue;
        }
        day.isEnabled = true;
        day.templateId = template.id;
        day.range = TimeRange(
          from: _parseTime(template.startTime),
          to: _parseTime(template.endTime),
        );
        day.totalPatientsController.text = '${template.maxPatients}';
        day.advancePatientsController.text =
            '${template.advanceBookingQuota ?? template.maxPatients}';
      }
      days.refresh();
    } on ApiException catch (e) {
      loadError.value = e.message;
    } finally {
      isLoading.value = false;
    }
  }

  bool isDayEnabled(DateTime date) {
    return days.firstWhere((d) => d.weekday == date.weekday).isEnabled;
  }

  void setTime({
    required int dayIndex,
    required bool isFrom,
    required TimeOfDay time,
  }) {
    final day = days[dayIndex];
    final old = day.range;
    day.range = isFrom
        ? TimeRange(from: time, to: old.to)
        : TimeRange(from: old.from, to: time);
    day.isDirty = true;
    days.refresh();
  }

  void clearPatientsErrors(int dayIndex) {
    final day = days[dayIndex];
    day.isDirty = true;
    if (day.totalPatientsError == null && day.advancePatientsError == null) {
      days.refresh();
      return;
    }
    day.totalPatientsError = null;
    day.advancePatientsError = null;
    days.refresh();
  }

  /// "عدد المرضى المسبق" تغيّر. عندما تكون "الإعدادات اليومية" (setting1)
  /// معطّلة، "عدد المرضى الكلي" ليس حقلاً مستقلاً — يُطابق نفس القيمة
  /// المُدخَلة هنا تلقائيًا (راجع تعليق [isDailySettingsEnabled]).
  void onAdvancePatientsChanged(int dayIndex) {
    final day = days[dayIndex];
    if (!isDailySettingsEnabled.value) {
      day.totalPatientsController.text = day.advancePatientsController.text;
    }
    clearPatientsErrors(dayIndex);
  }

  String? _requiredPositiveNumber(String value) {
    final trimmed = value.trim();
    if (trimmed.isEmpty) return 'قيمة مطلوبة';
    final parsed = int.tryParse(trimmed);
    if (parsed == null || parsed <= 0) return 'قيمة غير صحيحة';
    return null;
  }

  /// يتحقق من حقول يوم واحد فقط (لا كل الأيام دفعة واحدة — كل يوم يُحفَظ
  /// بمعزل عن غيره الآن، مطابقةً للوحة الويب).
  bool _validateDay(DaySchedule day) {
    day.totalPatientsError = _requiredPositiveNumber(
      day.totalPatientsController.text,
    );
    day.advancePatientsError = _requiredPositiveNumber(
      day.advancePatientsController.text,
    );

    // Booking Policy §6: الحجز المسبق سقف أعلى فقط، لا يتجاوز السعة الكلية
    // أبدًا (الخادم يرفضها بـ`lte:max_patients`). تكرار الشرط هنا محليًا
    // فقط لعرض رسالة عربية تحت الحقل الصحيح مباشرة بدل رسالة الخادم
    // الخام بالإنجليزية؛ الخادم يبقى المرجع الفعلي ويعيد التحقق دومًا.
    if (day.totalPatientsError == null && day.advancePatientsError == null) {
      final total = int.parse(day.totalPatientsController.text.trim());
      final advance = int.parse(day.advancePatientsController.text.trim());
      if (advance > total) {
        day.advancePatientsError = 'يجب ألا يتجاوز عدد المرضى الكلي ($total)';
      }
    }

    days.refresh();
    return day.totalPatientsError == null && day.advancePatientsError == null;
  }

  /// قيم يوم جديد يُفتَح للتو — مطابقة حرفيًا لِـ`DEFAULTS` في
  /// `schedule-templates.js` (لوحة الويب)، فتتفق النتيجة أيًّا كانت الواجهة
  /// المُستخدَمة.
  static const _defaultStartTime = '09:00';
  static const _defaultEndTime = '14:00';
  static const _defaultMaxPatients = 20;
  static const _defaultAdvanceQuota = 15;

  /// تفعيل يوم مغلق: إنشاء قالبه فورًا بقيم افتراضية، بلا انتظار زر حفظ —
  /// الموظفة تُعدِّل التفاصيل وتحفظها لاحقًا بزر "حفظ اليوم" إن أرادت قيمًا
  /// مختلفة (مطابقةً لسلوك مفتاح التفعيل في لوحة الويب).
  Future<DayActionResult?> openDay(int dayIndex) async {
    final day = days[dayIndex];
    final dayOfWeek = _nameByWeekday[day.weekday]!;

    day.isSaving = true;
    days.refresh();
    try {
      await _templates.create(
        dayOfWeek: dayOfWeek,
        startTime: _defaultStartTime,
        endTime: _defaultEndTime,
        maxPatients: _defaultMaxPatients,
        advanceBookingQuota: _defaultAdvanceQuota,
      );
      return const DayActionResult(successMessage: 'تم فتح اليوم للحجز.');
    } on ApiException catch (e) {
      return DayActionResult(errorMessage: e.message);
    } finally {
      day.isSaving = false;
      // إعادة القراءة من الخادم دومًا (نجاحًا أو فشلًا) تُبقي الحالة
      // المعروضة مطابقة للحقيقة — مفتاح التفعيل يعود لموضعه تلقائيًا إن
      // فشل الإنشاء، بلا حاجة لعكسه يدويًا.
      await load();
    }
  }

  /// إغلاق يوم مفعَّل: حذف قالبه (حذف ناعم — الجلسات المولَّدة سابقًا
  /// وحجوزاتها لا تتأثر، §6.2). تأكيد الإغلاق من الموظفة مسؤولية الشاشة.
  Future<DayActionResult?> closeDay(int dayIndex) async {
    final day = days[dayIndex];
    final existingId = day.templateId;
    if (existingId == null) return null;

    day.isSaving = true;
    days.refresh();
    try {
      await _templates.delete(existingId);
      return const DayActionResult(successMessage: 'تم إغلاق اليوم.');
    } on ApiException catch (e) {
      return DayActionResult(errorMessage: e.message);
    } finally {
      day.isSaving = false;
      await load();
    }
  }

  /// حفظ تعديلات يوم مفعَّل فعليًا (زر "حفظ اليوم" — يبقى معطَّلاً إلى أن
  /// يتغيّر حقل واحد على الأقل، راجع [DaySchedule.isDirty]). `null` تعني
  /// فشل تحقق محلي بحت (الأخطاء ظاهرة بالفعل تحت الحقول) فلا داعي لتنبيه
  /// عابر إضافي.
  Future<DayActionResult?> saveDay(int dayIndex) async {
    final day = days[dayIndex];
    final existingId = day.templateId;
    if (existingId == null || !_validateDay(day)) return null;

    final dayOfWeek = _nameByWeekday[day.weekday]!;
    final maxPatients = int.parse(day.totalPatientsController.text.trim());
    final advanceQuota = int.parse(day.advancePatientsController.text.trim());
    final startTime = _formatTime(day.range.from);
    final endTime = _formatTime(day.range.to);

    day.isSaving = true;
    days.refresh();
    try {
      final result = await _templates.update(
        existingId,
        dayOfWeek: dayOfWeek,
        startTime: startTime,
        endTime: endTime,
        maxPatients: maxPatients,
        advanceBookingQuota: advanceQuota,
      );
      return DayActionResult(
        successMessage: 'تم حفظ دوام اليوم.',
        cascade: result.cascade,
      );
    } on ApiException catch (e) {
      return DayActionResult(errorMessage: e.message);
    } finally {
      day.isSaving = false;
      await load();
    }
  }

  @override
  void onClose() {
    for (final day in days) {
      day.dispose();
    }
    super.onClose();
  }
}
