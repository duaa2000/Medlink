import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';

import '../../controllers/add_patient_controller.dart';
import '../../core/utils/arabic_date.dart';
import '../../core/constants/app_colors.dart';
import '../../widgets/booking_prompt_dialog.dart';
import '../../widgets/date_pill_grid.dart';
import '../../widgets/gradient_button.dart';
import '../../widgets/notifications_bottom_sheet.dart';
import '../../widgets/time_pill_grid.dart';
import '../../widgets/toggle_section_card.dart';
import 'setting1.dart';

class AddPatientScreen extends StatefulWidget {
  const AddPatientScreen({super.key});

  @override
  State<AddPatientScreen> createState() => _AddPatientScreenState();
}

class _AddPatientScreenState extends State<AddPatientScreen>
    with WidgetsBindingObserver {
  final AddPatientController controller = Get.put(AddPatientController());

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    controller.load();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    Get.delete<AddPatientController>();
    super.dispose();
  }

  /// قائمة الأوقات لقطة قد تتقادم أثناء غياب التطبيق — تُجلب من جديد عند
  /// العودة إليه (§7.9a).
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) controller.reloadSlots();
  }

  Future<void> _handleAddPressed() async {
    final result = await controller.submit();
    await _handleSubmitResult(result);
  }

  Future<void> _handleSubmitResult(AddPatientSubmitResult result) async {
    switch (result) {
      case AddPatientSubmitSuccess(:final message):
        if (!mounted) return;
        // ScaffoldMessenger على مستوى التطبيق، فتبقى الرسالة ظاهرة على
        // الرئيسية بعد الرجوع.
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(message, textDirection: TextDirection.rtl)),
        );
        Navigator.pop(context);
      case AddPatientSubmitValidationFailed():
        break; // رسائل الحقول مملوءة أصلاً عبر controller._validate.
      case AddPatientSubmitFailure():
        break; // البانر العام (controller.saveError) يعرضها.
      case AddPatientSubmitNeedsConfirmation(:final prompt):
        final confirmed = await showBookingPromptDialog(context, prompt);
        if (!confirmed || !mounted) return;
        final retryResult = await controller.confirmAndSubmit(prompt);
        if (!mounted) return;
        await _handleSubmitResult(retryResult);
    }
  }

  void _openSettings() {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const GeneralSettingsScreen()),
    );
  }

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
                  if (controller.isLoading.value) {
                    return const Center(child: CircularProgressIndicator());
                  }
                  final loadError = controller.loadError.value;
                  if (loadError != null && loadError.isNotEmpty) {
                    return _buildLoadErrorState(loadError);
                  }
                  return _buildForm();
                }),
              ),
            ],
          ),
        ),
      ),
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
                color: Color(0xFFD32F2F),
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

  Widget _buildForm() {
    return RefreshIndicator(
      onRefresh: controller.load,
      child: SingleChildScrollView(
        physics: const AlwaysScrollableScrollPhysics(
          parent: BouncingScrollPhysics(),
        ),
        padding: const EdgeInsets.fromLTRB(20, 22, 20, 30),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _buildFieldLabel('اسم المريض'),
            const SizedBox(height: 9),
            Obx(
              () => _buildTextField(
                controller: controller.nameController,
                keyboardType: TextInputType.name,
                rightIcon: Icons.people_alt_rounded,
                inputFormatters: [
                  FilteringTextInputFormatter.deny(RegExp(r'[0-9٠-٩]')),
                ],
                onChanged: controller.onNameChanged,
                errorText: controller.nameError.value,
              ),
            ),

            const SizedBox(height: 22),

            _buildFieldLabel('رقم الهاتف'),
            const SizedBox(height: 9),
            Obx(
              () => _buildTextField(
                controller: controller.phoneController,
                keyboardType: TextInputType.phone,
                rightIcon: Icons.phone_iphone_rounded,
                hintText: '9xx xxx xxx',
                inputFormatters: [
                  FilteringTextInputFormatter.digitsOnly,
                  LengthLimitingTextInputFormatter(10),
                ],
                onChanged: controller.onPhoneChanged,
                errorText: controller.phoneError.value,
              ),
            ),

            const SizedBox(height: 22),

            Obx(
              () => ToggleSectionCard(
                title: 'اختر التاريخ',
                enabled: controller.isDateSectionEnabled.value,
                onToggle: controller.toggleDateSection,
                errorText: controller.dateError.value,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Obx(
                      () => DatePillGrid(
                        options: controller.dateOptions,
                        selectedIndex: controller.customDate.value == null
                            ? controller.selectedDateIndex.value
                            : null,
                        onSelect: controller.selectDate,
                      ),
                    ),
                    const SizedBox(height: 12),
                    _buildCustomDatePicker(),
                  ],
                ),
              ),
            ),

            const SizedBox(height: 22),

            Obx(
              () => ToggleSectionCard(
                title: 'اختر الوقت',
                enabled: controller.isTimeSectionEnabled.value,
                onToggle: controller.toggleTimeSection,
                errorText: controller.timeError.value,
                child: _buildTimeChoices(),
              ),
            ),

            _buildSessionStatus(),

            const SizedBox(height: 26),

            _buildSaveError(),
            _buildAddButton(),
          ],
        ),
      ),
    );
  }

  /// الأوقات المتاحة من الخادم (§7.9a) — أوقات فقط، والافتراضي محدَّد
  /// مسبقًا — ثم "تحديد وقت آخر" للإدخال اليدوي. خادم لا يعرف القائمة
  /// بعد يُبقي الإدخال اليدوي وحده.
  Widget _buildTimeChoices() {
    return Obx(() {
      final closedMessage = controller.bookingClosedMessage.value;
      if (closedMessage != null) {
        return Text(
          closedMessage,
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.right,
          style: const TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 13,
            fontWeight: FontWeight.w600,
            color: Color(0xFFB26A00),
          ),
        );
      }

      final slots = controller.availableSlots.value;
      final showList = controller.slotsSupported.value && slots != null;

      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (showList) ...[
            Text(
              slots.slots.isEmpty
                  ? 'لا توجد أوقات متاحة حاليًا، يمكنك تحديد وقت آخر.'
                  : 'الوقت المتوقع',
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.right,
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 13,
                fontWeight: FontWeight.w600,
                color: AppColors.navyBlue,
              ),
            ),
            const SizedBox(height: 10),
            if (slots.slots.isNotEmpty) ...[
              TimePillGrid(
                options: controller.slotLabels,
                selectedIndex: controller.selectedSlotIndex,
                onSelect: controller.selectSlot,
              ),
              const SizedBox(height: 12),
            ],
          ] else if (controller.selectedSession.value == null &&
              !controller.isSessionLoading.value) ...[
            const Text(
              'اختر التاريخ أولًا لعرض الأوقات المتاحة.',
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.right,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 13,
                color: AppColors.navyBlue,
              ),
            ),
            const SizedBox(height: 12),
          ],
          _buildCustomTimePicker(),
        ],
      );
    });
  }

  /// حالة جلسة اليوم المختار: مؤشر تحميل أثناء جلبها، أو خطأ جلبها، أو
  /// سعتها المتبقية كما يرسلها الخادم (عرض فقط — لا قرار محلي بالسعة).
  Widget _buildSessionStatus() {
    return Obx(() {
      if (controller.isSessionLoading.value) {
        return const Padding(
          padding: EdgeInsets.only(top: 12),
          child: Row(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              SizedBox(
                width: 16,
                height: 16,
                child: CircularProgressIndicator(strokeWidth: 2),
              ),
              SizedBox(width: 8),
              Text(
                'جارٍ تحميل أوقات هذا اليوم وسعته...',
                textDirection: TextDirection.rtl,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 12,
                  color: AppColors.navyBlue,
                ),
              ),
            ],
          ),
        );
      }

      final sessionError = controller.sessionLoadError.value;
      if (sessionError != null && sessionError.isNotEmpty) {
        return Padding(
          padding: const EdgeInsets.only(top: 12),
          child: Text(
            sessionError,
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.center,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 12,
              fontWeight: FontWeight.w600,
              color: Color(0xFFD32F2F),
            ),
          ),
        );
      }

      final capacityLabel = controller.remainingCapacityLabel;
      if (capacityLabel == null) return const SizedBox.shrink();
      return Padding(
        padding: const EdgeInsets.only(top: 12),
        child: Text(
          capacityLabel,
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.right,
          style: const TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 13,
            fontWeight: FontWeight.w600,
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

  // =========================================================================
  // Header
  // =========================================================================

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
            // سهم رجوع إلى الرئيسية (إضافة مطلوبة صراحة، ليست في التصميم
            // المرجعي) — بجانب العنوان مباشرة، كبقية شاشات التطبيق.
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
                'إضافة مريض',
                textDirection: TextDirection.rtl,
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 26,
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

  // =========================================================================
  // "أو تاريخ آخر" / إدخال وقت حرّ — مطابقة لِما تعرضه لوحة الويب
  // (mlExactDate / mlExactTime) بجانب الشبكتين الجاهزتين.
  // =========================================================================

  Future<void> _pickCustomDate() async {
    final now = DateTime.now();
    final selected = await showDatePicker(
      context: context,
      initialDate: controller.customDate.value ?? now,
      firstDate: now,
      lastDate: now.add(const Duration(days: 365)),
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );
    if (selected != null) await controller.selectCustomDate(selected);
  }

  Widget _buildCustomDatePicker() {
    return Obx(() {
      final date = controller.customDate.value;
      return InkWell(
        onTap: _pickCustomDate,
        borderRadius: BorderRadius.circular(12),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
          decoration: BoxDecoration(
            color: date != null ? AppColors.navyBlue : AppColors.white,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: const Color(0xFFD6E0E0)),
          ),
          child: Row(
            children: [
              Icon(
                Icons.event_rounded,
                size: 18,
                color: date != null ? AppColors.white : AppColors.dark1Green,
              ),
              const SizedBox(width: 8),
              Text(
                date == null ? 'أو تاريخ آخر' : ArabicDate.fullDate(date),
                textDirection: TextDirection.rtl,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 13,
                  fontWeight: FontWeight.w600,
                  color: date != null ? AppColors.white : AppColors.navyBlue,
                ),
              ),
            ],
          ),
        ),
      );
    });
  }

  Future<void> _pickCustomTime() async {
    final selected = await showTimePicker(
      context: context,
      initialTime: controller.customTime.value ?? TimeOfDay.now(),
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );
    if (selected != null) controller.setCustomTime(selected);
  }

  Widget _buildCustomTimePicker() {
    return Obx(() {
      final time = controller.customTime.value;
      return InkWell(
        onTap: _pickCustomTime,
        borderRadius: BorderRadius.circular(12),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
          decoration: BoxDecoration(
            color: time != null ? AppColors.navyBlue : AppColors.white,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: const Color(0xFFD6E0E0)),
          ),
          child: Row(
            children: [
              Icon(
                Icons.edit_calendar_rounded,
                size: 18,
                color: time != null ? AppColors.white : AppColors.dark1Green,
              ),
              const SizedBox(width: 8),
              Text(
                time == null ? 'تحديد وقت آخر' : time.format(context),
                textDirection: TextDirection.rtl,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 13,
                  fontWeight: FontWeight.w600,
                  color: time != null ? AppColors.white : AppColors.navyBlue,
                ),
              ),
            ],
          ),
        ),
      );
    });
  }

  // =========================================================================
  // Field label + text field (بنفس نمط login_screen: أيقونة على اليمين
  // تحت RTL عبر prefixIcon)
  // =========================================================================

  Widget _buildFieldLabel(String text) {
    return Padding(
      padding: const EdgeInsetsDirectional.only(start: 8, end: 4),
      child: Text(
        text,
        textDirection: TextDirection.rtl,
        textAlign: TextAlign.right,
        style: const TextStyle(
          color: AppColors.navyBlue,
          fontSize: 16,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }

  Widget _buildTextField({
    required TextEditingController controller,
    required TextInputType keyboardType,
    required IconData rightIcon,
    String? hintText,
    List<TextInputFormatter>? inputFormatters,
    ValueChanged<String>? onChanged,
    String? errorText,
  }) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Container(
          height: 57,
          decoration: BoxDecoration(
            color: AppColors.white,
            borderRadius: BorderRadius.circular(19),
            boxShadow: const [
              BoxShadow(
                color: Color(0x22000000),
                blurRadius: 6,
                offset: Offset(0, 2),
              ),
            ],
          ),
          child: TextField(
            controller: controller,
            keyboardType: keyboardType,
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.right,
            inputFormatters: inputFormatters,
            onChanged: onChanged,
            style: const TextStyle(
              color: AppColors.navyBlue,
              fontSize: 16,
              fontWeight: FontWeight.w500,
            ),
            decoration: InputDecoration(
              border: InputBorder.none,
              hintText: hintText,
              hintTextDirection: TextDirection.rtl,
              hintStyle: const TextStyle(
                color: AppColors.navyHint,
                fontSize: 15,
              ),
              contentPadding: const EdgeInsets.symmetric(
                horizontal: 16,
                vertical: 16,
              ),
              prefixIcon: Icon(rightIcon, color: AppColors.navyBlue, size: 22),
              prefixIconConstraints: const BoxConstraints(
                minWidth: 46,
                minHeight: 46,
              ),
            ),
          ),
        ),
        if (errorText != null && errorText.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: 6, start: 4),
            child: Text(
              errorText,
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.right,
              style: const TextStyle(
                color: Color(0xFFD32F2F),
                fontSize: 12,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
      ],
    );
  }

  // =========================================================================
  // Add Button
  // =========================================================================

  Widget _buildAddButton() {
    return Obx(() {
      final saving = controller.isSaving.value;
      return SizedBox(
        width: double.infinity,
        height: 57,
        child: GradientButton(
          onPressed: saving ? null : _handleAddPressed,
          child: saving
              ? const SizedBox(
                  width: 22,
                  height: 22,
                  child: CircularProgressIndicator(
                    strokeWidth: 2.4,
                    valueColor: AlwaysStoppedAnimation<Color>(AppColors.white),
                  ),
                )
              : const Text(
                  'إضافة',
                  style: TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 17,
                    fontWeight: FontWeight.w700,
                    color: AppColors.white,
                  ),
                ),
        ),
      );
    });
  }
}
