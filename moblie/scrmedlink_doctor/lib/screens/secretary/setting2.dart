import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../controllers/weekly_schedule_controller.dart';
import 'home_screen.dart';

class WeeklyScheduleScreen extends StatelessWidget {
  const WeeklyScheduleScreen({super.key});

  static const Color primary = Color(0xFF003E50);
  static const Color background = Color(0xFFEFFFFF);
  static const Color fieldBackground = Color(0xFFE4F4F5);
  static const Color borderColor = Color(0xFFE4E4E4);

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
    required int rangeIndex,
    required bool from,
  }) async {
    final range = controller.days[dayIndex].ranges[rangeIndex];
    final initial = from ? range.from : range.to;

    final selected = await showTimePicker(
      context: context,
      initialTime: initial,
      builder: (context, child) {
        return Directionality(textDirection: TextDirection.rtl, child: child!);
      },
    );

    if (selected == null) return;

    controller.setRangeTime(
      dayIndex: dayIndex,
      rangeIndex: rangeIndex,
      isFrom: from,
      time: selected,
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
              _buildHeader(context),
              Expanded(
                child: Obx(
                  () => SingleChildScrollView(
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
                  ),
                ),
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
        padding: const EdgeInsets.only(top: 8),
        child: Stack(
          children: [
            const Align(
              alignment: Alignment.center,
              child: Text(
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
            ),
            Align(
              alignment: Alignment.centerLeft,
              child: IconButton(
                onPressed: () => Navigator.pop(context),
                icon: const Icon(Icons.arrow_back_rounded, color: Colors.white, size: 28),
              ),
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
                  activeThumbColor: Colors.white,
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
                  ...List.generate(day.ranges.length, (rangeIndex) {
                    final range = day.ranges[rangeIndex];
                    return Padding(
                      padding: EdgeInsets.only(
                        bottom: rangeIndex == day.ranges.length - 1 ? 12 : 16,
                      ),
                      child: Column(
                        children: [
                          Align(
                            alignment: Alignment.centerLeft,
                            child: InkWell(
                              onTap: () => controller.removeRange(dayIndex, rangeIndex),
                              borderRadius: BorderRadius.circular(6),
                              child: const Padding(
                                padding: EdgeInsets.all(2),
                                child: Icon(
                                  Icons.delete_outline_rounded,
                                  color: Color(0xFFFF1A1A),
                                  size: 24,
                                ),
                              ),
                            ),
                          ),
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
                                  value: _formatTime(range.from),
                                  onTap: () => _selectTime(
                                    context,
                                    dayIndex: dayIndex,
                                    rangeIndex: rangeIndex,
                                    from: true,
                                  ),
                                ),
                              ),
                              const SizedBox(width: 14),
                              Expanded(
                                child: _buildTimePill(
                                  value: _formatTime(range.to),
                                  onTap: () => _selectTime(
                                    context,
                                    dayIndex: dayIndex,
                                    rangeIndex: rangeIndex,
                                    from: false,
                                  ),
                                ),
                              ),
                            ],
                          ),
                        ],
                      ),
                    );
                  }),
                  SizedBox(
                    width: double.infinity,
                    height: 57,
                    child: ElevatedButton(
                      onPressed: () => controller.addRange(dayIndex),
                      style: ElevatedButton.styleFrom(
                        backgroundColor: primary,
                        foregroundColor: Colors.white,
                        elevation: 2,
                        shadowColor: Colors.black26,
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
                      ),
                      child: const Text(
                        '+ إضافة فترة زمنية أخرى',
                        textDirection: TextDirection.rtl,
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 17,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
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

  Widget _buildSaveButton(BuildContext context) {
    return SizedBox(
      width: double.infinity,
      height: 57,
      child: ElevatedButton(
        onPressed: () {
          Navigator.pushAndRemoveUntil(
            context,
            MaterialPageRoute(builder: (context) => const HomeScreen()),
            (route) => false,
          );
        },
        style: ElevatedButton.styleFrom(
          backgroundColor: primary,
          foregroundColor: Colors.white,
          elevation: 2,
          shadowColor: Colors.black26,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        ),
        child: const Text(
          'حفظ البيانات',
          textDirection: TextDirection.rtl,
          style: TextStyle(fontFamily: 'Tajawal', fontSize: 29 / 2, fontWeight: FontWeight.w700),
        ),
      ),
    );
  }
}
