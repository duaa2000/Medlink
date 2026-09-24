import 'package:flutter/material.dart';

import '../core/constants/app_colors.dart';
import '../models/queue_visit.dart';

/// عنصر موعد واحد في طابور الرئيسية.
///
/// الرقم المعروض هو `queue_number` من الخادم حرفيًا — لا فهرس المصفوفة ولا
/// ترقيم محلي: الفجوات (1، 2، 4) صحيحة ومقصودة لأن الموعد الملغى يحتفظ
/// برقمه، والمريض المُدخَل في فجوة يصل بلا رقم إطلاقًا (STAFF_API_DOCS §7.3
/// قواعد 3 و5).
class AppointmentListItem extends StatelessWidget {
  const AppointmentListItem({
    super.key,
    required this.visit,
    this.onExamineNow,
    required this.onPostpone,
    required this.onCancel,
  });

  final QueueVisit visit;

  /// `null` يُخفي "معاينة الآن" — لا معنى لبدء معاينة في يوم غير اليوم
  /// الجاري (شاشة جدول المواعيد تتصفّح أيامًا أخرى).
  final VoidCallback? onExamineNow;
  final VoidCallback onPostpone;
  final VoidCallback onCancel;

  static String _formatTime(DateTime time) {
    final hour = time.hour % 12 == 0 ? 12 : time.hour % 12;
    final minute = time.minute.toString().padLeft(2, '0');
    final period = time.hour < 12 ? 'ص' : 'م';
    return '$period ${hour.toString().padLeft(2, '0')}:$minute';
  }

  @override
  Widget build(BuildContext context) {
    final expected = visit.expectedTime;
    // `booked` لا شارة له: هو الحالة الطبيعية، وإظهار "منتظر" لكل صف ضجيج.
    final statusLabel =
        visit.status == VisitStatus.booked ? null : visit.status.label;

    return Container(
      constraints: const BoxConstraints(minHeight: 62),
      width: double.infinity,
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 7),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: const Color(0xFFD6E0E0)),
        boxShadow: const [
          BoxShadow(color: Color(0x14000000), blurRadius: 2, offset: Offset(0, 1)),
        ],
      ),
      child: Row(
        textDirection: TextDirection.ltr,
        children: [
          _buildMenu(),
          const SizedBox(width: 12),
          Expanded(
            child: Align(
              alignment: Alignment.centerRight,
              child: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  if (expected != null)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 2),
                      child: Text(
                        'الوقت المتوقع ${_formatTime(expected)}',
                        textDirection: TextDirection.rtl,
                        style: const TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 12,
                          fontWeight: FontWeight.w600,
                          color: AppColors.dark1Green,
                        ),
                      ),
                    ),
                  Row(
                    textDirection: TextDirection.rtl,
                    children: [
                      Flexible(
                        child: Text(
                          visit.patientName,
                          textAlign: TextAlign.right,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: const TextStyle(
                            fontFamily: 'Tajawal',
                            fontSize: 15,
                            fontWeight: FontWeight.w700,
                            color: AppColors.navyBlue,
                          ),
                        ),
                      ),
                      if (statusLabel != null) ...[
                        const SizedBox(width: 6),
                        _buildStatusBadge(statusLabel),
                      ],
                    ],
                  ),
                  const SizedBox(height: 1),
                  Text(
                    visit.attendeeName == null
                        ? visit.patientPhone
                        : '${visit.patientPhone} — يحضر: ${visit.attendeeName}',
                    textAlign: TextAlign.right,
                    textDirection: TextDirection.rtl,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 12,
                      fontWeight: FontWeight.w500,
                      color: AppColors.navyBlue.withValues(alpha: 0.85),
                    ),
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(width: 12),
          _buildNumberCircle(),
        ],
      ),
    );
  }

  /// المريض بلا رقم (مُدخَل في فجوة) يُعرض بشرطة لا برقم مؤقت — فالمريض
  /// يجب ألا يرى رقمًا يتغيّر لاحقًا (§7.3 قاعدة 5).
  Widget _buildNumberCircle() {
    return Container(
      width: 42,
      height: 42,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: visit.hasQueueNumber
            ? AppColors.navyBlue
            : AppColors.navyBlue.withValues(alpha: 0.35),
        shape: BoxShape.circle,
      ),
      child: Text(
        visit.displayNumber,
        style: const TextStyle(
          fontFamily: 'Tajawal',
          fontSize: 17,
          fontWeight: FontWeight.w700,
          color: AppColors.white,
        ),
      ),
    );
  }

  Widget _buildStatusBadge(String label) {
    final isLate = visit.status == VisitStatus.deferred;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
      decoration: BoxDecoration(
        color: isLate ? const Color(0xFFFFF3CD) : const Color(0xFFE6F0F0),
        borderRadius: BorderRadius.circular(6),
      ),
      child: Text(
        label,
        textDirection: TextDirection.rtl,
        style: TextStyle(
          fontSize: 10,
          color: isLate ? const Color(0xFF8A6D1D) : AppColors.navyBlue,
        ),
      ),
    );
  }

  Widget _buildMenu() {
    return PopupMenuButton<String>(
      tooltip: 'خيارات الموعد',
      position: PopupMenuPosition.over,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
      elevation: 8,
      padding: EdgeInsets.zero,
      icon: const Icon(Icons.more_vert_rounded, color: AppColors.navyBlue, size: 25),
      onSelected: (value) {
        switch (value) {
          case 'examine':
            onExamineNow?.call();
            break;
          case 'postpone':
            onPostpone();
            break;
          case 'cancel':
            onCancel();
            break;
        }
      },
      itemBuilder: (context) => [
        if (onExamineNow != null)
          const PopupMenuItem<String>(
            value: 'examine',
            child: SizedBox(
              width: 150,
              child: Text(
                'معاينة الآن',
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 14,
                  fontWeight: FontWeight.w600,
                  color: AppColors.navyBlue,
                ),
              ),
            ),
          ),
        const PopupMenuItem<String>(
          value: 'postpone',
          child: SizedBox(
            width: 150,
            child: Text(
              'تأجيل الموعد',
              textAlign: TextAlign.right,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 14,
                fontWeight: FontWeight.w600,
                color: AppColors.navyBlue,
              ),
            ),
          ),
        ),
        const PopupMenuItem<String>(
          value: 'cancel',
          child: SizedBox(
            width: 150,
            child: Text(
              'إلغاء الموعد',
              textAlign: TextAlign.right,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 14,
                fontWeight: FontWeight.w600,
                color: Color(0xFFD32F2F),
              ),
            ),
          ),
        ),
      ],
    );
  }
}
