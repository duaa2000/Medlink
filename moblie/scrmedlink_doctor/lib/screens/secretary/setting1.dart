import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';

import '../../controllers/general_settings_controller.dart';
import '../../controllers/home_controller.dart';
import '../../controllers/weekly_schedule_controller.dart';
import '../../core/constants/app_colors.dart';
import '../../widgets/gradient_button.dart';
import '../../widgets/toggle_section_card.dart';
import 'login_screen.dart';
import 'setting2.dart';

class GeneralSettingsScreen extends StatefulWidget {
  const GeneralSettingsScreen({super.key});

  @override
  State<GeneralSettingsScreen> createState() => _GeneralSettingsScreenState();
}

class _GeneralSettingsScreenState extends State<GeneralSettingsScreen> {
  // الكحلي نفسه المستخدَم في ترويسات بقية شاشات التطبيق (الرئيسية/جدول
  // المواعيد/إضافة مريض) — كان لونًا مختلفًا هنا فقط قبل هذا التعديل.
  static const Color primary = AppColors.navyBlue;
  static const Color background = Color(0xFFEFFFFF);
  static const Color fieldBackground = Color(0xFFE4F4F5);
  static const Color textColor = Color(0xFF073B4C);
  static const Color secondaryText = AppColors.navyBlue;
  static const Color errorColor = Color(0xFFD32F2F);

  final GeneralSettingsController controller = Get.put(
    GeneralSettingsController(),
  );

  @override
  void initState() {
    super.initState();
    controller.load();
  }

  @override
  void dispose() {
    Get.delete<GeneralSettingsController>();
    super.dispose();
  }

  Future<void> selectTime({required bool isFrom}) async {
    final selected = await showTimePicker(
      context: context,
      initialTime: controller.fromTime.value,
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );

    if (selected != null) controller.setFromTime(selected);
  }

  /// الإلغاء يتطلب سببًا نصيًا يرسله الخادم كحقل مطلوب — نُقلت هنا من
  /// الرئيسية لتكون كل إجراءات الحساب مجتمعة في شاشة الإعدادات.
  Future<void> _confirmLogout() async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) {
        return Directionality(
          textDirection: TextDirection.rtl,
          child: AlertDialog(
            title: const Text('تسجيل الخروج'),
            content: const Text(
              'سيتم إنهاء الجلسة والعودة لشاشة تسجيل الدخول.',
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, false),
                child: const Text('تراجع'),
              ),
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, true),
                child: const Text(
                  'تسجيل الخروج',
                  style: TextStyle(color: Color(0xFFD32F2F)),
                ),
              ),
            ],
          ),
        );
      },
    );

    if (confirmed != true || !mounted) return;

    final navigator = Navigator.of(context);
    await Get.find<HomeController>().logout();

    // إزالة كل الشاشات السابقة: العودة للخلف بعد الخروج يجب ألا تُظهر
    // طابور الجلسة المنتهية.
    navigator.pushAndRemoveUntil(
      MaterialPageRoute(builder: (context) => const LoginScreen()),
      (route) => false,
    );
  }

  Future<void> _handleContinuePressed() async {
    final saved = await controller.save();
    if (!saved || !mounted) return;

    // تمرير حالة مفتاح "الإعدادات اليومية" لشاشة الجدول الأسبوعي — تتحكم
    // بإمكانية تعديل "عدد المرضى الكلي" هناك يدويًا (راجع
    // WeeklyScheduleController.isDailySettingsEnabled).
    Get.find<WeeklyScheduleController>().setDailySettingsEnabled(
      controller.isDailySettingsEnabled.value,
    );

    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const WeeklyScheduleScreen()),
    );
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
              _buildHeader(),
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
                      padding: const EdgeInsets.fromLTRB(23, 26, 23, 30),
                      child: Column(
                        children: [
                          _buildSteps(),
                          const SizedBox(height: 28),
                          _buildDailySettings(),
                          const SizedBox(height: 20),
                          _buildDefaultsCard(),
                          const SizedBox(height: 20),
                          _buildSaveError(),
                          _buildContinueButton(),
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

  Widget _buildHeader() {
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
        padding: const EdgeInsets.symmetric(horizontal: 24),
        child: Row(
          children: [
            const Text(
              'الإعدادات العامة',
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 28,
                fontWeight: FontWeight.w800,
                color: Colors.white,
                height: 1.1,
              ),
            ),
            const Spacer(),
            IconButton(
              onPressed: _confirmLogout,
              padding: EdgeInsets.zero,
              constraints: const BoxConstraints(minWidth: 40, minHeight: 40),
              tooltip: 'تسجيل الخروج',
              icon: const Icon(
                Icons.logout_rounded,
                color: Colors.white,
                size: 25,
              ),
            ),
            const Icon(
              Icons.notifications_none_rounded,
              color: Colors.white,
              size: 27,
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildSteps() {
    return Row(
      children: [
        Expanded(
          child: _buildStep(number: '1', title: 'الإعدادات', active: true),
        ),
        SizedBox(
          width: 62,
          child: Container(height: 1, color: const Color(0xFFE3E3E3)),
        ),
        Expanded(
          child: _buildStep(
            number: '2',
            title: 'الجدول الأسبوعي',
            active: false,
          ),
        ),
      ],
    );
  }

  Widget _buildStep({
    required String number,
    required String title,
    required bool active,
  }) {
    return Column(
      children: [
        Container(
          width: 40,
          height: 40,
          alignment: Alignment.center,
          decoration: BoxDecoration(
            color: active ? primary : Colors.white,
            shape: BoxShape.circle,
            border: active ? null : Border.all(color: const Color(0xFFE9E9E9)),
          ),
          child: Text(
            number,
            style: TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 16,
              fontWeight: FontWeight.w700,
              color: active ? Colors.white : AppColors.navyHint,
            ),
          ),
        ),
        const SizedBox(height: 8),
        Text(
          title,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 15,
            fontWeight: active ? FontWeight.w500 : FontWeight.w400,
            color: active ? primary : AppColors.navyHint,
          ),
        ),
      ],
    );
  }

  /// الحقول الافتراضية الثلاثة (تعليمات/كلفة المعاينة/مدة الموعد) — كل
  /// حقل بطاقة منفصلة بخلفية فاتحة حسب التصميم الجديد (لم تعد داخل بطاقة
  /// بيضاء واحدة بحدود مشتركة).
  Widget _buildDefaultsCard() {
    return Column(
      children: [
        _buildInstructionsField(),
        const SizedBox(height: 18),
        _buildExaminationCostField(),
        const SizedBox(height: 18),
        _buildDurationField(),
        const SizedBox(height: 18),
        _buildAdvanceDaysField(),
      ],
    );
  }

  /// `advance_booking_window_days` — كم يومًا مقدمًا يُسمح للمريض بالحجز
  /// (1-180 على الخادم). الأيام المعطَّلة لا تُحتسب ضمن هذا العدد.
  Widget _buildAdvanceDaysField() {
    return Obx(
      () => _buildLabeledField(
        label: 'مدة الحجز المسبق (بالأيام)',
        errorText: controller.advanceDaysError.value,
        child: TextField(
          controller: controller.advanceDaysController,
          keyboardType: TextInputType.number,
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.right,
          inputFormatters: [
            FilteringTextInputFormatter.digitsOnly,
            LengthLimitingTextInputFormatter(3),
          ],
          style: const TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 16,
            fontWeight: FontWeight.w600,
            color: textColor,
          ),
          decoration: const InputDecoration(
            border: InputBorder.none,
            isDense: true,
            hintText: '7',
            contentPadding: EdgeInsets.symmetric(vertical: 12),
          ),
        ),
      ),
    );
  }

  /// غلاف موحّد بنفس شكل بطاقات الحقول القائمة (خلفية فاتحة + عنوان فوقه).
  Widget _buildLabeledField({
    required String label,
    required Widget child,
    String? errorText,
  }) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Align(
          alignment: Alignment.centerRight,
          child: Text(
            label,
            textDirection: TextDirection.rtl,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 14,
              fontWeight: FontWeight.w700,
              color: secondaryText,
            ),
          ),
        ),
        const SizedBox(height: 8),
        Container(
          padding: const EdgeInsets.symmetric(horizontal: 14),
          decoration: BoxDecoration(
            color: Colors.white,
            borderRadius: BorderRadius.circular(14),
          ),
          child: child,
        ),
        if (errorText != null && errorText.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: 6, start: 4),
            child: Text(
              errorText,
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.right,
              style: const TextStyle(
                color: errorColor,
                fontSize: 12,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
      ],
    );
  }

  /// "إعدادات المواعيد اليومية" — قسم بمفتاح تفعيل/تعطيل حسب التصميم
  /// الجديد (نفس مكوّن [ToggleSectionCard] المستخدَم في شاشة إضافة مريض).
  /// المحتوى (فترة قبول المواعيد) يظهر فقط عند التفعيل.
  Widget _buildDailySettings() {
    return Obx(
      () => ToggleSectionCard(
        title: 'إعدادات المواعيد اليومية',
        enabled: controller.isDailySettingsEnabled.value,
        onToggle: controller.toggleDailySettings,
        child: Column(
          children: [
            const Align(
              alignment: Alignment.centerRight,
              child: Text(
                'اختيار فترة قبول المواعيد',
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 14,
                  fontWeight: FontWeight.w700,
                  color: secondaryText,
                ),
              ),
            ),
            const SizedBox(height: 12),
            Obx(
              () => _buildTimeField(
                label: 'يُفتح الحجز الساعة',
                value: controller.formatTime(controller.fromTime.value),
                icon: Icons.access_time_rounded,
                onTap: () => selectTime(isFrom: true),
              ),
            ),
            const SizedBox(height: 14),
            // لا حقل لوقت الإغلاق: الخادم يغلق النافذة تلقائيًا، فعرض تحكّم
            // فيه يوهم الموظفة بسلطة لا تملكها. نفس ما فعلته لوحة الويب:
            // استبدلت الحقل بهذه الملاحظة حرفيًا.
            _buildClosingNote(),
            const SizedBox(height: 16),
            _buildOpensDaySelector(),
          ],
        ),
      ),
    );
  }

  Widget _buildClosingNote() {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: fieldBackground,
        borderRadius: BorderRadius.circular(12),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.info_outline_rounded, size: 18, color: primary),
          const SizedBox(width: 8),
          const Expanded(
            child: Text(
              'يتوقف قبول الحجوزات اليومية تلقائياً عند أول ما يحدث من '
              'الثلاثة: بلوغ منتصف مدة الجلسة المحددة، أو اكتمال عدد '
              'الحجوزات المتاحة لليوم، أو إيقافك اليدوي للاستقبال.',
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 12,
                height: 1.6,
                color: secondaryText,
              ),
            ),
          ),
        ],
      ),
    );
  }

  /// `daily_booking_opens_days_before` — الخادم يقبل 0 أو 1 حصرًا، فالخياران
  /// هنا ليسا تبسيطًا للواجهة بل كامل ما يقبله العقد (STAFF_API_DOCS §5.1).
  Widget _buildOpensDaySelector() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const Align(
          alignment: Alignment.centerRight,
          child: Text(
            'يبدأ قبول المواعيد في',
            textAlign: TextAlign.right,
            style: TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 14,
              fontWeight: FontWeight.w700,
              color: secondaryText,
            ),
          ),
        ),
        const SizedBox(height: 10),
        Obx(
          () => Row(
            children: [
              Expanded(
                child: _buildDayChoice(
                  label: 'صباح اليوم نفسه',
                  selected: controller.opensDaysBefore.value == 0,
                  onTap: () => controller.setOpensDaysBefore(0),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: _buildDayChoice(
                  label: 'مساء اليوم السابق',
                  selected: controller.opensDaysBefore.value == 1,
                  onTap: () => controller.setOpensDaysBefore(1),
                ),
              ),
            ],
          ),
        ),
      ],
    );
  }

  Widget _buildDayChoice({
    required String label,
    required bool selected,
    required VoidCallback onTap,
  }) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(12),
      child: Container(
        height: 46,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: selected ? primary : fieldBackground,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(color: selected ? primary : fieldBackground),
        ),
        child: Text(
          label,
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.center,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 13,
            fontWeight: FontWeight.w700,
            color: selected ? Colors.white : primary,
          ),
        ),
      ),
    );
  }

  Widget _buildTimeField({
    required String label,
    required String value,
    required IconData icon,
    required VoidCallback onTap,
  }) {
    return Column(
      // `end` تحت اتجاه RTL يعني اليسار، لا اليمين — القيمة الصحيحة هنا
      // `start` (يمين تحت RTL) لمحاذاة النص الصحيحة.
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 5),
          child: Text(
            label,
            textAlign: TextAlign.right,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 14,
              fontWeight: FontWeight.w400,
              color: secondaryText,
            ),
          ),
        ),
        const SizedBox(height: 7),
        InkWell(
          borderRadius: BorderRadius.circular(12),
          onTap: onTap,
          child: Container(
            height: 42,
            padding: const EdgeInsets.symmetric(horizontal: 12),
            decoration: BoxDecoration(
              color: fieldBackground,
              borderRadius: BorderRadius.circular(12),
            ),
            child: Row(
              textDirection: TextDirection.ltr,
              children: [
                Icon(icon, size: 19, color: primary),
                const Spacer(),
                Text(
                  value,
                  textAlign: TextAlign.right,
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 15,
                    fontWeight: FontWeight.w500,
                    color: textColor,
                  ),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }

  Widget _buildDurationField() {
    return Obx(
      () => Container(
        height: 75,
        padding: const EdgeInsets.symmetric(horizontal: 18),
        decoration: BoxDecoration(
          color: Colors.white,
          borderRadius: BorderRadius.circular(14),
          boxShadow: const [
            BoxShadow(
              color: Color(0x22000000),
              blurRadius: 1,
              offset: Offset(0, 1),
            ),
          ],
        ),
        child: Row(
          textDirection: TextDirection.ltr,
          children: [
            const Icon(
              Icons.access_time_rounded,
              color: Colors.black,
              size: 24,
            ),
            const SizedBox(width: 15),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  const Text(
                    'مدة الموعد الافتراضية',
                    style: TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 16,
                      fontWeight: FontWeight.w500,
                      color: textColor,
                    ),
                  ),
                  const SizedBox(height: 2),
                  Align(
                    alignment: Alignment.centerRight,
                    child: DropdownButtonHideUnderline(
                      child: DropdownButton<int>(
                        value: controller.appointmentDuration.value,
                        isDense: true,
                        isExpanded: true,
                        alignment: Alignment.centerRight,
                        icon: const Icon(
                          Icons.keyboard_arrow_down_rounded,
                          color: primary,
                        ),
                        style: const TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 14,
                          color: textColor,
                        ),
                        // من 10 دقائق إلى ساعة كاملة (60 دقيقة)، بفارق 5
                        // دقائق بين كل قيمة والتي تليها.
                        items: GeneralSettingsController
                            .appointmentDurationOptions
                            .map(
                              (minutes) => DropdownMenuItem(
                                value: minutes,
                                child: Align(
                                  alignment: Alignment.centerRight,
                                  child: Text(
                                    '$minutes دقيقة',
                                    textAlign: TextAlign.right,
                                  ),
                                ),
                              ),
                            )
                            .toList(),
                        onChanged: (value) {
                          if (value == null) return;
                          controller.setAppointmentDuration(value);
                        },
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildInstructionsField() {
    return Container(
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 14),
      decoration: BoxDecoration(
        color: fieldBackground,
        borderRadius: BorderRadius.circular(14),
        boxShadow: const [
          BoxShadow(
            color: Color(0x22000000),
            blurRadius: 1,
            offset: Offset(0, 1),
          ),
        ],
      ),
      child: Column(
        // `end` تحت اتجاه RTL يعني اليسار، لا اليمين.
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: [
          Row(
            mainAxisSize: MainAxisSize.min,
            textDirection: TextDirection.ltr,
            children: [
              const Icon(Icons.people_alt_rounded, color: primary, size: 23),
              const SizedBox(width: 10),
              const Text(
                'تعليمات للمرضى',
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 16,
                  fontWeight: FontWeight.w500,
                  color: textColor,
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          // اختياري بالكامل — الطبيب غير مُلزَم بتعبئته (خلافًا لبقية
          // إعدادات هذه الشاشة).
          TextField(
            controller: controller.instructionsController,
            minLines: 3,
            maxLines: 4,
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.right,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 14,
              color: textColor,
            ),
            decoration: const InputDecoration(
              border: InputBorder.none,
              hintText:
                  'أدخل أي ملاحظات أو تعليمات تود أن تظهر\nللمريض عند الحجز... (اختياري)',
              hintTextDirection: TextDirection.rtl,
              hintStyle: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 13,
                height: 1.8,
                color: AppColors.navyHint,
              ),
              contentPadding: EdgeInsets.zero,
              isDense: true,
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildExaminationCostField() {
    return Obx(() {
      final errorText = controller.examinationCostError.value;
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Container(
            height: 75,
            padding: const EdgeInsets.symmetric(horizontal: 17),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(14),
              boxShadow: const [
                BoxShadow(
                  color: Color(0x22000000),
                  blurRadius: 1,
                  offset: Offset(0, 1),
                ),
              ],
            ),
            child: Row(
              textDirection: TextDirection.ltr,
              children: [
                const Icon(
                  Icons.account_balance_wallet_outlined,
                  size: 25,
                  color: primary,
                ),
                const Spacer(),
                Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    const Text(
                      'كلفة المعاينة',
                      textAlign: TextAlign.right,
                      style: TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 16,
                        fontWeight: FontWeight.w500,
                        color: textColor,
                      ),
                    ),
                    const SizedBox(height: 3),
                    SizedBox(
                      width: 120,
                      child: TextField(
                        controller: controller.examinationCostController,
                        keyboardType: TextInputType.number,
                        textDirection: TextDirection.rtl,
                        textAlign: TextAlign.right,
                        inputFormatters: [
                          FilteringTextInputFormatter.digitsOnly,
                        ],
                        onChanged: (_) {
                          if (controller.examinationCostError.value != null) {
                            controller.examinationCostError.value = null;
                          }
                        },
                        style: const TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 14,
                          fontWeight: FontWeight.w400,
                          color: textColor,
                        ),
                        decoration: const InputDecoration(
                          isDense: true,
                          border: InputBorder.none,
                          hintText: 'أدخل الكلفة',
                          suffixText: ' ل.س',
                          suffixStyle: TextStyle(
                            fontFamily: 'Tajawal',
                            fontSize: 14,
                            color: textColor,
                          ),
                          hintTextDirection: TextDirection.rtl,
                        ),
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
          if (errorText != null && errorText.isNotEmpty)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: 6, start: 4),
              child: Text(
                errorText,
                textAlign: TextAlign.right,
                style: const TextStyle(
                  color: errorColor,
                  fontSize: 12,
                  fontWeight: FontWeight.w600,
                ),
              ),
            ),
        ],
      );
    });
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
            color: errorColor,
          ),
        ),
      );
    });
  }

  Widget _buildContinueButton() {
    return Obx(() {
      final saving = controller.isSaving.value;
      return SizedBox(
        width: double.infinity,
        height: 57,
        child: GradientButton(
          onPressed: saving ? null : _handleContinuePressed,
          child: saving
              ? const SizedBox(
                  width: 22,
                  height: 22,
                  child: CircularProgressIndicator(
                    strokeWidth: 2.4,
                    valueColor: AlwaysStoppedAnimation<Color>(Colors.white),
                  ),
                )
              : const Text(
                  'المتابعة للجدول الأسبوعي',
                  style: TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 17,
                    fontWeight: FontWeight.w700,
                    color: Colors.white,
                  ),
                ),
        ),
      );
    });
  }
}
