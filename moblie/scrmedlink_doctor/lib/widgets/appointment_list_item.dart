import 'package:flutter/material.dart';

import '../core/constants/app_colors.dart';
import '../core/utils/wall_clock.dart';
import '../models/queue_visit.dart';

/// عنصر موعد واحد في طابور الرئيسية وجدول المواعيد.
///
/// الرقم المعروض هو `queue_number` من الخادم حرفيًا — لا فهرس المصفوفة ولا
/// ترقيم محلي: الفجوات (1، 2، 4) صحيحة ومقصودة لأن الموعد المُفرَغ (ملغى/
/// لم يحضر/مؤجَّل) يفقد رقمه ولا يُعاد ترقيم أحد، والمريض المُدخَل في فجوة
/// يصل بلا رقم إطلاقًا (STAFF_API_DOCS §7.3 قواعد 3 و5).
class AppointmentListItem extends StatelessWidget {
  const AppointmentListItem({
    super.key,
    required this.visit,
    this.onExamineNow,
    required this.onPostpone,
    required this.onCancel,
    this.onCorrectIdentity,
  });

  final QueueVisit visit;

  /// `null` يُخفي "معاينة الآن" — لا معنى لبدء معاينة في يوم غير اليوم
  /// الجاري (شاشة جدول المواعيد تتصفّح أيامًا أخرى).
  final VoidCallback? onExamineNow;
  final VoidCallback onPostpone;
  final VoidCallback onCancel;

  /// "تصحيح البيانات" (§8.3) — يظهر للمواعيد المنتظرة فقط، فهي وحدها
  /// المؤهَّلة على الخادم.
  final VoidCallback? onCorrectIdentity;

  /// ملاحظة صغيرة تحت الهاتف لحالتَي الرقم الفارغ (§7.3 قاعدة 5): المنتظر
  /// يُعطى رقمه عند المناداة، ومن عوين قبل دوره لا رقم له ولا يُقال له ذلك.
  String? get _numberNote {
    if (visit.awaitsNumber) return 'يحصل على رقمه عند المناداة';
    if (visit.wasExaminedOutOfTurn) return 'عوين قبل دوره';
    return null;
  }

  @override
  Widget build(BuildContext context) {
    final expected = visit.expectedTime;
    final numberNote = _numberNote;
    // `booked` لا شارة له: هو الحالة الطبيعية، وإظهار "منتظر" لكل صف ضجيج.
    final statusLabel = visit.status == VisitStatus.booked
        ? null
        : visit.status.label;

    return Container(
      constraints: const BoxConstraints(minHeight: 62),
      width: double.infinity,
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 7),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: const Color(0xFFD6E0E0)),
        boxShadow: const [
          BoxShadow(
            color: Color(0x14000000),
            blurRadius: 2,
            offset: Offset(0, 1),
          ),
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
                // `end` تحت اتجاه RTL يعني اليسار، لا اليمين.
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    textDirection: TextDirection.rtl,
                    children: [
                      Flexible(
                        child: Text(
                          visit.displayName,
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
                      if (expected != null) ...[
                        const SizedBox(width: 6),
                        Text(
                          'الوقت المتوقع ${WallClock.format(expected)}',
                          textDirection: TextDirection.rtl,
                          style: const TextStyle(
                            fontFamily: 'Tajawal',
                            fontSize: 12,
                            fontWeight: FontWeight.w600,
                            color: AppColors.dark1Green,
                          ),
                        ),
                      ],
                      if (statusLabel != null) ...[
                        const SizedBox(width: 6),
                        _buildStatusBadge(statusLabel),
                      ],
                    ],
                  ),
                  const SizedBox(height: 1),
                  Text(
                    visit.patientPhone,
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
                  if (numberNote != null)
                    Text(
                      numberNote,
                      textAlign: TextAlign.right,
                      textDirection: TextDirection.rtl,
                      style: const TextStyle(
                        fontFamily: 'Tajawal',
                        fontSize: 11,
                        color: AppColors.navyBlue,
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

  /// كل موعد بلا رقم يُعرض بشرطة لا برقم مؤقت — فالمريض يجب ألا يرى رقمًا
  /// يتغيّر لاحقًا (§7.3 قاعدة 5).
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
    // حالة نهائية لا إجراء عليها، مطابقة للوحة الويب (`ui.js` TERMINAL):
    // الخادم يرفض تأجيلها وإلغاءها على أي حال.
    if (visit.status.isTerminal) return const SizedBox(width: 40);

    final canCorrect = onCorrectIdentity != null && visit.status.isWaiting;
    return PopupMenuButton<String>(
      tooltip: 'خيارات الموعد',
      position: PopupMenuPosition.over,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
      elevation: 8,
      padding: EdgeInsets.zero,
      icon: const Icon(
        Icons.more_vert_rounded,
        color: AppColors.navyBlue,
        size: 25,
      ),
      onSelected: (value) {
        switch (value) {
          case 'examine':
            onExamineNow?.call();
            break;
          case 'postpone':
            onPostpone();
            break;
          case 'correct':
            onCorrectIdentity?.call();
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
        if (canCorrect)
          const PopupMenuItem<String>(
            value: 'correct',
            child: SizedBox(
              width: 150,
              child: Text(
                'تصحيح البيانات',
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
