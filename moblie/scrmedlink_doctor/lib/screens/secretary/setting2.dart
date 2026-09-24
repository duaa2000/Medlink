import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';

import '../../controllers/weekly_schedule_controller.dart';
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

  static const Color primary = Color(0xFF003E50);
  static const Color background = Color(0xFFEFFFFF);
  static const Color fieldBackground = Color(0xFFE4F4F5);
  static const Color borderColor = Color(0xFFE4E4E4);
  static const Color errorColor = Color(0xFFD32F2F);

  WeeklyScheduleController get controller => Get.find<WeeklyScheduleController>();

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
                  return SingleChildScrollView(
                    physics: const BouncingScrollPhysics(),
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
                        _buildSaveButton(context),
                      ],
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
            IconButton(
              onPressed: () => Navigator.pop(context),
              icon: const Icon(Icons.arrow_back_rounded, color: Colors.white, size: 28),
            ),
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
          Expanded(child: _buildStep(number: '1', title: 'الإعدادات')),
          Container(
            width: 62,
            height: 3,
            decoration: BoxDecoration(color: primary, borderRadius: BorderRadius.circular(30)),
          ),
          Expanded(
            child: _buildStep(number: '2', title: 'الجدول الأسبوعي', isCurrent: true),
          ),
        ],
      ),
    );
  }

  Widget _buildStep({required String number, required String title, bool isCurrent = false}) {
    return Column(
      children: [
        Container(
          width: 42,
          height: 42,
          alignment: Alignment.center,
          decoration: const BoxDecoration(color: primary, shape: BoxShape.circle),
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
                    color: day.isEnabled ? const Color(0xFF111111) : const Color(0xFF8A8A8A),
                  ),
                ),
                const Spacer(),
                Switch(
                  value: day.isEnabled,
                  onChanged: (value) => controller.setDayEnabled(dayIndex, value),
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
                            color: Color(0xFF7B7B7B),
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
                            color: Color(0xFF7B7B7B),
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
                          onChanged: (_) => controller.clearPatientsErrors(dayIndex),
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
            const Icon(Icons.access_time_rounded, color: Color(0xFF14788B), size: 18),
          ],
        ),
      ),
    );
  }

  /// "عدد المرضى الكلي/المسبق" — رقم يُدخله المستخدم يدويًا لكل يوم مفعّل
  /// (راجع WeeklyScheduleController.validate). ارتفاع ثابت وسطر واحد
  /// للعنوان (بلا التفاف) حتى يتساوى الإطاران دائمًا بغضّ النظر عن طول
  /// النص ("عدد المرضى الكلي" أقصر من "عدد المرضى المسبق").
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
                      color: readOnly ? const Color(0xFF9A9A9A) : primary,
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
                              ? const Color(0xFF9A9A9A)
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
                      ? const Color(0xFF9A9A9A)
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
            ElevatedButton(
              onPressed: controller.load,
              style: ElevatedButton.styleFrom(backgroundColor: primary),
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

  Widget _buildSaveButton(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Obx(() {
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
        }),
        SizedBox(
          width: double.infinity,
          height: 57,
          child: Obx(() {
            final saving = controller.isSaving.value;
            return ElevatedButton(
              // الانتقال للرئيسية بعد نجاح الحفظ على الخادم فقط — لا يكفي
              // نجاح التحقق المحلي كما كان سابقًا.
              onPressed: saving
                  ? null
                  : () async {
                      final navigator = Navigator.of(context);
                      final saved = await controller.save();
                      if (!saved) return;
                      navigator.pushAndRemoveUntil(
                        MaterialPageRoute(
                          builder: (context) => const HomeScreen(),
                        ),
                        (route) => false,
                      );
                    },
              style: ElevatedButton.styleFrom(
                backgroundColor: primary,
                foregroundColor: Colors.white,
                disabledBackgroundColor: primary,
                elevation: 2,
                shadowColor: Colors.black26,
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(18),
                ),
              ),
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
                      'حفظ البيانات',
                      textDirection: TextDirection.rtl,
                      style: TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 29 / 2,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
            );
          }),
        ),
      ],
    );
  }
}
