import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../controllers/postponing_appointment_controller.dart';
import '../../core/constants/app_colors.dart';
import '../../core/utils/arabic_date.dart';
import '../../core/utils/wall_clock.dart';
import '../../models/booking_confirmations.dart';
import '../../models/queue_visit.dart';
import '../../widgets/booking_prompt_dialog.dart';
import '../../widgets/date_pill_grid.dart';
import '../../widgets/gradient_button.dart';
import '../../widgets/notifications_bottom_sheet.dart';
import 'setting1.dart';

/// شاشة "تأجيل المواعيد" — مطابقة لآلية لوحة الويب (`staff/postpone`):
/// الموظفة تفتح يوم المصدر، وتُحدِّد بمربعات اختيار أي المواعيد تُؤجَّل من
/// قائمة كاملة (تتاليًا بلا فجوة)، ثم تختار الوجهة من شبكة أيام أوّلها يوم
/// المصدر نفسه ("نفس اليوم"). لا تبويب فردي/جماعي ولا تبويب
/// نفس-يوم/يوم-آخر — كلاهما يُشتقّان من التحديد والوجهة.
class PostponingAppointmentsScreen extends StatefulWidget {
  const PostponingAppointmentsScreen({
    super.key,
    required this.initialSourceDate,
    this.preselectedVisitId,
  });

  /// اليوم المعروض عند فتح الشاشة — اليوم الحالي من الرئيسية، أو اليوم
  /// المعروض في جدول المواعيد.
  final DateTime initialSourceDate;

  /// موعد بعينه فُتحت الشاشة من أجله (زر "تأجيل الموعد" من قائمة خيارات
  /// مريض) — يُحدَّد تلقائيًا مرة واحدة، تمامًا كمعامل `?visit=` في الويب.
  final int? preselectedVisitId;

  @override
  State<PostponingAppointmentsScreen> createState() =>
      _PostponingAppointmentsScreenState();
}

class _PostponingAppointmentsScreenState
    extends State<PostponingAppointmentsScreen> {
  late final PostponingAppointmentController controller = Get.put(
    PostponingAppointmentController(
      initialSourceDate: widget.initialSourceDate,
      preselectedVisitId: widget.preselectedVisitId,
    ),
  );

  @override
  void dispose() {
    Get.delete<PostponingAppointmentController>();
    super.dispose();
  }

  void _openSettings() {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const GeneralSettingsScreen()),
    );
  }

  static String _formatClock(TimeOfDay time, BuildContext context) {
    final hour = time.hourOfPeriod == 0 ? 12 : time.hourOfPeriod;
    final minute = time.minute.toString().padLeft(2, '0');
    final period = time.period == DayPeriod.am ? 'ص' : 'م';
    return '$period ${hour.toString().padLeft(2, '0')}:$minute';
  }

  // ===========================================================================
  // الإرسال + حوارات التأكيد
  // ===========================================================================

  /// الخادم يطلب التأكيدات واحدًا تلو الآخر (المعاينة، السعة، الوقت، حصة
  /// المسبق) بلا ترتيب مضمون؛ كل موافقة تُضاف لما سبقها وتُعاد المحاولة،
  /// و"تراجع" يُنهي التبادل بلا أي طلب (§7.7).
  Future<void> _handleSubmit() async {
    final blocker = controller.blockerMessage;
    if (blocker != null) return;

    var confirm = false;
    var confirmations = const BookingConfirmations();
    var result = await controller.save();

    while (true) {
      if (!mounted) return;
      switch (result.outcome) {
        case PostponeOutcome.done:
          Navigator.pop(context, true);
          return;
        case PostponeOutcome.failed:
          return;
        case PostponeOutcome.needsConfirm:
          final approved = await _showConfirmDialog(result.preview);
          if (approved != true) return;
          confirm = true;
        case PostponeOutcome.needsBookingConfirm:
          final prompt = result.prompt!;
          if (!await showBookingPromptDialog(context, prompt)) return;
          confirmations = prompt.next;
      }
      result = await controller.save(
        confirm: confirm,
        confirmations: confirmations,
      );
    }
  }

  Future<bool?> _showConfirmDialog(PostponePreview? preview) {
    return showDialog<bool>(
      context: context,
      builder: (dialogContext) {
        return Directionality(
          textDirection: TextDirection.rtl,
          child: AlertDialog(
            title: const Text('تأكيد التأجيل'),
            content: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    preview == null
                        ? 'سيتم تأجيل المواعيد المحددة.'
                        : 'عدد المواعيد المتأثرة: ${preview.affectedCount}',
                    style: const TextStyle(fontWeight: FontWeight.w700),
                  ),
                  const SizedBox(height: 12),
                  if (preview != null)
                    for (final item in preview.items)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 6),
                        child: Text(
                          'رقم الدور ${item.queueNumber ?? '—'}: '
                          '${item.from == null ? '—' : WallClock.format(item.from!)} '
                          '← ${item.to == null ? '—' : WallClock.format(item.to!)}',
                          textDirection: TextDirection.rtl,
                          style: const TextStyle(fontSize: 13),
                        ),
                      ),
                  const SizedBox(height: 10),
                  const Text(
                    'ينتج عن التأجيل رقم دور جديد للمريض، ويبقى مكانه '
                    'القديم محجوزًا فلا يتقدّم من خلفه.',
                    textDirection: TextDirection.rtl,
                    style: TextStyle(fontSize: 12, color: AppColors.navyBlue),
                  ),
                ],
              ),
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, false),
                child: const Text('تراجع'),
              ),
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, true),
                child: const Text('تأكيد التأجيل'),
              ),
            ],
          ),
        );
      },
    );
  }

  Future<void> _pickSourceDate() async {
    final now = DateTime.now();
    final selected = await showDatePicker(
      context: context,
      initialDate: controller.sourceDate.value,
      firstDate: now.subtract(const Duration(days: 60)),
      lastDate: now.add(const Duration(days: 365)),
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );
    if (selected != null) await controller.changeSourceDate(selected);
  }

  Future<void> _pickCustomTargetDate() async {
    final now = DateTime.now();
    final selected = await showDatePicker(
      context: context,
      initialDate: controller.targetDate.value ?? controller.sourceDate.value,
      firstDate: controller.sourceDate.value,
      lastDate: now.add(const Duration(days: 365)),
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );
    if (selected != null) await controller.selectTargetDate(selected);
  }

  // ===========================================================================
  // البناء
  // ===========================================================================

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: AppColors.lightGreen,
        body: SafeArea(
          bottom: false,
          child: Column(
            children: [
              _buildHeader(),
              Expanded(
                child: Obx(() {
                  if (controller.isSourceLoading.value &&
                      controller.sourceSession.value == null) {
                    return const Center(child: CircularProgressIndicator());
                  }
                  return RefreshIndicator(
                    onRefresh: controller.reload,
                    child: SingleChildScrollView(
                      physics: const AlwaysScrollableScrollPhysics(
                        parent: BouncingScrollPhysics(),
                      ),
                      padding: const EdgeInsets.fromLTRB(20, 22, 20, 30),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          _buildSourceDateField(),
                          const SizedBox(height: 6),
                          _buildSourceSummary(),
                          const SizedBox(height: 22),
                          _buildAffectedSection(),
                          const SizedBox(height: 22),
                          _buildTargetSection(),
                          const SizedBox(height: 22),
                          _buildTimeSection(),
                          const SizedBox(height: 16),
                          _buildHint(),
                          _buildSaveError(),
                          _buildSubmitButton(),
                        ],
                      ),
                    ),
                  );
                }),
              ),
            ],
          ),
        ),
      ),
    );
  }

  // ===========================================================================
  // Header
  // ===========================================================================

  Widget _buildHeader() {
    return Container(
      height: 85,
      width: double.infinity,
      decoration: const BoxDecoration(
        color: AppColors.navyBlue,
        borderRadius: BorderRadius.only(
          bottomLeft: Radius.circular(38),
          bottomRight: Radius.circular(38),
        ),
        boxShadow: [
          BoxShadow(
            color: Color(0x25000000),
            blurRadius: 5,
            offset: Offset(0, 2),
          ),
        ],
      ),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12),
        child: Row(
          children: [
            // بجانب العنوان مباشرة، كبقية شاشات التطبيق.
            IconButton(
              onPressed: () => Navigator.pop(context),
              icon: const Icon(
                Icons.arrow_back_rounded,
                color: AppColors.white,
                size: 26,
              ),
            ),
            const Expanded(
              child: Text(
                'تأجيل المواعيد',
                textDirection: TextDirection.rtl,
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 24,
                  fontWeight: FontWeight.w800,
                  color: AppColors.white,
                ),
              ),
            ),
            IconButton(
              onPressed: _openSettings,
              icon: const Icon(
                Icons.settings_outlined,
                color: AppColors.white,
                size: 26,
              ),
            ),
            IconButton(
              onPressed: () => showNotificationsSheet(context),
              icon: const Icon(
                Icons.notifications_none_rounded,
                color: AppColors.white,
                size: 26,
              ),
            ),
          ],
        ),
      ),
    );
  }

  // ===========================================================================
  // يوم المصدر
  // ===========================================================================

  Widget _buildSourceDateField() {
    return Obx(() {
      final date = controller.sourceDate.value;
      return InkWell(
        onTap: _pickSourceDate,
        borderRadius: BorderRadius.circular(14),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
          decoration: BoxDecoration(
            color: AppColors.white,
            borderRadius: BorderRadius.circular(14),
            boxShadow: const [
              BoxShadow(
                color: Color(0x22000000),
                blurRadius: 6,
                offset: Offset(0, 2),
              ),
            ],
          ),
          child: Row(
            children: [
              const Icon(
                Icons.event_rounded,
                color: AppColors.dark1Green,
                size: 20,
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  'مواعيد يوم ${ArabicDate.fullDate(date)}',
                  textDirection: TextDirection.rtl,
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 15,
                    fontWeight: FontWeight.w700,
                    color: AppColors.navyBlue,
                  ),
                ),
              ),
              const Icon(
                Icons.expand_more_rounded,
                color: AppColors.navyBlue,
                size: 20,
              ),
            ],
          ),
        ),
      );
    });
  }

  Widget _buildSourceSummary() {
    return Obx(() {
      final error = controller.sourceLoadError.value;
      final text = (error != null && error.isNotEmpty)
          ? error
          : '${controller.eligibleVisits.length} موعد متبقٍ';
      return Padding(
        padding: const EdgeInsetsDirectional.only(start: 4),
        child: Text(
          text,
          textDirection: TextDirection.rtl,
          style: const TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 12,
            color: AppColors.navyBlue,
          ),
        ),
      );
    });
  }

  // ===========================================================================
  // "المحدَّد للتأجيل" — القائمة القابلة للاختيار (قلب الشاشة)
  // ===========================================================================

  Widget _buildAffectedSection() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Obx(
          () => Row(
            children: [
              const Text(
                'المحدَّد للتأجيل',
                textDirection: TextDirection.rtl,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 16,
                  fontWeight: FontWeight.w700,
                  color: AppColors.navyBlue,
                ),
              ),
              const SizedBox(width: 8),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                decoration: BoxDecoration(
                  color: AppColors.dark1Green,
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Text(
                  '${controller.selectedIds.length}',
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 12,
                    fontWeight: FontWeight.w700,
                    color: AppColors.white,
                  ),
                ),
              ),
            ],
          ),
        ),
        const SizedBox(height: 10),
        Obx(() => _buildEligibleList()),
      ],
    );
  }

  Widget _buildEligibleList() {
    final eligible = controller.eligibleVisits;

    if (eligible.isEmpty) {
      return Container(
        width: double.infinity,
        padding: const EdgeInsets.symmetric(vertical: 30),
        decoration: BoxDecoration(
          color: AppColors.white,
          borderRadius: BorderRadius.circular(14),
        ),
        child: const Text(
          'لا مواعيد قابلة للتأجيل في هذا اليوم.',
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.center,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 13,
            color: AppColors.navyBlue,
          ),
        ),
      );
    }

    return Container(
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(14),
        boxShadow: const [
          BoxShadow(
            color: Color(0x18000000),
            blurRadius: 2,
            offset: Offset(0, 1),
          ),
        ],
      ),
      child: Column(
        children: [
          for (var i = 0; i < eligible.length; i++) ...[
            if (i > 0) const Divider(height: 1, color: Color(0xFFEDEDED)),
            _buildEligibleRow(eligible[i]),
          ],
        ],
      ),
    );
  }

  Widget _buildEligibleRow(QueueVisit visit) {
    return Obx(() {
      final checked = controller.selectedIds.contains(visit.id);
      final expected = visit.expectedTime;

      return InkWell(
        onTap: () => controller.toggleSelected(visit.id),
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          child: Row(
            children: [
              Checkbox(
                value: checked,
                activeColor: AppColors.dark1Green,
                onChanged: (_) => controller.toggleSelected(visit.id),
              ),
              Container(
                width: 30,
                height: 30,
                alignment: Alignment.center,
                margin: const EdgeInsets.symmetric(horizontal: 6),
                decoration: BoxDecoration(
                  color: visit.hasQueueNumber
                      ? AppColors.navyBlue
                      : AppColors.navyBlue.withValues(alpha: 0.35),
                  shape: BoxShape.circle,
                ),
                child: Text(
                  visit.displayNumber,
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 12,
                    fontWeight: FontWeight.w700,
                    color: AppColors.white,
                  ),
                ),
              ),
              Expanded(
                child: Text(
                  visit.displayName,
                  textDirection: TextDirection.rtl,
                  textAlign: TextAlign.right,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 14,
                    fontWeight: FontWeight.w700,
                    color: AppColors.navyBlue,
                  ),
                ),
              ),
              const SizedBox(width: 8),
              Text(
                expected == null ? '—' : WallClock.format(expected),
                style: const TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 13,
                  color: AppColors.dark1Green,
                ),
              ),
            ],
          ),
        ),
      );
    });
  }

  // ===========================================================================
  // اختيار اليوم الجديد — شبكة أولها يوم المصدر نفسه + تاريخ حرّ
  // ===========================================================================

  Widget _buildTargetSection() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const Text(
          'اختر اليوم الجديد',
          textDirection: TextDirection.rtl,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 16,
            fontWeight: FontWeight.w700,
            color: AppColors.navyBlue,
          ),
        ),
        const SizedBox(height: 10),
        Obx(
          () => DatePillGrid(
            options: controller.targetDateOptions,
            selectedIndex: _selectedTargetIndex(),
            onSelect: (index) => controller.selectTargetDate(
              controller.targetDateOptions[index],
            ),
          ),
        ),
        const SizedBox(height: 10),
        InkWell(
          onTap: _pickCustomTargetDate,
          borderRadius: BorderRadius.circular(12),
          child: Container(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
            decoration: BoxDecoration(
              color: AppColors.white,
              borderRadius: BorderRadius.circular(12),
              border: Border.all(color: const Color(0xFFD6E0E0)),
            ),
            child: Row(
              children: [
                const Icon(
                  Icons.event_rounded,
                  size: 18,
                  color: AppColors.dark1Green,
                ),
                const SizedBox(width: 8),
                const Text(
                  'أو تاريخ آخر',
                  textDirection: TextDirection.rtl,
                  style: TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 13,
                    fontWeight: FontWeight.w600,
                    color: AppColors.navyBlue,
                  ),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 10),
        Obx(() {
          final target = controller.targetDate.value;
          if (target == null) return const SizedBox.shrink();

          String info;
          if (controller.isSameDay) {
            info = 'نفس اليوم';
          } else if (controller.isTargetLoading.value) {
            info = 'جارٍ التحميل...';
          } else {
            final error = controller.targetLoadError.value;
            info = (error != null && error.isNotEmpty)
                ? error
                : (controller.targetSession.value != null
                      ? '${controller.targetSession.value!.startTime} — ${controller.targetSession.value!.endTime}'
                      : '');
          }

          return Text(
            info,
            textDirection: TextDirection.rtl,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 12,
              color: AppColors.navyBlue,
            ),
          );
        }),
      ],
    );
  }

  int? _selectedTargetIndex() {
    final target = controller.targetDate.value;
    if (target == null) return null;
    final index = controller.targetDateOptions.indexWhere((d) => d == target);
    return index == -1 ? null : index;
  }

  // ===========================================================================
  // إدخال الوقت — واحد من ثلاثة بحسب الحالة المشتقّة
  // ===========================================================================

  Widget _buildTimeSection() {
    return Obx(() {
      if (controller.targetDate.value == null) return const SizedBox.shrink();

      if (controller.isSameDay && !controller.isGroup) {
        return _buildSameDaySingleTime();
      }
      if (controller.isSameDay && controller.isGroup) {
        return _buildSameDayGroupTime();
      }
      if (controller.isDifferentDay) {
        return _buildDifferentDayTime();
      }
      return const SizedBox.shrink();
    });
  }

  Widget _buildSameDaySingleTime() {
    return _buildTimeField(
      label: 'الوقت الجديد',
      time: controller.sameDaySingleTime.value,
      onTap: () async {
        final selected = await showTimePicker(
          context: context,
          initialTime: controller.sameDaySingleTime.value ?? TimeOfDay.now(),
          builder: (context, child) =>
              Directionality(textDirection: TextDirection.rtl, child: child!),
        );
        if (selected != null) controller.setSameDaySingleTime(selected);
      },
    );
  }

  Widget _buildSameDayGroupTime() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _buildTimeField(
          label: 'الوقت الجديد لأول موعد محدَّد',
          time: controller.groupFirstTime.value,
          onTap: () async {
            final selected = await showTimePicker(
              context: context,
              initialTime: controller.groupFirstTime.value ?? TimeOfDay.now(),
              builder: (context, child) => Directionality(
                textDirection: TextDirection.rtl,
                child: child!,
              ),
            );
            if (selected != null) controller.setGroupFirstTime(selected);
          },
        ),
        Obx(() {
          final time = controller.groupFirstTime.value;
          if (time == null) return const SizedBox.shrink();
          final shift = controller.groupShiftMinutes;
          final text = (shift != null && shift > 0)
              ? 'سيتأخر كل موعد محدَّد $shift دقيقة.'
              : 'الوقت الجديد يجب أن يكون بعد الوقت المتوقع الحالي لأول موعد محدَّد.';
          return Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Text(
              text,
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 12,
                color: (shift != null && shift > 0)
                    ? AppColors.dark1Green
                    : const Color(0xFFD32F2F),
              ),
            ),
          );
        }),
      ],
    );
  }

  Widget _buildDifferentDayTime() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Obx(
              () => Switch(
                value: controller.differentDayTimeEnabled.value,
                activeThumbColor: AppColors.dark1Green,
                onChanged: controller.toggleDifferentDayTime,
              ),
            ),
            const Text(
              'حدّد وقتًا للموعد الجديد',
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 13,
                fontWeight: FontWeight.w700,
                color: AppColors.navyBlue,
              ),
            ),
          ],
        ),
        Obx(() {
          if (!controller.differentDayTimeEnabled.value) {
            return const Padding(
              padding: EdgeInsetsDirectional.only(start: 4),
              child: Text(
                'سيختار الخادم أقرب وقت متاح تلقائيًا.',
                textDirection: TextDirection.rtl,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 12,
                  color: AppColors.navyBlue,
                ),
              ),
            );
          }
          return _buildTimeField(
            label: 'الوقت الجديد',
            time: controller.differentDayTime.value,
            onTap: () async {
              final selected = await showTimePicker(
                context: context,
                initialTime:
                    controller.differentDayTime.value ?? TimeOfDay.now(),
                builder: (context, child) => Directionality(
                  textDirection: TextDirection.rtl,
                  child: child!,
                ),
              );
              if (selected != null) controller.setDifferentDayTime(selected);
            },
          );
        }),
      ],
    );
  }

  Widget _buildTimeField({
    required String label,
    required TimeOfDay? time,
    required VoidCallback onTap,
  }) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsetsDirectional.only(start: 4, bottom: 6),
          child: Text(
            label,
            textDirection: TextDirection.rtl,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 13,
              fontWeight: FontWeight.w700,
              color: AppColors.navyBlue,
            ),
          ),
        ),
        InkWell(
          onTap: onTap,
          borderRadius: BorderRadius.circular(12),
          child: Container(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
            decoration: BoxDecoration(
              color: AppColors.white,
              borderRadius: BorderRadius.circular(12),
              boxShadow: const [
                BoxShadow(
                  color: Color(0x22000000),
                  blurRadius: 6,
                  offset: Offset(0, 2),
                ),
              ],
            ),
            child: Row(
              children: [
                const Icon(
                  Icons.access_time_rounded,
                  size: 18,
                  color: AppColors.dark1Green,
                ),
                const SizedBox(width: 8),
                Text(
                  time == null ? 'اختر الوقت' : _formatClock(time, context),
                  textDirection: TextDirection.rtl,
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 14,
                    fontWeight: FontWeight.w600,
                    color: AppColors.navyBlue,
                  ),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }

  // ===========================================================================
  // التلميح + زر الإرسال
  // ===========================================================================

  Widget _buildHint() {
    return Obx(() {
      final blocker = controller.blockerMessage;
      if (blocker == null) return const SizedBox.shrink();
      return Padding(
        padding: const EdgeInsets.only(bottom: 10),
        child: Text(
          blocker,
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.center,
          style: const TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 12,
            color: AppColors.navyBlue,
          ),
        ),
      );
    });
  }

  Widget _buildSaveError() {
    return Obx(() {
      final message = controller.saveError.value;
      if (message == null || message.isEmpty) return const SizedBox.shrink();
      return Padding(
        padding: const EdgeInsets.only(bottom: 12),
        child: Text(
          message,
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.center,
          style: const TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 13,
            fontWeight: FontWeight.w700,
            color: Color(0xFFD32F2F),
          ),
        ),
      );
    });
  }

  Widget _buildSubmitButton() {
    return SizedBox(
      width: double.infinity,
      height: 57,
      child: Obx(() {
        final busy = controller.isSaving.value;
        final blocked = controller.blockerMessage != null;
        return GradientButton(
          onPressed: (busy || blocked) ? null : _handleSubmit,
          dimWhenDisabled: true,
          child: busy
              ? const SizedBox(
                  width: 22,
                  height: 22,
                  child: CircularProgressIndicator(
                    strokeWidth: 2.4,
                    valueColor: AlwaysStoppedAnimation<Color>(Colors.white),
                  ),
                )
              : Text(
                  controller.submitLabel,
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 17,
                    fontWeight: FontWeight.w700,
                    color: AppColors.white,
                  ),
                ),
        );
      }),
    );
  }
}
