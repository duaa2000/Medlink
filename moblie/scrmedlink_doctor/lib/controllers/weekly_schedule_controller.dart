import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../core/network/api_exception.dart';
import '../models/day_schedule.dart';
import '../services/schedule_template_service.dart';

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
  final RxBool isSaving = false.obs;
  final RxnString saveError = RxnString();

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

  void setDayEnabled(int dayIndex, bool value) {
    days[dayIndex].isEnabled = value;
    days.refresh();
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
    days.refresh();
  }

  void clearPatientsErrors(int dayIndex) {
    final day = days[dayIndex];
    if (day.totalPatientsError == null && day.advancePatientsError == null) {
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

  /// يُستدعى عند الضغط على "حفظ البيانات". يتحقق فقط من الأيام المفعّلة
  /// (عدد المرضى الكلي/المسبق مطلوبان لكل يوم مفعّل)، ويُعيد true فقط إذا
  /// كانت كل الأيام المفعّلة صحيحة.
  bool validate() {
    var isValid = true;
    for (final day in days) {
      if (!day.isEnabled) {
        day.totalPatientsError = null;
        day.advancePatientsError = null;
        continue;
      }
      day.totalPatientsError = _requiredPositiveNumber(
        day.totalPatientsController.text,
      );
      day.advancePatientsError = _requiredPositiveNumber(
        day.advancePatientsController.text,
      );
      if (day.totalPatientsError != null || day.advancePatientsError != null) {
        isValid = false;
      }
    }
    days.refresh();
    return isValid;
  }

  /// يُستدعى عند "حفظ البيانات": يُحوّل حالة الشاشة إلى عمليات §6.2 الثلاث
  /// بحسب الفرق بين اليوم على الشاشة وقالبه على الخادم —
  /// مفعّل بلا قالب → إنشاء، مفعّل بقالب → تعديل، معطَّل بقالب → حذف.
  /// يُعيد true فقط عند نجاح التحقق المحلي **و** كل نداءات الخادم.
  ///
  /// الأيام تُعالَج بالتسلسل لا بالتوازي: تعارض الفترات يُرفَض بـ422 لكل
  /// يوم على حدة (§6.2)، فالتسلسل يُبقي رسالة الخطأ منسوبة ليومها بوضوح.
  Future<bool> save() async {
    if (!validate()) return false;

    isSaving.value = true;
    saveError.value = null;

    try {
      for (final day in days) {
        final dayOfWeek = _nameByWeekday[day.weekday];
        if (dayOfWeek == null) continue;

        if (!day.isEnabled) {
          final existingId = day.templateId;
          if (existingId != null) {
            await _templates.delete(existingId);
            day.templateId = null;
          }
          continue;
        }

        final maxPatients = int.parse(day.totalPatientsController.text.trim());
        final advanceQuota = int.parse(
          day.advancePatientsController.text.trim(),
        );
        final startTime = _formatTime(day.range.from);
        final endTime = _formatTime(day.range.to);
        final existingId = day.templateId;

        final saved = existingId == null
            ? await _templates.create(
                dayOfWeek: dayOfWeek,
                startTime: startTime,
                endTime: endTime,
                maxPatients: maxPatients,
                advanceBookingQuota: advanceQuota,
              )
            : await _templates.update(
                existingId,
                dayOfWeek: dayOfWeek,
                startTime: startTime,
                endTime: endTime,
                maxPatients: maxPatients,
                advanceBookingQuota: advanceQuota,
              );
        day.templateId = saved.id;
      }
      days.refresh();
      return true;
    } on ApiException catch (e) {
      saveError.value = e.message;
      days.refresh();
      return false;
    } finally {
      isSaving.value = false;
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
