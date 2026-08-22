import 'package:flutter/material.dart';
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

  int maximumPatientsPerDay = 20;
  int previousMaximumPatients = 20;
  bool isDailySettingsEnabled = true;

  TimeOfDay fromTime = const TimeOfDay(hour: 9, minute: 0);
  TimeOfDay toTime = const TimeOfDay(hour: 13, minute: 0);

  int appointmentDuration = 20;

  final TextEditingController instructionsController = TextEditingController();
  final TextEditingController examinationCostController = TextEditingController(
    text: '20',
  );
  String? selectedInstructionsAction;

  @override
  void dispose() {
    instructionsController.dispose();
    examinationCostController.dispose();
    super.dispose();
  }

  String formatTime(TimeOfDay time) {
    final hour = time.hourOfPeriod == 0 ? 12 : time.hourOfPeriod;
    final minute = time.minute.toString().padLeft(2, '0');
    final period = time.period == DayPeriod.am ? 'ص' : 'م';
    return '$period ${hour.toString().padLeft(2, '0')}:$minute';
  }

  Future<void> selectTime({required bool isFrom}) async {
    final selected = await showTimePicker(
      context: context,
      initialTime: isFrom ? fromTime : toTime,
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );

    if (selected == null) return;

    setState(() {
      if (isFrom) {
        fromTime = selected;
      } else {
        toTime = selected;
      }
    });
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
            Text(
              'الإعدادات العامة',
              style: const TextStyle(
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
        Expanded(child: _buildStep(number: '1', title: 'الإعدادات', active: true)),
        SizedBox(width: 62, child: Container(height: 1, color: const Color(0xFFE3E3E3))),
        Expanded(child: _buildStep(number: '2', title: 'الجدول الأسبوعي', active: false)),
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

  Widget _buildDailySettings() {
    return Container(
      width: double.infinity,
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: borderColor),
      ),
      child: Column(
        children: [
          Container(
            width: double.infinity,
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
            decoration: const BoxDecoration(
              color: Color(0xFFF4F4F4),
              border: Border(bottom: BorderSide(color: borderColor)),
            ),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Switch(
                  value: isDailySettingsEnabled,
                  activeThumbColor: primary,
                  onChanged: (value) {
                    setState(() {
                      isDailySettingsEnabled = value;
                    });
                  },
                ),
                const Text(
                  'إعدادات المواعيد اليومية',
                  textAlign: TextAlign.right,
                  style: TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 18,
                    fontWeight: FontWeight.w500,
                    color: Color(0xFF222222),
                  ),
                ),
              ],
            ),
          ),
          Padding(
            padding: const EdgeInsets.all(14),
            child: isDailySettingsEnabled
                ? Column(
                    children: [
                      _buildPatientsField(
                        value: maximumPatientsPerDay,
                        onChanged: (value) {
                          setState(() {
                            maximumPatientsPerDay = value;
                          });
                        },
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
                      Row(
                        children: [
                          Expanded(
                            child: _buildTimeField(
                              label: 'من الساعة',
                              value: formatTime(fromTime),
                              icon: Icons.access_time_rounded,
                              onTap: () => selectTime(isFrom: true),
                            ),
                          ),
                          const SizedBox(width: 14),
                          Expanded(
                            child: _buildTimeField(
                              label: 'إلى الساعة',
                              value: formatTime(toTime),
                              icon: Icons.access_time_rounded,
                              onTap: () => selectTime(isFrom: false),
                            ),
                          ),
                        ],
                      ),
                    ],
                  )
                : const SizedBox.shrink(),
          ),
        ],
      ),
    );
  }

  Widget _buildPreviousSettings() {
    return _SectionCard(
      title: 'إعدادات المواعيد السابقة',
      child: _buildPatientsField(
        value: previousMaximumPatients,
        onChanged: (value) {
          setState(() {
            previousMaximumPatients = value;
          });
        },
      ),
    );
  }

  Widget _buildPatientsField({
    required int value,
    required ValueChanged<int> onChanged,
  }) {
    return Container(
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
                const Icon(Icons.people_alt_rounded, size: 24, color: primary),
                const SizedBox(width: 14),
                Expanded(
                  child: Text(
                    'عدد المرضى الممكن حجزها يومياً',
                    textAlign: TextAlign.right,
                    style: const TextStyle(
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
          _CounterButton(
            icon: Icons.add,
            onTap: () => onChanged(value + 1),
          ),
          const SizedBox(width: 6),
          SizedBox(
            width: 36,
            child: Text(
              '$value',
              textAlign: TextAlign.center,
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 15,
                fontWeight: FontWeight.w600,
                color: textColor,
              ),
            ),
          ),
          const SizedBox(width: 6),
          _CounterButton(
            icon: Icons.remove,
            onTap: () {
              if (value > 1) {
                onChanged(value - 1);
              }
            },
          ),
        ],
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
    return Container(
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
          const Icon(Icons.access_time_rounded, color: Colors.black, size: 24),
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
                      value: appointmentDuration,
                      isDense: true,
                      isExpanded: true,
                      alignment: Alignment.centerRight,
                      icon: const Icon(Icons.keyboard_arrow_down_rounded, color: primary),
                      style: const TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 14,
                        color: textColor,
                      ),
                      items: const [
                        DropdownMenuItem(value: 10, child: Align(alignment: Alignment.centerRight, child: Text('10 دقيقة', textAlign: TextAlign.right))),
                        DropdownMenuItem(value: 15, child: Align(alignment: Alignment.centerRight, child: Text('15 دقيقة', textAlign: TextAlign.right))),
                        DropdownMenuItem(value: 20, child: Align(alignment: Alignment.centerRight, child: Text('20 دقيقة', textAlign: TextAlign.right))),
                        DropdownMenuItem(value: 30, child: Align(alignment: Alignment.centerRight, child: Text('30 دقيقة', textAlign: TextAlign.right))),
                        DropdownMenuItem(value: 45, child: Align(alignment: Alignment.centerRight, child: Text('45 دقيقة', textAlign: TextAlign.right))),
                        DropdownMenuItem(value: 60, child: Align(alignment: Alignment.centerRight, child: Text('60 دقيقة', textAlign: TextAlign.right))),
                      ],
                      onChanged: (value) {
                        if (value == null) return;
                        setState(() => appointmentDuration = value);
                      },
                    ),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildInstructionsField() {
    return Container(
      height: 193,
      padding: const EdgeInsets.fromLTRB(16, 18, 16, 12),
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
        children: [
          Row(
            children: [
              const Icon(Icons.people_alt_rounded, color: primary, size: 23),
              const Spacer(),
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
          const SizedBox(height: 8),
          TextField(
            controller: instructionsController,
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
              hintText: 'أدخل أي ملاحظات أو تعليمات تود أن تظهر\nللمريض عند الحجز...',
              hintTextDirection: TextDirection.rtl,
              hintStyle: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 13,
                height: 1.8,
                color: secondaryText,
              ),
              contentPadding: EdgeInsets.zero,
            ),
          ),
          const Spacer(),
          Row(
            children: [
              Expanded(
                child: _buildInstructionsActionButton(
                  label: 'إلغاء',
                  isSelected: selectedInstructionsAction == 'cancel',
                  onTap: () {
                    setState(() {
                      selectedInstructionsAction = 'cancel';
                      instructionsController.clear();
                    });
                  },
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: _buildInstructionsActionButton(
                  label: 'تمت الإضافة',
                  isSelected: selectedInstructionsAction == 'saved',
                  onTap: () {
                    setState(() {
                      selectedInstructionsAction = 'saved';
                    });
                  },
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _buildExaminationCostField() {
    return Container(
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
          const Icon(Icons.account_balance_wallet_outlined, size: 25, color: primary),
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
                  controller: examinationCostController,
                  keyboardType: TextInputType.number,
                  textDirection: TextDirection.rtl,
                  textAlign: TextAlign.right,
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
    );
  }

  Widget _buildInstructionsActionButton({
    required String label,
    required bool isSelected,
    required VoidCallback onTap,
  }) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(12),
      child: Container(
        height: 38,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          gradient: isSelected
              ? const LinearGradient(
                  begin: Alignment.centerRight,
                  end: Alignment.centerLeft,
                  colors: [Color(0xFF009688), primary],
                )
              : null,
          color: isSelected ? null : Colors.white,
          borderRadius: BorderRadius.circular(12),
          border: Border.all(
            color: isSelected ? Colors.transparent : const Color(0xFFD5E8EA),
          ),
        ),
        child: Text(
          label,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 14,
            fontWeight: FontWeight.w600,
            color: isSelected ? Colors.white : textColor,
          ),
        ),
      ),
    );
  }

  Widget _buildContinueButton() {
    return SizedBox(
      width: double.infinity,
      height: 57,
      child: ElevatedButton(
        onPressed: () {
          Navigator.push(
            context,
            MaterialPageRoute(
              builder: (context) => const WeeklyScheduleScreen(),
            ),
          );
        },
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

class _CounterButton extends StatelessWidget {
  static const Color primary = Color(0xFF003E50);

  final IconData icon;
  final VoidCallback onTap;

  const _CounterButton({required this.icon, required this.onTap});

  @override
  Widget build(BuildContext context) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(8),
      child: Container(
        width: 26,
        height: 26,
        decoration: BoxDecoration(
          color: primary,
          shape: BoxShape.circle,
        ),
        child: Icon(icon, size: 16, color: Colors.white),
      ),
    );
  }
}
