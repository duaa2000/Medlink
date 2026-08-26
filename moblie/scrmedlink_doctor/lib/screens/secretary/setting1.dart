import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';

import '../../controllers/general_settings_controller.dart';
import 'setting2.dart';

class GeneralSettingsScreen extends StatefulWidget {
  const GeneralSettingsScreen({super.key});

  @override
  State<GeneralSettingsScreen> createState() => _GeneralSettingsScreenState();
}

class _GeneralSettingsScreenState extends State<GeneralSettingsScreen> {
  static const Color primary = Color(0xFF003E50);
  static const Color background = Color(0xFFEFFFFF);
  static const Color fieldBackground = Color(0xFFE4F4F5);
  static const Color textColor = Color(0xFF073B4C);
  static const Color secondaryText = Color(0xFF777777);
  static const Color borderColor = Color(0xFFE4E4E4);
  static const Color errorColor = Color(0xFFD32F2F);

  final GeneralSettingsController controller = Get.put(
    GeneralSettingsController(),
  );

  @override
  void dispose() {
    Get.delete<GeneralSettingsController>();
    super.dispose();
  }

  Future<void> selectTime({required bool isFrom}) async {
    final selected = await showTimePicker(
      context: context,
      initialTime: isFrom ? controller.fromTime.value : controller.toTime.value,
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );

    if (selected == null) return;

    if (isFrom) {
      controller.setFromTime(selected);
    } else {
      controller.setToTime(selected);
    }
  }

  void _handleContinuePressed() {
    if (!controller.validate()) return;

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
                child: SingleChildScrollView(
                  physics: const BouncingScrollPhysics(),
                  padding: const EdgeInsets.fromLTRB(23, 26, 23, 30),
                  child: Column(
                    children: [
                      _buildSteps(),
                      const SizedBox(height: 28),
                      _buildDefaultsCard(),
                      const SizedBox(height: 20),
                      _buildDailySettings(),
                      const SizedBox(height: 20),
                      _buildPreviousSettings(),
                      const SizedBox(height: 20),
                      _buildContinueButton(),
                    ],
                  ),
                ),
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
              color: active ? Colors.white : const Color(0xFF777777),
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
            color: active ? primary : const Color(0xFF777777),
          ),
        ),
      ],
    );
  }

  Widget _buildDefaultsCard() {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(15),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: borderColor),
      ),
      child: Column(
        children: [
          _buildInstructionsField(),
          const SizedBox(height: 18),
          _buildExaminationCostField(),
          const SizedBox(height: 18),
          _buildDurationField(),
        ],
      ),
    );
  }

  /// "إعدادات المواعيد اليومية" — نفس نمط بطاقة "إعدادات المواعيد السابقة"
  /// (بدون أي مفتاح تفعيل/تعطيل: هذا القسم مطلوب دائمًا حسب التصميم).
  Widget _buildDailySettings() {
    return _SectionCard(
      title: 'إعدادات المواعيد اليومية',
      child: Column(
        children: [
          Obx(
            () => _buildPatientsField(
              controller: controller.dailyMaxPatientsController,
              errorText: controller.dailyMaxPatientsError.value,
              onChanged: (_) {
                if (controller.dailyMaxPatientsError.value != null) {
                  controller.dailyMaxPatientsError.value = null;
                }
              },
            ),
          ),
          const SizedBox(height: 14),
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
            () => Row(
              children: [
                Expanded(
                  child: _buildTimeField(
                    label: 'من الساعة',
                    value: controller.formatTime(controller.fromTime.value),
                    icon: Icons.access_time_rounded,
                    onTap: () => selectTime(isFrom: true),
                  ),
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: _buildTimeField(
                    label: 'إلى الساعة',
                    value: controller.formatTime(controller.toTime.value),
                    icon: Icons.access_time_rounded,
                    onTap: () => selectTime(isFrom: false),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildPreviousSettings() {
    return _SectionCard(
      title: 'إعدادات المواعيد السابقة',
      child: Obx(
        () => _buildPatientsField(
          controller: controller.previousMaxPatientsController,
          errorText: controller.previousMaxPatientsError.value,
          onChanged: (_) {
            if (controller.previousMaxPatientsError.value != null) {
              controller.previousMaxPatientsError.value = null;
            }
          },
        ),
      ),
    );
  }

  /// "عدد المرضى الممكن حجزها يومياً" — يُدخله المستخدم يدويًا (لا عداد
  /// +/-، ولا قيمة افتراضية حقيقية: أي رقم بالتصميم المرجعي مثال توضيحي
  /// فقط). ملاحظة: يُستدعى دائمًا من داخل Obx يقرأ [errorText] فعليًا
  /// (راجع _buildDailySettings/_buildPreviousSettings)، فلا حاجة لأي Obx
  /// داخلي هنا.
  Widget _buildPatientsField({
    required TextEditingController controller,
    required String? errorText,
    required ValueChanged<String> onChanged,
  }) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Container(
          height: 75,
          padding: const EdgeInsets.symmetric(horizontal: 17, vertical: 10),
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
          child: Row(
            children: [
              Expanded(
                child: Row(
                  textDirection: TextDirection.rtl,
                  children: [
                    const Icon(
                      Icons.people_alt_rounded,
                      size: 24,
                      color: primary,
                    ),
                    const SizedBox(width: 14),
                    const Expanded(
                      child: Text(
                        'عدد المرضى الممكن حجزها يومياً',
                        textAlign: TextAlign.right,
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 16,
                          fontWeight: FontWeight.w500,
                          color: textColor,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              SizedBox(
                width: 56,
                child: TextField(
                  controller: controller,
                  keyboardType: TextInputType.number,
                  textDirection: TextDirection.rtl,
                  textAlign: TextAlign.right,
                  inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                  onChanged: onChanged,
                  style: const TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
                    color: textColor,
                  ),
                  decoration: const InputDecoration(
                    isDense: true,
                    border: InputBorder.none,
                    hintText: '٠',
                    hintTextDirection: TextDirection.rtl,
                    hintStyle: TextStyle(color: secondaryText),
                  ),
                ),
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
  }

  Widget _buildTimeField({
    required String label,
    required String value,
    required IconData icon,
    required VoidCallback onTap,
  }) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.end,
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
        child: Row(
          children: [
            const Icon(
              Icons.access_time_rounded,
              color: Colors.black,
              size: 24,
            ),
            const SizedBox(width: 15),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.end,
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
        crossAxisAlignment: CrossAxisAlignment.end,
        mainAxisSize: MainAxisSize.min,
        children: [
          Row(
            mainAxisSize: MainAxisSize.min,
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
                color: secondaryText,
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
            child: Row(
              children: [
                const Icon(
                  Icons.account_balance_wallet_outlined,
                  size: 25,
                  color: primary,
                ),
                const Spacer(),
                Column(
                  crossAxisAlignment: CrossAxisAlignment.end,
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

  Widget _buildContinueButton() {
    return SizedBox(
      width: double.infinity,
      height: 57,
      child: ElevatedButton(
        onPressed: _handleContinuePressed,
        style: ElevatedButton.styleFrom(
          backgroundColor: primary,
          foregroundColor: Colors.white,
          elevation: 2,
          shadowColor: Colors.black26,
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(18),
          ),
        ),
        child: const Text(
          'المتابعة للجدول الأسبوعي',
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 17,
            fontWeight: FontWeight.w700,
          ),
        ),
      ),
    );
  }
}

class _SectionCard extends StatelessWidget {
  final String title;
  final Widget child;

  const _SectionCard({required this.title, required this.child});

  static const Color borderColor = Color(0xFFE4E4E4);

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: borderColor),
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(
        children: [
          Container(
            width: double.infinity,
            height: 42,
            padding: const EdgeInsets.symmetric(horizontal: 14),
            alignment: Alignment.centerRight,
            decoration: const BoxDecoration(
              color: Color(0xFFF4F4F4),
              border: Border(bottom: BorderSide(color: borderColor)),
            ),
            child: Text(
              title,
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 18,
                fontWeight: FontWeight.w500,
                color: Color(0xFF222222),
              ),
            ),
          ),
          Padding(padding: const EdgeInsets.all(14), child: child),
        ],
      ),
    );
  }
}
