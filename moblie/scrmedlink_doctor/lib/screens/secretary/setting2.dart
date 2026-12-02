import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';

import '../../controllers/weekly_schedule_controller.dart';
import '../../core/constants/app_colors.dart';
import '../../widgets/gradient_button.dart';
import 'home_screen.dart';

class WeeklyScheduleScreen extends StatefulWidget {
  const WeeklyScheduleScreen({super.key});

  @override
  State<WeeklyScheduleScreen> createState() => _WeeklyScheduleScreenState();
}

class _WeeklyScheduleScreenState extends State<WeeklyScheduleScreen> {
  /// يُحمَّل الجدول الحقيقي عند كل فتح للشاشة. بدونه تبدأ الأيام كلها
  /// معطَّلة، فتفعيل يوم له قالب على الخادم يُرسَل كإنشاء جديد ويرفضه
  /// الخادم بـ422 لتعارض الفترات (§6.2).
  @override
  void initState() {
    super.initState();
    controller.load();
  }

  // الكحلي نفسه المستخدَم في ترويسات بقية شاشات التطبيق (الرئيسية/جدول
  // المواعيد/إضافة مريض) — كان لونًا مختلفًا هنا فقط قبل هذا التعديل.
  static const Color primary = AppColors.navyBlue;
  static const Color background = Color(0xFFEFFFFF);
  static const Color fieldBackground = Color(0xFFE4F4F5);
  static const Color borderColor = Color(0xFFE4E4E4);
  static const Color errorColor = Color(0xFFD32F2F);

  WeeklyScheduleController get controller =>
      Get.find<WeeklyScheduleController>();

  String _formatTime(TimeOfDay time) {
    final period = time.period == DayPeriod.am ? 'ص' : 'م';
    final hour = time.hourOfPeriod == 0 ? 12 : time.hourOfPeriod;
    final minute = time.minute.toString().padLeft(2, '0');
    return '$period ${hour.toString().padLeft(2, '0')}:$minute';
  }

  Future<void> _selectTime(
    BuildContext context, {
    required int dayIndex,
    required bool from,
  }) async {
    final range = controller.days[dayIndex].range;
    final initial = from ? range.from : range.to;

    final selected = await showTimePicker(
      context: context,
      initialTime: initial,
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );

    if (selected == null) return;

    controller.setTime(dayIndex: dayIndex, isFrom: from, time: selected);
  }

  /// تُصفَّح كل نتيجة فتح/إغلاق/حفظ يوم كتنبيهات عابرة — نجاح، ثم أثر
  /// الجلسات القادمة إن وُجد (مطابقةً لتسلسل التنبيهين في لوحة الويب).
  void _showResult(DayActionResult? result) {
    if (result == null || !mounted) return;
    final messenger = ScaffoldMessenger.of(context);

    if (!result.isSuccess) {
      messenger.showSnackBar(SnackBar(content: Text(result.errorMessage!)));
      return;
    }
    if (result.successMessage != null) {
      messenger.showSnackBar(SnackBar(content: Text(result.successMessage!)));
    }
    final cascade = result.cascade;
    if (cascade != null && cascade.appointmentsAffected > 0) {
      messenger.showSnackBar(
        SnackBar(
          content: Text(
            '${cascade.appointmentsAffected} موعد تأثر في '
            '${cascade.sessionsAffected} جلسة قادمة.',
          ),
        ),
      );
    }
  }

  /// إغلاق يوم يتطلب تأكيدًا صريحًا (حذف قالبه)، مطابقةً لحوار لوحة الويب
  /// حرفيًا. المفتاح يرتد لموضعه تلقائيًا عند الرفض لأن حالته مُشتقة من
  /// `day.isEnabled` ولم تتغيّر بعد.
  Future<bool> _confirmCloseDay(BuildContext context, String dayName) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => Directionality(
        textDirection: TextDirection.rtl,
        child: AlertDialog(
          title: Text('إغلاق يوم $dayName'),
          content: const Text(
            'لن تُقبل حجوزات جديدة في هذا اليوم. الأيام المولّدة سابقًا '
            'وحجوزاتها لا تتأثر.',
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: const Text('تراجع'),
            ),
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: const Text(
                'إغلاق اليوم',
                style: TextStyle(color: Color(0xFFD32F2F)),
              ),
            ),
          ],
        ),
      ),
    );
    return confirmed ?? false;
  }

  Future<void> _handleToggle(int dayIndex, bool value) async {
    final day = controller.days[dayIndex];
    if (value) {
      _showResult(await controller.openDay(dayIndex));
      return;
    }
    if (!await _confirmCloseDay(context, day.name)) return;
    _showResult(await controller.closeDay(dayIndex));
  }

  Future<void> _handleSaveDay(int dayIndex) async {
    _showResult(await controller.saveDay(dayIndex));
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: background,
        body: SafeArea(
          top: false,
          child: Column(
            children: [
              _buildHeader(context),
              Expanded(
                child: Obx(() {
                  if (controller.isLoading.value) {
                    return const Center(child: CircularProgressIndicator());
                  }
                  final loadError = controller.loadError.value;
                  if (loadError != null && loadError.isNotEmpty) {
                    return _buildLoadErrorState(loadError);
                  }
                  return RefreshIndicator(
                    onRefresh: controller.load,
                    child: SingleChildScrollView(
                      physics: const AlwaysScrollableScrollPhysics(
                        parent: BouncingScrollPhysics(),
                      ),
                      padding: const EdgeInsets.fromLTRB(20, 24, 20, 30),
                      child: Column(
                        children: [
                          _buildSteps(),
                          const SizedBox(height: 22),
                          ...List.generate(controller.days.length, (index) {
                            return Padding(
                              padding: const EdgeInsets.only(bottom: 16),
                              child: _buildDayCard(context, index),
                            );
                          }),
                          const SizedBox(height: 8),
                          _buildFinishButton(context),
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

  Widget _buildHeader(BuildContext context) {
    return Container(
      width: double.infinity,
      height: 86,
      decoration: const BoxDecoration(
        color: primary,
        borderRadius: BorderRadius.only(
          bottomLeft: Radius.circular(42),
          bottomRight: Radius.circular(42),
        ),
      ),
      child: Padding(
        // نفس بنية هيدر setting1 (Row + Spacer)، بدل Stack، حتى يبقى شكل
        // العنوانين متناسقًا بين الشاشتين.
        padding: const EdgeInsets.symmetric(horizontal: 8),
        child: Row(
          children: [
            // بجانب العنوان مباشرة، كبقية شاشات التطبيق.
            IconButton(
              onPressed: () => Navigator.pop(context),
              icon: const Icon(
                Icons.arrow_back_rounded,
                color: Colors.white,
                size: 28,
              ),
            ),
            const SizedBox(width: 6),
            const Text(
              'الإعدادات العامة',
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 28,
                fontWeight: FontWeight.w800,
                color: Colors.white,
                height: 1.1,
              ),
            ),
            const Spacer(),
          ],
        ),
      ),
    );
  }

  Widget _buildSteps() {
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 26),
      child: Row(
        children: [
          Expanded(
            child: _buildStep(number: '1', title: 'الإعدادات'),
          ),
          Container(
            width: 62,
            height: 3,
            decoration: BoxDecoration(
              color: primary,
              borderRadius: BorderRadius.circular(30),
            ),
          ),
          Expanded(
            child: _buildStep(
              number: '2',
              title: 'الجدول الأسبوعي',
              isCurrent: true,
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildStep({
    required String number,
    required String title,
    bool isCurrent = false,
  }) {
    return Column(
      children: [
        Container(
          width: 42,
          height: 42,
          alignment: Alignment.center,
          decoration: const BoxDecoration(
            color: primary,
            shape: BoxShape.circle,
          ),
          child: Text(
            number,
            textDirection: TextDirection.rtl,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 17,
              fontWeight: FontWeight.w700,
              color: Colors.white,
            ),
          ),
        ),
        const SizedBox(height: 7),
        Text(
          title,
          textDirection: TextDirection.rtl,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 31 / 2,
            fontWeight: isCurrent ? FontWeight.w600 : FontWeight.w500,
            color: primary,
          ),
        ),
      ],
    );
  }

  Widget _buildDayCard(BuildContext context, int dayIndex) {
    final day = controller.days[dayIndex];

    return Container(
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: borderColor),
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(
        children: [
          Container(
            height: 48,
            color: const Color(0xFFF4F4F4),
            padding: const EdgeInsets.symmetric(horizontal: 16),
            child: Row(
              children: [
                Text(
                  day.name,
                  textDirection: TextDirection.rtl,
                  textAlign: TextAlign.right,
                  style: TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 17,
                    fontWeight: FontWeight.w600,
                    color: day.isEnabled
                        ? const Color(0xFF111111)
                        : AppColors.navyHint,
                  ),
                ),
                const Spacer(),
                if (day.isSaving)
                  const Padding(
                    padding: EdgeInsets.symmetric(horizontal: 8),
                    child: SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(strokeWidth: 2.2),
                    ),
                  ),
                Switch(
                  value: day.isEnabled,
                  onChanged: day.isSaving
                      ? null
                      : (value) => _handleToggle(dayIndex, value),
                  thumbColor: const WidgetStatePropertyAll(Colors.white),
                  activeTrackColor: const Color(0xFF14788B),
                  inactiveThumbColor: const Color(0xFFE6EAEA),
                  inactiveTrackColor: const Color(0xFFBEC9CF),
                ),
              ],
            ),
          ),
          if (day.isEnabled) ...[
            const Divider(height: 1, color: borderColor),
            Padding(
              padding: const EdgeInsets.fromLTRB(14, 12, 14, 14),
              child: Column(
                children: [
                  Row(
                    children: const [
                      Expanded(
                        child: Text(
                          'من الساعة',
                          textDirection: TextDirection.rtl,
                          textAlign: TextAlign.right,
                          style: TextStyle(
                            fontFamily: 'Tajawal',
                            fontSize: 16,
                            color: AppColors.navyBlue,
                          ),
                        ),
                      ),
                      SizedBox(width: 14),
                      Expanded(
                        child: Text(
                          'إلى الساعة',
                          textDirection: TextDirection.rtl,
                          textAlign: TextAlign.right,
                          style: TextStyle(
                            fontFamily: 'Tajawal',
                            fontSize: 16,
                            color: AppColors.navyBlue,
                          ),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 8),
                  Row(
                    children: [
                      Expanded(
                        child: _buildTimePill(
                          value: _formatTime(day.range.from),
                          onTap: () => _selectTime(
                            context,
                            dayIndex: dayIndex,
                            from: true,
                          ),
                        ),
                      ),
                      const SizedBox(width: 14),
                      Expanded(
                        child: _buildTimePill(
                          value: _formatTime(day.range.to),
                          onTap: () => _selectTime(
                            context,
                            dayIndex: dayIndex,
                            from: false,
                          ),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Expanded(
                        child: _buildPatientsField(
                          label: 'عدد المرضى الكلي',
                          controller: day.totalPatientsController,
                          errorText: day.totalPatientsError,
                          // معطّل ومُشتق تلقائيًا من "عدد المرضى المسبق" ما
                          // دامت "الإعدادات اليومية" (setting1) معطّلة.
                          readOnly: !controller.isDailySettingsEnabled.value,
                          onChanged: (_) =>
                              controller.clearPatientsErrors(dayIndex),
                        ),
                      ),
                      const SizedBox(width: 14),
                      Expanded(
                        child: _buildPatientsField(
                          label: 'عدد المرضى المسبق',
                          controller: day.advancePatientsController,
                          errorText: day.advancePatientsError,
                          onChanged: (_) =>
                              controller.onAdvancePatientsChanged(dayIndex),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          day.isDirty ? 'تغييرات غير محفوظة' : '',
                          textDirection: TextDirection.rtl,
                          style: const TextStyle(
                            fontFamily: 'Tajawal',
                            fontSize: 12,
                            color: AppColors.navyBlue,
                          ),
                        ),
                      ),
                      SizedBox(
                        height: 40,
                        child: GradientButton(
                          borderRadius: 12,
                          dimWhenDisabled: true,
                          onPressed: (day.isDirty && !day.isSaving)
                              ? () => _handleSaveDay(dayIndex)
                              : null,
                          child: Padding(
                            padding: const EdgeInsets.symmetric(horizontal: 18),
                            child: day.isSaving
                                ? const SizedBox(
                                    width: 18,
                                    height: 18,
                                    child: CircularProgressIndicator(
                                      strokeWidth: 2.2,
                                      valueColor: AlwaysStoppedAnimation<Color>(
                                        Colors.white,
                                      ),
                                    ),
                                  )
                                : const Text(
                                    'حفظ اليوم',
                                    style: TextStyle(
                                      fontFamily: 'Tajawal',
                                      fontSize: 14,
                                      fontWeight: FontWeight.w700,
                                      color: Colors.white,
                                    ),
                                  ),
                          ),
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }

  Widget _buildTimePill({required String value, required VoidCallback onTap}) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(12),
      child: Container(
        height: 42,
        padding: const EdgeInsets.symmetric(horizontal: 10),
        decoration: BoxDecoration(
          color: fieldBackground,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: const Color(0xFFBFDDE0)),
        ),
        child: Row(
          children: [
            Text(
              value,
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.right,
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 15,
                fontWeight: FontWeight.w500,
                color: Color(0xFF073B4C),
              ),
            ),
            const Spacer(),
            const Icon(
              Icons.access_time_rounded,
              color: Color(0xFF14788B),
              size: 18,
            ),
          ],
        ),
      ),
    );
  }

  /// "عدد المرضى الكلي/المسبق" — رقم يُدخله المستخدم يدويًا لكل يوم مفعّل،
  /// يُتحقَّق منه عند حفظ ذلك اليوم (راجع WeeklyScheduleController.saveDay).
  /// ارتفاع ثابت وسطر واحد للعنوان (بلا التفاف) حتى يتساوى الإطاران دائمًا
  /// بغضّ النظر عن طول النص ("عدد المرضى الكلي" أقصر من "عدد المرضى المسبق").
  Widget _buildPatientsField({
    required String label,
    required TextEditingController controller,
    required String? errorText,
    required ValueChanged<String> onChanged,
    bool readOnly = false,
  }) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Container(
          height: 68,
          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 8),
          decoration: BoxDecoration(
            color: readOnly ? const Color(0xFFEDEDED) : fieldBackground,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(
              color: readOnly ? borderColor : const Color(0xFFBFDDE0),
            ),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Center(
                child: Row(
                  textDirection: TextDirection.ltr,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Icon(
                      Icons.people_alt_rounded,
                      size: 15,
                      color: readOnly ? AppColors.navyHint : primary,
                    ),
                    const SizedBox(width: 4),
                    Flexible(
                      child: Text(
                        label,
                        textDirection: TextDirection.rtl,
                        textAlign: TextAlign.right,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 11,
                          fontWeight: FontWeight.w500,
                          color: readOnly
                              ? AppColors.navyHint
                              : const Color(0xFF073B4C),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 2),
              TextField(
                controller: controller,
                readOnly: readOnly,
                keyboardType: TextInputType.number,
                textDirection: TextDirection.rtl,
                textAlign: TextAlign.center,
                inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                onChanged: onChanged,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 15,
                  fontWeight: FontWeight.w700,
                  color: readOnly
                      ? AppColors.navyHint
                      : const Color(0xFF073B4C),
                ),
                decoration: const InputDecoration(
                  isDense: true,
                  border: InputBorder.none,
                  contentPadding: EdgeInsets.zero,
                  hintText: '٠',
                  hintTextDirection: TextDirection.rtl,
                ),
              ),
            ],
          ),
        ),
        if (errorText != null && errorText.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: 4, start: 4),
            child: Text(
              errorText,
              textAlign: TextAlign.right,
              style: const TextStyle(
                color: errorColor,
                fontSize: 11,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
      ],
    );
  }

  Widget _buildLoadErrorState(String message) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(
              message,
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.center,
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 14,
                color: errorColor,
              ),
            ),
            const SizedBox(height: 16),
            GradientButton(
              onPressed: controller.load,
              child: const Text(
                'إعادة المحاولة',
                style: TextStyle(color: Colors.white),
              ),
            ),
          ],
        ),
      ),
    );
  }

  /// كل يوم يحفظ نفسه بزرّه الخاص الآن (§6.2) — هذا الزر تنقّل بحت لإنهاء
  /// معالج الإعداد الأولي والوصول للرئيسية، بلا أي نداء شبكة مرتبط به
  /// (مطابقةً لزر "إنهاء" في لوحة الويب: `edit.blade.php`).
  Widget _buildFinishButton(BuildContext context) {
    return SizedBox(
      width: double.infinity,
      height: 57,
      child: GradientButton(
        onPressed: () {
          Navigator.of(context).pushAndRemoveUntil(
            MaterialPageRoute(builder: (context) => const HomeScreen()),
            (route) => false,
          );
        },
        child: const Text(
          'إنهاء',
          textDirection: TextDirection.rtl,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 29 / 2,
            fontWeight: FontWeight.w700,
            color: Colors.white,
          ),
        ),
      ),
    );
  }
}
