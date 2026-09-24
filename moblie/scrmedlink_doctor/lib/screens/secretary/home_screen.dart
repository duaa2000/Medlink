import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../controllers/home_controller.dart';
import '../../controllers/notifications_controller.dart';
import '../../core/constants/app_colors.dart';
import '../../models/queue_visit.dart';
import '../../widgets/appointment_list_item.dart';
import '../../widgets/notifications_bottom_sheet.dart';
import 'add_patient.dart';
import 'login_screen.dart';
import 'postponing_appointments.dart';
import 'setting1.dart';
import 'table_appointments.dart';

/// الشاشة الرئيسية — مقادة بالكامل من الخادم (STAFF_API_DOCS §7).
///
/// حالات العرض تُشتق من حالة الجلسة والطابور كما يرسلهما الخادم:
/// لا جلسة اليوم / طابور فارغ / قبل البدء / جلسة جارية بمريض حالي /
/// **الغرفة شاغرة** (بعد "لم يحضر" تحديدًا — راجع [_buildRoomFreeCard]).
class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key});

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  HomeController get controller => Get.find<HomeController>();

  @override
  void initState() {
    super.initState();
    controller.load();
  }

  // ===========================================================================
  // التنقّل
  // ===========================================================================

  void _openSettings() {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const GeneralSettingsScreen()),
    );
  }

  Future<void> _openAddPatient() async {
    await Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const AddPatientScreen()),
    );
    // الموعد الجديد يُنشأ على الخادم، فالطابور يُقرأ من جديد بعد العودة.
    await controller.load();
  }

  void _openTableAppointments() {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const TableAppointmentsScreen()),
    );
  }

  /// تأجيل موعد بعينه — يُفتَح مُحدَّدًا مسبقًا، تمامًا كرابط
  /// `?visit=<id>&date=<today>` في لوحة الويب.
  Future<void> _openPostponeScreen(QueueVisit visit) async {
    await Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) => PostponingAppointmentsScreen(
          initialSourceDate: controller.today.value,
          preselectedVisitId: visit.id,
        ),
      ),
    );
    await controller.load();
  }

  /// "تأجيل المواعيد" من صف الأزرار — بلا تحديد مسبق، مطابقة لرابط الشريط
  /// الجانبي في لوحة الويب (`route('staff.postpone')` بلا معاملات): تفتح
  /// الشاشة على يوم اليوم وتختار الموظفة المواعيد بنفسها من القائمة.
  Future<void> _openPostponeMenuScreen() async {
    await Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) =>
            PostponingAppointmentsScreen(initialSourceDate: controller.today.value),
      ),
    );
    await controller.load();
  }

  // ===========================================================================
  // الحوارات
  // ===========================================================================

  /// الإلغاء يتطلب سببًا نصيًا يرسله الخادم كحقل مطلوب (§8.2)، فالحوار
  /// يجمعه ولا يسمح بالمتابعة بدونه.
  Future<void> _confirmCancel(QueueVisit visit) async {
    final reasonController = TextEditingController();
    final reason = await showDialog<String>(
      context: context,
      builder: (dialogContext) {
        return Directionality(
          textDirection: TextDirection.rtl,
          child: StatefulBuilder(
            builder: (context, setDialogState) {
              final canSubmit = reasonController.text.trim().isNotEmpty;
              return AlertDialog(
                title: const Text('إلغاء الموعد'),
                content: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text('إلغاء موعد ${visit.patientName} نهائيًا.'),
                    const SizedBox(height: 14),
                    TextField(
                      controller: reasonController,
                      textDirection: TextDirection.rtl,
                      maxLength: 255,
                      onChanged: (_) => setDialogState(() {}),
                      decoration: const InputDecoration(
                        labelText: 'سبب الإلغاء (مطلوب)',
                        hintText: 'مثال: المريض اعتذر عن الحضور',
                      ),
                    ),
                  ],
                ),
                actions: [
                  TextButton(
                    onPressed: () => Navigator.pop(dialogContext),
                    child: const Text('تراجع'),
                  ),
                  TextButton(
                    onPressed: canSubmit
                        ? () => Navigator.pop(
                            dialogContext,
                            reasonController.text.trim(),
                          )
                        : null,
                    child: const Text(
                      'إلغاء الموعد',
                      style: TextStyle(color: Color(0xFFD32F2F)),
                    ),
                  ),
                ],
              );
            },
          ),
        );
      },
    );

    reasonController.dispose();
    if (reason != null) await controller.cancelVisit(visit, reason);
  }

  /// "معاينة الآن": إن كان هناك مريض قيد المعاينة يرفض الخادم الطلب ويُعيد
  /// اسمي المريضين، فنطلب تأكيدًا صريحًا لأن المتابعة **تُنهي معاينة
  /// الأول** (§8.1a).
  Future<void> _examineNow(QueueVisit visit) async {
    final conflict = await controller.examineNow(visit);
    if (conflict == null || !mounted) return;

    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) {
        return Directionality(
          textDirection: TextDirection.rtl,
          child: AlertDialog(
            title: const Text('يوجد مريض قيد المعاينة'),
            content: Text(
              'المتابعة ستُنهي معاينة ${conflict.currentPatientName} '
              'وتبدأ معاينة ${conflict.targetPatientName}.',
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, false),
                child: const Text('تراجع'),
              ),
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, true),
                child: const Text('إنهاء والبدء'),
              ),
            ],
          ),
        );
      },
    );

    if (confirmed == true) {
      await controller.examineNow(visit, confirmEndCurrent: true);
    }
  }

  /// تسجيل الخروج بتأكيد: الإجراء يُبطل الجلسة على الخادم ويُعيد الموظفة
  /// لشاشة الدخول، فالضغط الخاطئ عليه مكلف.
  Future<void> _confirmLogout() async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) {
        return Directionality(
          textDirection: TextDirection.rtl,
          child: AlertDialog(
            title: const Text('تسجيل الخروج'),
            content: const Text('سيتم إنهاء الجلسة والعودة لشاشة تسجيل الدخول.'),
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
    await controller.logout();

    // إزالة كل الشاشات السابقة: العودة للخلف بعد الخروج يجب ألا تُظهر
    // طابور الجلسة المنتهية.
    navigator.pushAndRemoveUntil(
      MaterialPageRoute(builder: (context) => const LoginScreen()),
      (route) => false,
    );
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
                  if (controller.isLoading.value) {
                    return const Center(child: CircularProgressIndicator());
                  }
                  return RefreshIndicator(
                    onRefresh: controller.load,
                    child: SingleChildScrollView(
                      physics: const AlwaysScrollableScrollPhysics(
                        parent: BouncingScrollPhysics(),
                      ),
                      padding: const EdgeInsets.fromLTRB(16, 24, 16, 30),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          _buildSummaryLine(),
                          const SizedBox(height: 20),
                          _buildThreeButtonsRow(),
                          const SizedBox(height: 20),
                          ..._buildBodyForState(),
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

  List<Widget> _buildBodyForState() {
    final loadError = controller.loadError.value;
    if (loadError != null && loadError.isNotEmpty) {
      return [_buildMessageCard(loadError, withRetry: true)];
    }
    if (!controller.hasSession) {
      return [_buildMessageCard('لا يوجد دوام مسجَّل لهذا اليوم.')];
    }

    return [
      _buildSessionControls(),
      _buildActionError(),
      if (controller.currentPatient.value != null) ...[
        const SizedBox(height: 4),
        _buildSectionTitle('المريض الحالي'),
        const SizedBox(height: 10),
        _buildCurrentPatientCard(controller.currentPatient.value!),
        const SizedBox(height: 24),
      ] else if (controller.isRoomFree) ...[
        const SizedBox(height: 4),
        _buildRoomFreeCard(),
        const SizedBox(height: 24),
      ],
      if (controller.visits.isEmpty)
        _buildEmptyAppointmentsCard()
      else ...[
        _buildSectionTitle('قائمة المواعيد'),
        const SizedBox(height: 10),
        _buildQueueSearch(),
        const SizedBox(height: 11),
        _buildQueueList(),
      ],
    ];
  }

  // ===========================================================================
  // الترويسة وسطر الملخّص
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
          BoxShadow(color: Color(0x25000000), blurRadius: 5, offset: Offset(0, 2)),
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
              onPressed: _confirmLogout,
              padding: EdgeInsets.zero,
              constraints: const BoxConstraints(minWidth: 40, minHeight: 40),
              tooltip: 'تسجيل الخروج',
              icon: const Icon(
                Icons.logout_rounded,
                color: AppColors.white,
                size: 25,
              ),
            ),
            IconButton(
              onPressed: _openSettings,
              padding: EdgeInsets.zero,
              constraints: const BoxConstraints(minWidth: 40, minHeight: 40),
              icon: const Icon(Icons.settings_outlined, color: AppColors.white, size: 27),
            ),
            Obx(() {
              // تنبيه محلي لِما وصل بعد آخر فتح للقائمة على هذا الجهاز —
              // لا حالة قراءة على الخادم (§9.3).
              final hasNotifications =
                  Get.find<NotificationsController>().hasUnseen;
              return Stack(
                clipBehavior: Clip.none,
                children: [
                  IconButton(
                    onPressed: () => showNotificationsSheet(context),
                    padding: EdgeInsets.zero,
                    constraints: const BoxConstraints(minWidth: 40, minHeight: 40),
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
                      child: CircleAvatar(radius: 5, backgroundColor: Color(0xFFFF5252)),
                    ),
                ],
              );
            }),
          ],
        ),
      ),
    );
  }

  Widget _buildSummaryLine() {
    // Directionality هنا rtl، وstart/end معكوسان عن الشكل المرئي:
    // start == يمين الشاشة، وهو ما يطابق نصًّا يمينيّ المحاذاة.
    return Column(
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
        const SizedBox(height: 8),
        Row(
          children: [
            _buildFigure('إجمالي المواعيد', '${controller.totalBooked}'),
            const SizedBox(width: 10),
            _buildFigure('تمت معاينتهم', '${controller.completedCount}'),
          ],
        ),
      ],
    );
  }

  /// رقمان متجاوران بنفس ما تعرضه لوحة الويب في شريط الملخص.
  Widget _buildFigure(String label, String value) {
    return Expanded(
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 12),
        decoration: BoxDecoration(
          color: AppColors.white,
          borderRadius: BorderRadius.circular(12),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              label,
              textDirection: TextDirection.rtl,
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 12,
                color: AppColors.darkGray,
              ),
            ),
            const SizedBox(height: 2),
            Text(
              value,
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 20,
                fontWeight: FontWeight.w800,
                color: AppColors.navyBlue,
              ),
            ),
          ],
        ),
      ),
    );
  }

  /// بحث باسم المريض داخل الطابور — عرض فقط، لا يمسّ ترتيب الخادم.
  Widget _buildQueueSearch() {
    return Container(
      height: 46,
      padding: const EdgeInsets.symmetric(horizontal: 14),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(12),
      ),
      child: Row(
        children: [
          const Icon(Icons.search_rounded, size: 20, color: AppColors.darkGray),
          const SizedBox(width: 8),
          Expanded(
            child: TextField(
              textDirection: TextDirection.rtl,
              onChanged: controller.setSearchQuery,
              style: const TextStyle(fontFamily: 'Tajawal', fontSize: 14),
              decoration: const InputDecoration(
                border: InputBorder.none,
                isDense: true,
                hintText: 'ابحث باسم المريض',
                hintTextDirection: TextDirection.rtl,
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildSectionTitle(String title) {
    return Align(
      alignment: Alignment.centerRight,
      child: Text(
        title,
        textDirection: TextDirection.rtl,
        style: const TextStyle(
          fontFamily: 'Tajawal',
          fontSize: 20,
          fontWeight: FontWeight.w700,
          color: AppColors.navyBlue,
        ),
      ),
    );
  }

  // ===========================================================================
  // أزرار الإجراءات الثلاثة
  // ===========================================================================

  Widget _buildThreeButtonsRow() {
    return Row(
      children: [
        Expanded(
          child: _HomeActionButton(
            icon: Icons.calendar_month_rounded,
            label: 'جدول المواعيد',
            onTap: _openTableAppointments,
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: _HomeActionButton(
            icon: Icons.schedule_send_rounded,
            label: 'تأجيل المواعيد',
            onTap: _openPostponeMenuScreen,
          ),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: _HomeActionButton(
            icon: Icons.person_add_alt_1_rounded,
            label: 'إضافة مريض',
            onTap: _openAddPatient,
          ),
        ),
      ],
    );
  }

  // ===========================================================================
  // أزرار الجلسة: البدء (بـcan_start من الخادم) والإيقاف/الاستئناف
  // ===========================================================================

  Widget _buildSessionControls() {
    final session = controller.session.value!;
    final busy = controller.isBusy.value;

    if (!session.isStarted) {
      final plannedStart = session.plannedStartAt;
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SizedBox(
            height: 54,
            child: ElevatedButton(
              // التفعيل من can_start حصرًا: الخادم يملك توقيت العيادة
              // ويرفض البدء المبكر بـ422 (§7.8).
              onPressed: (!session.canStart || busy)
                  ? null
                  : controller.startSession,
              style: ElevatedButton.styleFrom(
                backgroundColor: AppColors.navyBlue,
                foregroundColor: AppColors.white,
                disabledBackgroundColor: AppColors.navyBlue.withValues(alpha: 0.4),
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
              ),
              child: busy
                  ? const SizedBox(
                      width: 22,
                      height: 22,
                      child: CircularProgressIndicator(
                        strokeWidth: 2.4,
                        valueColor: AlwaysStoppedAnimation<Color>(Colors.white),
                      ),
                    )
                  : const Text(
                      'ابدأ باستقبال المواعيد',
                      style: TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 16,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
            ),
          ),
          if (!session.canStart && plannedStart != null)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text(
                'يبدأ الدوام المخطط الساعة ${_formatClock(plannedStart)}',
                textDirection: TextDirection.rtl,
                textAlign: TextAlign.center,
                style: const TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 12,
                  color: AppColors.darkGray,
                ),
              ),
            ),
          // التأخير الذي يراه المرضى أنفسهم، بخطوات 5 دقائق من الخادم (§7.8).
          if (session.delayMinutes > 0)
            Padding(
              padding: const EdgeInsets.only(top: 6),
              child: Text(
                'الطبيب متأخر ${session.delayMinutes} دقيقة',
                textDirection: TextDirection.rtl,
                textAlign: TextAlign.center,
                style: const TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                  color: Color(0xFFB26A00),
                ),
              ),
            ),
          const SizedBox(height: 18),
        ],
      );
    }

    final startedAt = session.actualStartedAt;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Expanded(
              child: Text(
                startedAt == null
                    ? 'الجلسة جارية'
                    : 'بدأت الجلسة ${_formatClock(startedAt)}',
                textDirection: TextDirection.rtl,
                style: const TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 14,
                  fontWeight: FontWeight.w700,
                  color: AppColors.dark1Green,
                ),
              ),
            ),
            TextButton.icon(
              onPressed: busy
                  ? null
                  : (session.isPaused
                        ? controller.resumeSession
                        : controller.pauseSession),
              icon: Icon(
                session.isPaused
                    ? Icons.play_arrow_rounded
                    : Icons.pause_rounded,
                size: 20,
              ),
              label: Text(
                session.isPaused ? 'استئناف' : 'إيقاف مؤقت',
                style: const TextStyle(fontFamily: 'Tajawal', fontSize: 13),
              ),
            ),
          ],
        ),
        if (session.isPaused)
          const Padding(
            padding: EdgeInsets.only(bottom: 6),
            child: Text(
              'الجلسة متوقفة مؤقتًا — لا تُقبل حجوزات جديدة حتى الاستئناف.',
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 12,
                color: Color(0xFFB26A00),
              ),
            ),
          ),
        const SizedBox(height: 10),
      ],
    );
  }

  static String _formatClock(DateTime time) {
    final hour = time.hour % 12 == 0 ? 12 : time.hour % 12;
    final minute = time.minute.toString().padLeft(2, '0');
    final period = time.hour < 12 ? 'ص' : 'م';
    return '$period ${hour.toString().padLeft(2, '0')}:$minute';
  }

  Widget _buildActionError() {
    final message = controller.actionError.value;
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
  }

  // ===========================================================================
  // البطاقات
  // ===========================================================================

  Widget _buildMessageCard(String message, {bool withRetry = false}) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(vertical: 40, horizontal: 24),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(16),
      ),
      child: Column(
        children: [
          Text(
            message,
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.center,
            style: const TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 15,
              fontWeight: FontWeight.w600,
              color: Color(0xFF3D3D3D),
            ),
          ),
          if (withRetry) ...[
            const SizedBox(height: 16),
            ElevatedButton(
              onPressed: controller.load,
              style: ElevatedButton.styleFrom(backgroundColor: AppColors.navyBlue),
              child: const Text(
                'إعادة المحاولة',
                style: TextStyle(color: Colors.white),
              ),
            ),
          ],
        ],
      ),
    );
  }

  /// تظهر بعد "لم يحضر": الخادم يُفرغ الغرفة عمدًا بلا إدخال تلقائي لأحد،
  /// لأن اختيار التالي في هذه الحالة قرار الموظفة لا قرار الترتيب (§8.1).
  /// بدون هذه البطاقة يبدو الطابور متوقفًا بلا سبب ظاهر.
  Widget _buildRoomFreeCard() {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.fromLTRB(16, 18, 16, 18),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: const Color(0xFFD4DDDD)),
      ),
      child: Column(
        children: [
          const Icon(Icons.meeting_room_outlined, size: 34, color: AppColors.dark1Green),
          const SizedBox(height: 10),
          const Text(
            'لا يوجد مريض قيد المعاينة',
            textDirection: TextDirection.rtl,
            style: TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 16,
              fontWeight: FontWeight.w800,
              color: AppColors.navyBlue,
            ),
          ),
          const SizedBox(height: 6),
          const Text(
            'اختر المريض التالي من القائمة بالضغط على "معاينة الآن".',
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.center,
            style: TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 13,
              color: Color(0xFF686868),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildEmptyAppointmentsCard() {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(vertical: 60, horizontal: 24),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(16),
        boxShadow: const [
          BoxShadow(color: Color(0x35000000), blurRadius: 3, offset: Offset(0, 3)),
        ],
      ),
      child: Column(
        children: [
          Icon(Icons.group_outlined, size: 62, color: Colors.grey.shade300),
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
          const Text(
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
        ],
      ),
    );
  }

  Widget _buildCurrentPatientCard(QueueVisit patient) {
    final busy = controller.isBusy.value;

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.fromLTRB(14, 12, 16, 12),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: const Color(0xFFD4DDDD)),
        boxShadow: const [
          BoxShadow(color: Color(0x18000000), blurRadius: 2, offset: Offset(0, 1)),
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
                    patient.patientName,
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
              const Icon(Icons.person_outline_rounded, color: AppColors.dark1Green, size: 27),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            patient.patientPhone,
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
                    // إنهاء المعاينة يُدخل المريض التالي تلقائيًا على
                    // الخادم — لا إجراء إضافي من الواجهة (§8.1).
                    child: TextButton(
                      onPressed: busy ? null : controller.completeCurrent,
                      style: TextButton.styleFrom(foregroundColor: AppColors.white),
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
                    onPressed: busy ? null : () => _openPostponeScreen(patient),
                    style: OutlinedButton.styleFrom(
                      foregroundColor: AppColors.navyBlue,
                      side: const BorderSide(color: Color(0xFFD4DDDD)),
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(16),
                      ),
                    ),
                    child: const Text(
                      'تأجيل',
                      style: TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 15,
                        fontWeight: FontWeight.w700,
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
                    onPressed: busy ? null : controller.markCurrentAsNoShow,
                    style: OutlinedButton.styleFrom(
                      foregroundColor: AppColors.navyBlue,
                      side: const BorderSide(color: Color(0xFFD4DDDD)),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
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

  /// الترتيب كما أرسله الخادم حرفيًا (`internal_queue_number` تصاعديًا).
  /// لا سحب لإعادة الترتيب: لا يوجد endpoint لذلك، والتوثيق يمنع أن يحسب
  /// العميل ترتيب الطابور محليًا (§7.3).
  Widget _buildQueueList() {
    final items = controller.filteredQueue;

    if (items.isEmpty) {
      return Padding(
        padding: const EdgeInsets.symmetric(vertical: 12),
        child: Text(
          controller.searchQuery.value.trim().isEmpty
              ? 'لا يوجد مرضى آخرون في القائمة حاليًا.'
              : 'لا نتائج مطابقة للبحث.',
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.center,
          style: const TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 13,
            color: AppColors.darkGray,
          ),
        ),
      );
    }

    return Column(
      children: [
        for (final visit in items)
          Padding(
            padding: const EdgeInsets.only(bottom: 11),
            child: AppointmentListItem(
              visit: visit,
              onExamineNow: () => _examineNow(visit),
              onPostpone: () => _openPostponeScreen(visit),
              onCancel: () => _confirmCancel(visit),
            ),
          ),
      ],
    );
  }
}

// =============================================================================
// زر من الأزرار الثلاثة — أبيض دومًا، ويتحوّل للأخضر أثناء لمسه فعليًا
// (تغذية راجعة لمسّية بدل موجة Material الرمادية)، ويعود أبيض فور رفع
// الإصبع أو إلغاء اللمس.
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
            BoxShadow(color: Color(0x25000000), blurRadius: 3, offset: Offset(0, 2)),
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
