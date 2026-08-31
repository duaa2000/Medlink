import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../controllers/postponing_appointment_controller.dart';
import '../../core/constants/app_colors.dart';
import '../../models/patient_appointment.dart';
import '../../widgets/date_pill_grid.dart';
import '../../widgets/notifications_bottom_sheet.dart';
import '../../widgets/time_pill_grid.dart';
import '../../widgets/toggle_section_card.dart';
import 'setting1.dart';

/// شاشة "تأجيل المواعيد" — لموعد مريض واحد (من قائمة خياراته)، أو لكل
/// مواعيد اليوم دفعة واحدة (من زر "تأجيل المواعيد" بالشاشة الرئيسية).
/// تبويبان أعلى الشاشة: "ليوم آخر" (screen_secrtary/Postponing_appointments.png)
/// و"لوقت آخر" (screen_secrtary/Postponing_appointments22.png) — نفس
/// الشاشة تتبدّل محتواها بينهما، وليستا شاشتين منفصلتين بالتنقّل.
class PostponingAppointmentsScreen extends StatefulWidget {
  const PostponingAppointmentsScreen({super.key, required this.appointments});

  final List<PatientAppointment> appointments;

  @override
  State<PostponingAppointmentsScreen> createState() =>
      _PostponingAppointmentsScreenState();
}

class _PostponingAppointmentsScreenState
    extends State<PostponingAppointmentsScreen> {
  late final PostponingAppointmentController controller = Get.put(
    PostponingAppointmentController(appointments: widget.appointments),
  );

  @override
  void dispose() {
    Get.delete<PostponingAppointmentController>();
    super.dispose();
  }

  void _handleSavePressed() {
    if (controller.save()) {
      Navigator.pop(context);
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
                child: SingleChildScrollView(
                  physics: const BouncingScrollPhysics(),
                  padding: const EdgeInsets.fromLTRB(20, 22, 20, 30),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      _buildModeTabs(),
                      const SizedBox(height: 22),
                      Obx(() {
                        return controller.mode.value == PostponeMode.day
                            ? _buildDayModeBody()
                            : _buildTimeOnlyModeBody();
                      }),
                      const SizedBox(height: 26),
                      _buildSaveButton(),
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

  // =========================================================================
  // Header (نفس نمط باقي الشاشات + سهم رجوع للرئيسية)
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
          BoxShadow(color: Color(0x25000000), blurRadius: 5, offset: Offset(0, 2)),
        ],
      ),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12),
        child: Row(
          children: [
            const Expanded(
              child: Padding(
                padding: EdgeInsets.only(right: 10),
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
            ),
            IconButton(
              onPressed: _openSettings,
              icon: const Icon(Icons.settings_outlined, color: AppColors.white, size: 26),
            ),
            IconButton(
              onPressed: () => showNotificationsSheet(context),
              icon: const Icon(
                Icons.notifications_none_rounded,
                color: AppColors.white,
                size: 26,
              ),
            ),
            IconButton(
              onPressed: () => Navigator.pop(context),
              icon: const Icon(Icons.arrow_back_rounded, color: AppColors.white, size: 26),
            ),
          ],
        ),
      ),
    );
  }

  // =========================================================================
  // تبويبا "ليوم آخر" / "لوقت آخر"
  // =========================================================================

  Widget _buildModeTabs() {
    return Obx(
      () => Row(
        children: [
          Expanded(
            child: _buildModeTabButton(
              label: 'ليوم آخر',
              icon: Icons.event_repeat_rounded,
              isActive: controller.mode.value == PostponeMode.day,
              onTap: () => controller.setMode(PostponeMode.day),
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: _buildModeTabButton(
              label: 'لوقت آخر',
              icon: Icons.event_repeat_rounded,
              isActive: controller.mode.value == PostponeMode.time,
              onTap: () => controller.setMode(PostponeMode.time),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildModeTabButton({
    required String label,
    required IconData icon,
    required bool isActive,
    required VoidCallback onTap,
  }) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(16),
      child: Container(
        height: 68,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: isActive ? AppColors.navyBlue : AppColors.white,
          borderRadius: BorderRadius.circular(16),
          border: isActive ? null : Border.all(color: const Color(0xFFD8E1E1)),
          boxShadow: const [
            BoxShadow(color: Color(0x18000000), blurRadius: 3, offset: Offset(0, 2)),
          ],
        ),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Icon(icon, size: 20, color: isActive ? AppColors.white : AppColors.navyBlue),
            const SizedBox(height: 4),
            Text(
              label,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 14,
                fontWeight: FontWeight.w700,
                color: isActive ? AppColors.white : AppColors.navyBlue,
              ),
            ),
          ],
        ),
      ),
    );
  }

  // =========================================================================
  // تبويب "ليوم آخر": تاريخ مطلوب دائمًا + وقت اختياري
  // =========================================================================

  Widget _buildDayModeBody() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Obx(
          () => ToggleSectionCard(
            title: 'اختر التاريخ',
            showSwitch: false,
            child: DatePillGrid(
              options: controller.dateOptions,
              selectedIndex: controller.selectedDateIndex.value,
              onSelect: controller.selectDate,
            ),
          ),
        ),
        const SizedBox(height: 22),
        Obx(
          () => ToggleSectionCard(
            title: 'اختر الوقت',
            enabled: controller.isTimeOptionalSectionEnabled.value,
            onToggle: controller.toggleTimeOptionalSection,
            errorText: controller.timeError.value,
            child: Obx(
              () => TimePillGrid(
                options: PostponingAppointmentController.timeOptions,
                selectedIndex: controller.selectedTimeIndexForDay.value,
                onSelect: controller.selectTimeForDay,
              ),
            ),
          ),
        ),
        Obx(() {
          final error = controller.dateError.value;
          if (error == null || error.isEmpty) return const SizedBox.shrink();
          return Padding(
            padding: const EdgeInsetsDirectional.only(top: 6, start: 4),
            child: Text(
              error,
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.right,
              style: const TextStyle(
                color: Color(0xFFD32F2F),
                fontSize: 12,
                fontWeight: FontWeight.w600,
              ),
            ),
          );
        }),
      ],
    );
  }

  // =========================================================================
  // تبويب "لوقت آخر": وقت فقط، مطلوب دائمًا
  // =========================================================================

  Widget _buildTimeOnlyModeBody() {
    return Obx(
      () => ToggleSectionCard(
        title: 'اختر الوقت',
        showSwitch: false,
        errorText: controller.timeError.value,
        child: Obx(
          () => TimePillGrid(
            options: PostponingAppointmentController.timeOptions,
            selectedIndex: controller.selectedTimeIndexOnly.value,
            onSelect: controller.selectTimeOnly,
          ),
        ),
      ),
    );
  }

  // =========================================================================
  // Save Button
  // =========================================================================

  Widget _buildSaveButton() {
    return SizedBox(
      width: double.infinity,
      height: 57,
      child: ElevatedButton(
        onPressed: _handleSavePressed,
        style: ElevatedButton.styleFrom(
          backgroundColor: AppColors.navyBlue,
          foregroundColor: AppColors.white,
          elevation: 2,
          shadowColor: Colors.black26,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        ),
        child: const Text(
          'حفظ',
          style: TextStyle(fontFamily: 'Tajawal', fontSize: 17, fontWeight: FontWeight.w700),
        ),
      ),
    );
  }
}
