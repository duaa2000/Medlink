import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../controllers/home_controller.dart';
import '../../controllers/notifications_controller.dart';
import '../../core/constants/app_colors.dart';
import '../../models/patient_appointment.dart';
import '../../widgets/appointment_list_item.dart';
import '../../widgets/notifications_bottom_sheet.dart';
import 'add_patient.dart';
import 'postponing_appointments.dart';
import 'setting1.dart';
import 'table_appointments.dart';

/// الشاشة الرئيسية. لها 3 حالات عرض بحسب [HomeController] (وليست 3 شاشات
/// منفصلة تُفتح بالتنقّل — التصاميم الثلاث في screen_secrtary هي نفس
/// الشاشة في 3 حالات مختلفة):
/// 1. لا يوجد مرضى بعد (home_screen.jpg) → [_buildEmptyBody].
/// 2. يوجد مرضى، لكن لم يُضغَط "ابدأ استقبال المواعيد" بعد (home_screen3.jpg)
///    → [_buildQueueBody].
/// 3. بدأ الاستقبال، هناك مريض حالي (home_screen1.jpg) → [_buildActiveSessionBody].
class HomeScreen extends StatelessWidget {
  const HomeScreen({super.key});

  HomeController get controller => Get.find<HomeController>();

  void _openSettings(BuildContext context) {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const GeneralSettingsScreen()),
    );
  }

  void _openAddPatient(BuildContext context) {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const AddPatientScreen()),
    );
  }

  void _openTableAppointments(BuildContext context) {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const TableAppointmentsScreen()),
    );
  }

  void _openPostponeScreen(BuildContext context, PatientAppointment patient) {
    Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) =>
            PostponingAppointmentsScreen(appointments: [patient]),
      ),
    );
  }

  /// زر "تأجيل المواعيد" بالشاشة الرئيسية: يؤجّل كل مواعيد اليوم دفعة
  /// واحدة (بخلاف تأجيل موعد فرد واحد من قائمة خيارات المريض).
  void _openBulkPostponeScreen(BuildContext context) {
    Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) =>
            PostponingAppointmentsScreen(appointments: controller.todaysQueue),
      ),
    );
  }

  Future<void> _confirmCancel(
    BuildContext context,
    PatientAppointment patient,
  ) async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) {
        return Directionality(
          textDirection: TextDirection.rtl,
          child: AlertDialog(
            title: const Text('إلغاء الموعد', textDirection: TextDirection.rtl),
            content: Text(
              'هل أنت متأكد من إلغاء موعد ${patient.name} نهائيًا؟',
              textDirection: TextDirection.rtl,
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, false),
                child: const Text('تراجع'),
              ),
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, true),
                child: const Text(
                  'إلغاء الموعد',
                  style: TextStyle(color: Color(0xFFD32F2F)),
                ),
              ),
            ],
          ),
        );
      },
    );

    if (confirmed == true) controller.cancelAppointment(patient);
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
              _buildHeader(context),
              Expanded(
                child: Obx(() {
                  // فارغة/قائمة يومية بحسب مواعيد اليوم فقط، لا كل المواعيد
                  // بكل التواريخ (راجع HomeController.todaysQueue).
                  if (controller.todaysQueue.isEmpty) {
                    return _buildEmptyBody(context);
                  }
                  if (!controller.sessionStarted.value) {
                    return _buildQueueBody(context);
                  }
                  return _buildActiveSessionBody(context);
                }),
              ),
            ],
          ),
        ),
      ),
    );
  }

  // =========================================================================
  // Header (مشترك بين الحالات الثلاث)
  // =========================================================================

  Widget _buildHeader(BuildContext context) {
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
        padding: const EdgeInsets.symmetric(horizontal: 22),
        child: Row(
          children: [
            const Expanded(
              child: Text(
                'الرئيسية',
                textDirection: TextDirection.rtl,
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 30,
                  fontWeight: FontWeight.w800,
                  color: AppColors.white,
                ),
              ),
            ),
            IconButton(
              onPressed: () => _openSettings(context),
              padding: EdgeInsets.zero,
              constraints: const BoxConstraints(minWidth: 40, minHeight: 40),
              icon: const Icon(
                Icons.settings_outlined,
                color: AppColors.white,
                size: 27,
              ),
            ),
            Obx(() {
              final hasNotifications =
                  Get.find<NotificationsController>().items.isNotEmpty;
              return Stack(
                clipBehavior: Clip.none,
                children: [
                  IconButton(
                    onPressed: () => showNotificationsSheet(context),
                    padding: EdgeInsets.zero,
                    constraints: const BoxConstraints(
                      minWidth: 40,
                      minHeight: 40,
                    ),
                    icon: const Icon(
                      Icons.notifications_none_rounded,
                      color: AppColors.white,
                      size: 27,
                    ),
                  ),
                  if (hasNotifications)
                    const Positioned(
                      top: 6,
                      left: 6,
                      child: CircleAvatar(
                        radius: 5,
                        backgroundColor: Color(0xFFFF5252),
                      ),
                    ),
                ],
              );
            }),
          ],
        ),
      ),
    );
  }

  // =========================================================================
  // سطر التاريخ + إجمالي المواعيد (مشتق من عدد المرضى فعليًا، محدَّث تلقائيًا)
  // =========================================================================

  Widget _buildSummaryLine() {
    return Obx(
      () => Column(
        // Directionality.of(context) هنا rtl (راجع build) — start/end
        // بالإنجليزية معكوسة عن الشكل المرئي: end == يسار الشاشة، start ==
        // يمينها. النصان أدناه RTL بالفعل (textAlign.right)؛ الخطأ السابق
        // (end) كان يضع الكتلة نفسها يسار الشاشة رغم أن نصها يمينيّ.
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            controller.dateLabel,
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.right,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 14,
              fontWeight: FontWeight.w500,
              color: AppColors.navyBlue,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            'إجمالي المواعيد المحجوزة: ${controller.totalBooked} مريض',
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.right,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 17,
              fontWeight: FontWeight.w500,
              color: AppColors.navyBlue,
            ),
          ),
        ],
      ),
    );
  }

  // =========================================================================
  // صف الأزرار الثلاثة (جدول المواعيد / تأجيل المواعيد / إضافة مريض) —
  // يُستخدم في حالتي "فارغة" و"قائمة قبل البدء".
  // =========================================================================

  Widget _buildThreeButtonsRow(BuildContext context) {
    return Row(
      children: [
        Expanded(
          child: _HomeActionButton(
            icon: Icons.calendar_month_rounded,
            label: 'جدول المواعيد',
            onTap: () => _openTableAppointments(context),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: _HomeActionButton(
            icon: Icons.schedule_send_rounded,
            label: 'تأجيل المواعيد',
            onTap: () => _openBulkPostponeScreen(context),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: _HomeActionButton(
            icon: Icons.person_add_alt_1_rounded,
            label: 'إضافة مريض',
            onTap: () => _openAddPatient(context),
          ),
        ),
      ],
    );
  }

  // =========================================================================
  // 1) الحالة الفارغة — لا يوجد مرضى (home_screen.jpg)
  // =========================================================================

  Widget _buildEmptyBody(BuildContext context) {
    return SingleChildScrollView(
      physics: const BouncingScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 24, 16, 30),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          _buildSummaryLine(),
          const SizedBox(height: 20),
          _buildThreeButtonsRow(context),
          const SizedBox(height: 30),
          _buildEmptyAppointmentsCard(),
        ],
      ),
    );
  }

  Widget _buildEmptyAppointmentsCard() {
    return Container(
      width: double.infinity,
      height: 470,
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(16),
        boxShadow: const [
          BoxShadow(
            color: Color(0x35000000),
            blurRadius: 3,
            offset: Offset(0, 3),
          ),
        ],
      ),
      child: Column(
        children: [
          const SizedBox(height: 104),
          SizedBox(
            width: 90,
            height: 70,
            child: Stack(
              alignment: Alignment.center,
              children: [
                Icon(
                  Icons.group_outlined,
                  size: 62,
                  color: Colors.grey.shade300,
                ),
                Positioned(
                  right: 2,
                  top: 17,
                  child: Container(
                    width: 28,
                    height: 28,
                    color: AppColors.white,
                    alignment: Alignment.center,
                    child: Icon(
                      Icons.close_rounded,
                      size: 29,
                      color: Colors.grey.shade700,
                    ),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 24),
          const Text(
            'لا يوجد مرضى',
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.center,
            style: TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 20,
              fontWeight: FontWeight.w800,
              color: Color(0xFF202020),
            ),
          ),
          const SizedBox(height: 9),
          const Padding(
            padding: EdgeInsets.symmetric(horizontal: 45),
            child: Text(
              'قائمة الانتظار فارغة حالياً، يمكنك إضافة مريض '
              'جديد أو مراجعة المواعيد القادمة.',
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.center,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 13,
                height: 1.8,
                fontWeight: FontWeight.w400,
                color: Color(0xFF686868),
              ),
            ),
          ),
        ],
      ),
    );
  }

  // =========================================================================
  // 2) يوجد مرضى، الاستقبال لم يبدأ بعد (home_screen3.jpg)
  // =========================================================================

  Widget _buildQueueBody(BuildContext context) {
    return SingleChildScrollView(
      physics: const BouncingScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 24, 16, 30),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          _buildSummaryLine(),
          const SizedBox(height: 20),
          _buildThreeButtonsRow(context),
          const SizedBox(height: 22),
          SizedBox(
            width: double.infinity,
            height: 54,
            child: ElevatedButton(
              onPressed: controller.startReceiving,
              style: ElevatedButton.styleFrom(
                backgroundColor: AppColors.navyBlue,
                foregroundColor: AppColors.white,
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(16),
                ),
              ),
              child: const Text(
                'ابدأ باستقبال المواعيد',
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 16,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ),
          ),
          const SizedBox(height: 24),
          const Align(
            alignment: Alignment.centerRight,
            child: Text(
              'قائمة المواعيد',
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 20,
                fontWeight: FontWeight.w700,
                color: AppColors.navyBlue,
              ),
            ),
          ),
          const SizedBox(height: 11),
          Obx(() => _buildReorderableQueue(context, numberOffset: 1)),
        ],
      ),
    );
  }

  // =========================================================================
  // 3) بدأ الاستقبال — يوجد مريض حالي (home_screen1.jpg)
  // =========================================================================

  Widget _buildActiveSessionBody(BuildContext context) {
    final current = controller.currentPatient;

    return SingleChildScrollView(
      physics: const BouncingScrollPhysics(),
      padding: const EdgeInsets.fromLTRB(16, 24, 16, 30),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          _buildSummaryLine(),
          const SizedBox(height: 20),
          _buildThreeButtonsRow(context),
          const SizedBox(height: 24),
          if (current != null) ...[
            const Align(
              alignment: Alignment.centerRight,
              child: Text(
                'المريض الحالي',
                textDirection: TextDirection.rtl,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 20,
                  fontWeight: FontWeight.w700,
                  color: AppColors.navyBlue,
                ),
              ),
            ),
            const SizedBox(height: 10),
            _buildCurrentPatientCard(current),
            const SizedBox(height: 24),
          ],
          const Align(
            alignment: Alignment.centerRight,
            child: Text(
              'قائمة المواعيد',
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 20,
                fontWeight: FontWeight.w700,
                color: AppColors.navyBlue,
              ),
            ),
          ),
          const SizedBox(height: 11),
          Obx(() => _buildReorderableQueue(context, numberOffset: 2)),
        ],
      ),
    );
  }

  Widget _buildCurrentPatientCard(PatientAppointment patient) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.fromLTRB(14, 12, 16, 12),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: const Color(0xFFD4DDDD)),
        boxShadow: const [
          BoxShadow(
            color: Color(0x18000000),
            blurRadius: 2,
            offset: Offset(0, 1),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            textDirection: TextDirection.rtl,
            children: [
              Expanded(
                child: Padding(
                  padding: const EdgeInsets.only(left: 8),
                  child: Text(
                    patient.name,
                    textAlign: TextAlign.right,
                    style: const TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 21,
                      fontWeight: FontWeight.w800,
                      color: AppColors.navyBlue,
                    ),
                  ),
                ),
              ),
              const Icon(
                Icons.person_outline_rounded,
                color: AppColors.dark1Green,
                size: 27,
              ),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            patient.phone,
            textAlign: TextAlign.right,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 17,
              fontWeight: FontWeight.w500,
              color: Color(0xFF3D3D3D),
            ),
          ),
          const SizedBox(height: 12),
          Row(
            children: [
              Expanded(
                child: SizedBox(
                  height: 52,
                  child: Container(
                    decoration: BoxDecoration(
                      gradient: const LinearGradient(
                        begin: Alignment.centerRight,
                        end: Alignment.centerLeft,
                        colors: [AppColors.dark1Green, AppColors.navyBlue],
                      ),
                      borderRadius: BorderRadius.circular(16),
                    ),
                    child: TextButton(
                      onPressed: controller.finishCurrentExamination,
                      style: TextButton.styleFrom(
                        foregroundColor: AppColors.white,
                      ),
                      child: const Text(
                        'انتهت المعاينة',
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 15,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
                  ),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: SizedBox(
                  height: 52,
                  child: OutlinedButton(
                    onPressed: controller.markCurrentAsNoShow,
                    style: OutlinedButton.styleFrom(
                      foregroundColor: AppColors.navyBlue,
                      side: const BorderSide(color: Color(0xFFD4DDDD)),
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(16),
                      ),
                    ),
                    child: const Text(
                      'لم يحضر',
                      style: TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 15,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  // =========================================================================
  // قائمة المواعيد القابلة لإعادة الترتيب بالسحب (مشتركة بين الحالتين 2 و3)
  // =========================================================================

  Widget _buildReorderableQueue(
    BuildContext context, {
    required int numberOffset,
  }) {
    final items = controller.remainingQueue;

    if (items.isEmpty) {
      return const Padding(
        padding: EdgeInsets.symmetric(vertical: 12),
        child: Text(
          'لا يوجد مرضى آخرون في القائمة حاليًا.',
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.center,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 13,
            color: AppColors.darkGray,
          ),
        ),
      );
    }

    return ReorderableListView.builder(
      shrinkWrap: true,
      physics: const NeverScrollableScrollPhysics(),
      itemCount: items.length,
      onReorder: controller.reorderRemaining,
      itemBuilder: (context, index) {
        final patient = items[index];
        return Padding(
          key: ObjectKey(patient),
          padding: const EdgeInsets.only(bottom: 11),
          child: AppointmentListItem(
            patient: patient,
            displayNumber: index + numberOffset,
            onPreview: () => controller.moveToCurrent(patient),
            onPostpone: () => _openPostponeScreen(context, patient),
            onCancel: () => _confirmCancel(context, patient),
          ),
        );
      },
    );
  }
}

// =============================================================================
// زر من الأزرار الثلاثة (جدول المواعيد / تأجيل المواعيد / إضافة مريض) —
// أبيض دومًا، ويتحوّل للأخضر فقط أثناء لمسه فعليًا (تغذية راجعة لمسّية بدل
// موجة Material الرمادية الافتراضية)، ويعود أبيض فور رفع الإصبع أو إلغاء
// اللمس. الثلاثة متطابقة الشكل الآن (لا تمييز "رئيسي/ثانوي" كما كان سابقًا).
// =============================================================================

class _HomeActionButton extends StatefulWidget {
  const _HomeActionButton({
    required this.icon,
    required this.label,
    required this.onTap,
  });

  final IconData icon;
  final String label;
  final VoidCallback onTap;

  @override
  State<_HomeActionButton> createState() => _HomeActionButtonState();
}

class _HomeActionButtonState extends State<_HomeActionButton> {
  bool _pressed = false;

  void _setPressed(bool value) {
    if (_pressed != value) setState(() => _pressed = value);
  }

  @override
  Widget build(BuildContext context) {
    final background = _pressed ? AppColors.dark1Green : AppColors.white;
    final foreground = _pressed ? AppColors.white : AppColors.navyBlue;

    return GestureDetector(
      behavior: HitTestBehavior.opaque,
      onTapDown: (_) => _setPressed(true),
      onTapCancel: () => _setPressed(false),
      onTapUp: (_) {
        _setPressed(false);
        widget.onTap();
      },
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 120),
        height: 85,
        alignment: Alignment.center,
        decoration: BoxDecoration(
          color: background,
          borderRadius: BorderRadius.circular(15),
          boxShadow: const [
            BoxShadow(
              color: Color(0x25000000),
              blurRadius: 3,
              offset: Offset(0, 2),
            ),
          ],
        ),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Icon(widget.icon, color: foreground, size: 26),
            const SizedBox(height: 6),
            Text(
              widget.label,
              textAlign: TextAlign.center,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 13,
                fontWeight: FontWeight.w700,
                color: foreground,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
