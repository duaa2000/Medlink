import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../controllers/notifications_controller.dart';
import '../../controllers/table_appointments_controller.dart';
import '../../core/constants/app_colors.dart';
import '../../core/utils/arabic_date.dart';
import '../../models/queue_visit.dart';
import '../../services/session_service.dart';
import '../../widgets/appointment_list_item.dart';
import 'postponing_appointments.dart';
import 'setting1.dart';

/// شاشة "جدول المواعيد" (screen_secrtary/table_appointments.jpg): تصفّح
/// مواعيد أي يوم (اليوم فما بعد فقط)، بحث باسم المريض، ونفس قائمة/قائمة
/// خيارات الموعد المستخدَمة بالرئيسية (AppointmentListItem المشتركة).
class TableAppointmentsScreen extends StatefulWidget {
  const TableAppointmentsScreen({super.key});

  @override
  State<TableAppointmentsScreen> createState() => _TableAppointmentsScreenState();
}

class _TableAppointmentsScreenState extends State<TableAppointmentsScreen> {
  final TableAppointmentsController controller = Get.put(TableAppointmentsController());

  @override
  void dispose() {
    Get.delete<TableAppointmentsController>();
    super.dispose();
  }

  void _openSettings() {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const GeneralSettingsScreen()),
    );
  }

  Future<void> _openPostponeScreen(QueueVisit visit) async {
    await Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) => PostponingAppointmentsScreen(
          initialSourceDate: controller.viewedDate.value,
          preselectedVisitId: visit.id,
        ),
      ),
    );
    await controller.load();
  }

  /// الإلغاء يتطلب سببًا نصيًا مطلوبًا على الخادم (§8.2).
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
    if (reason == null) return;

    await SessionService().cancelVisit(visit.id, reason);
    Get.find<NotificationsController>().addAppointmentCancelledNotification(
      patientName: visit.patientName,
      reason: reason,
    );
    await controller.load();
  }

  Future<void> _openDatePicker() async {
    final options = controller.selectableDates;

    final selected = await showModalBottomSheet<DateTime>(
      context: context,
      backgroundColor: Colors.transparent,
      isScrollControlled: true,
      builder: (sheetContext) {
        return Directionality(
          textDirection: TextDirection.rtl,
          child: Container(
            constraints: BoxConstraints(maxHeight: MediaQuery.of(sheetContext).size.height * 0.6),
            decoration: const BoxDecoration(
              color: AppColors.white,
              borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
            ),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                const SizedBox(height: 12),
                Container(
                  width: 40,
                  height: 4,
                  decoration: BoxDecoration(
                    color: AppColors.darkGray,
                    borderRadius: BorderRadius.circular(2),
                  ),
                ),
                const Padding(
                  padding: EdgeInsets.fromLTRB(20, 16, 20, 8),
                  child: Align(
                    alignment: Alignment.centerRight,
                    child: Text(
                      'اختر تاريخ',
                      style: TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 18,
                        fontWeight: FontWeight.w700,
                        color: AppColors.navyBlue,
                      ),
                    ),
                  ),
                ),
                if (options.isEmpty)
                  const Padding(
                    padding: EdgeInsets.all(32),
                    child: Text(
                      'لا توجد أيام مفعّلة في الجدول الأسبوعي حاليًا.',
                      textAlign: TextAlign.center,
                      style: TextStyle(fontFamily: 'Tajawal', fontSize: 14, color: AppColors.darkGray),
                    ),
                  )
                else
                  Flexible(
                    child: ListView.builder(
                      shrinkWrap: true,
                      padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 8),
                      itemCount: options.length,
                      itemBuilder: (context, index) {
                        final date = options[index];
                        return ListTile(
                          onTap: () => Navigator.pop(sheetContext, date),
                          title: Text(
                            ArabicDate.fullDate(date),
                            textAlign: TextAlign.right,
                            style: const TextStyle(
                              fontFamily: 'Tajawal',
                              fontSize: 15,
                              fontWeight: FontWeight.w600,
                              color: AppColors.navyBlue,
                            ),
                          ),
                        );
                      },
                    ),
                  ),
                const SizedBox(height: 12),
              ],
            ),
          ),
        );
      },
    );

    if (selected != null) controller.goToDate(selected);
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
                      _buildDateNavigationCard(),
                      const SizedBox(height: 14),
                      _buildDateActionsRow(),
                      const SizedBox(height: 18),
                      _buildSearchField(),
                      const SizedBox(height: 12),
                      _buildStatusFilters(),
                      const SizedBox(height: 22),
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
                      _buildAppointmentsList(),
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
  // Header — أيقونة الإعدادات (يسار)، العنوان، سهم الرجوع (يمين، كما في
  // التصميم: سهم يشير لليمين عند الحافة اليمنى، لا سهم يسار معتاد).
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
            IconButton(
              onPressed: () => Navigator.pop(context),
              icon: const Icon(Icons.arrow_forward_rounded, color: AppColors.white, size: 26),
            ),
            const Expanded(
              child: Text(
                'جدول المواعيد',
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
            IconButton(
              onPressed: _openSettings,
              icon: const Icon(Icons.settings_outlined, color: AppColors.white, size: 26),
            ),
          ],
        ),
      ),
    );
  }

  // =========================================================================
  // بطاقة تصفّح اليوم: > (التالي) ... التاريخ + عدد المواعيد ... < (السابق،
  // يظهر فقط بعد التحرك للأمام عن اليوم).
  // =========================================================================

  Widget _buildDateNavigationCard() {
    return Obx(
      () => Container(
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 10),
        decoration: BoxDecoration(
          color: AppColors.white,
          borderRadius: BorderRadius.circular(16),
          boxShadow: const [
            BoxShadow(color: Color(0x18000000), blurRadius: 3, offset: Offset(0, 2)),
          ],
        ),
        child: Row(
          children: [
            IconButton(
              onPressed: controller.goToNextDay,
              icon: const Icon(Icons.chevron_right_rounded, color: AppColors.navyBlue, size: 28),
            ),
            Expanded(
              child: Column(
                children: [
                  Text(
                    ArabicDate.fullDate(controller.viewedDate.value),
                    textDirection: TextDirection.rtl,
                    style: const TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 17,
                      fontWeight: FontWeight.w700,
                      color: AppColors.navyBlue,
                    ),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    '${controller.bookedCount} موعد محجوز',
                    textDirection: TextDirection.rtl,
                    style: const TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 13,
                      color: AppColors.darkGray,
                    ),
                  ),
                ],
              ),
            ),
            if (controller.canGoToPreviousDay)
              IconButton(
                onPressed: controller.goToPreviousDay,
                icon: const Icon(Icons.chevron_left_rounded, color: AppColors.navyBlue, size: 28),
              )
            else
              const SizedBox(width: 48),
          ],
        ),
      ),
    );
  }

  // =========================================================================
  // اختر تاريخ (يمين) / العودة لليوم (يسار)
  // =========================================================================

  Widget _buildDateActionsRow() {
    return Row(
      children: [
        InkWell(
          onTap: _openDatePicker,
          child: const Row(
            children: [
              Text(
                'اختر تاريخ',
                textDirection: TextDirection.rtl,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 14,
                  fontWeight: FontWeight.w600,
                  color: AppColors.navyBlue,
                ),
              ),
              SizedBox(width: 6),
              Icon(Icons.calendar_month_rounded, color: AppColors.dark1Green, size: 18),
            ],
          ),
        ),
        const SizedBox(width: 14),
        Obx(() {
          // يظهر فقط حين تكون معروضًا يومًا آخر — عودة سريعة كما في الويب.
          if (controller.isViewingToday) return const SizedBox.shrink();
          return InkWell(
            onTap: controller.goToToday,
            child: const Text(
              'اليوم',
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 14,
                fontWeight: FontWeight.w700,
                color: AppColors.dark1Green,
              ),
            ),
          );
        }),
        const Spacer(),
        Obx(
          () => controller.isViewingToday
              ? const SizedBox.shrink()
              : InkWell(
                  onTap: controller.goToToday,
                  borderRadius: BorderRadius.circular(20),
                  child: Container(
                    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
                    decoration: BoxDecoration(
                      color: AppColors.lightGray,
                      borderRadius: BorderRadius.circular(20),
                    ),
                    child: const Text(
                      'العودة لليوم',
                      style: TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 13,
                        fontWeight: FontWeight.w600,
                        color: AppColors.navyBlue,
                      ),
                    ),
                  ),
                ),
        ),
      ],
    );
  }

  // =========================================================================
  // البحث باسم المريض
  // =========================================================================

  Widget _buildSearchField() {
    return Container(
      height: 50,
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(16),
        boxShadow: const [
          BoxShadow(color: Color(0x14000000), blurRadius: 3, offset: Offset(0, 2)),
        ],
      ),
      child: TextField(
        textDirection: TextDirection.rtl,
        textAlign: TextAlign.right,
        onChanged: controller.setSearchQuery,
        style: const TextStyle(color: AppColors.navyBlue, fontSize: 14),
        decoration: const InputDecoration(
          border: InputBorder.none,
          hintText: 'البحث باسم المريض',
          hintTextDirection: TextDirection.rtl,
          hintStyle: TextStyle(color: AppColors.darkGray, fontSize: 14),
          contentPadding: EdgeInsets.symmetric(horizontal: 16, vertical: 14),
          suffixIcon: Icon(Icons.search_rounded, color: AppColors.darkGray, size: 22),
        ),
      ),
    );
  }

  // =========================================================================
  // قائمة المواعيد (نفس عنصر/قائمة خيارات الرئيسية)
  // =========================================================================

  /// فلاتر الحالة + إظهار الملغاة — نفس مجموعة لوحة الويب حرفيًا. الفلترة
  /// بالحالة محلية على ما وصل، بينما "إظهار الملغاة" خيار على الخادم
  /// (`include_cancelled`) لأن الملغاة لا تصل أصلًا بدونه.
  Widget _buildStatusFilters() {
    const filters = <VisitStatus?>[
      null,
      VisitStatus.booked,
      VisitStatus.inProgress,
      VisitStatus.deferred,
      VisitStatus.completed,
      VisitStatus.noShow,
      VisitStatus.cancelled,
    ];

    return Obx(() {
      final selected = controller.statusFilter.value;
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: [
                for (final filter in filters)
                  if (filter != VisitStatus.cancelled ||
                      controller.showCancelled.value)
                    Padding(
                      padding: const EdgeInsets.only(left: 8),
                      child: _buildFilterChip(
                        label: filter?.label ?? 'الكل',
                        isSelected: selected == filter,
                        onTap: () => controller.setStatusFilter(filter),
                      ),
                    ),
              ],
            ),
          ),
          const SizedBox(height: 4),
          Row(
            children: [
              Switch(
                value: controller.showCancelled.value,
                activeThumbColor: AppColors.dark1Green,
                onChanged: (value) {
                  // الفلتر المختار قد يصبح مخفيًا عند الإخفاء.
                  if (!value && selected == VisitStatus.cancelled) {
                    controller.setStatusFilter(null);
                  }
                  controller.toggleShowCancelled(value);
                },
              ),
              const Text(
                'إظهار المواعيد الملغاة',
                textDirection: TextDirection.rtl,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 13,
                  color: AppColors.navyBlue,
                ),
              ),
            ],
          ),
        ],
      );
    });
  }

  Widget _buildFilterChip({
    required String label,
    required bool isSelected,
    required VoidCallback onTap,
  }) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(20),
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 7),
        decoration: BoxDecoration(
          color: isSelected ? AppColors.navyBlue : AppColors.white,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: const Color(0xFFD6E0E0)),
        ),
        child: Text(
          label,
          textDirection: TextDirection.rtl,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 13,
            fontWeight: FontWeight.w600,
            color: isSelected ? AppColors.white : AppColors.navyBlue,
          ),
        ),
      ),
    );
  }

  Widget _buildAppointmentsList() {
    return Obx(() {
      final items = controller.appointmentsForViewedDate;

      if (items.isEmpty) {
        return const Padding(
          padding: EdgeInsets.symmetric(vertical: 20),
          child: Text(
            'لا توجد مواعيد في هذا اليوم.',
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.center,
            style: TextStyle(fontFamily: 'Tajawal', fontSize: 13, color: AppColors.darkGray),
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
                onPostpone: () => _openPostponeScreen(visit),
                onCancel: () => _confirmCancel(visit),
              ),
            ),
        ],
      );
    });
  }

  // =========================================================================
  // حفظ التغييرات
  // =========================================================================

  Widget _buildSaveButton() {
    return SizedBox(
      width: double.infinity,
      height: 57,
      child: ElevatedButton(
        onPressed: () => Navigator.pop(context),
        style: ElevatedButton.styleFrom(
          backgroundColor: AppColors.navyBlue,
          foregroundColor: AppColors.white,
          elevation: 2,
          shadowColor: Colors.black26,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        ),
        child: const Text(
          'حفظ التغييرات',
          style: TextStyle(fontFamily: 'Tajawal', fontSize: 17, fontWeight: FontWeight.w700),
        ),
      ),
    );
  }
}
