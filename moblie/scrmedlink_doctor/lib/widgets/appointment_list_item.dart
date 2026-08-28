import 'package:flutter/material.dart';

import '../core/constants/app_colors.dart';
import '../models/patient_appointment.dart';

/// عنصر موعد واحد في قائمة (الرئيسية وجدول المواعيد يشتركان بنفس الشكل
/// والقائمة المنسدلة، لذا استُخرِج هنا بدل تكراره في كل شاشة).
class AppointmentListItem extends StatelessWidget {
  const AppointmentListItem({
    super.key,
    required this.patient,
    required this.displayNumber,
    required this.onPreview,
    required this.onPostpone,
    required this.onCancel,
  });

  final PatientAppointment patient;
  final int displayNumber;
  final VoidCallback onPreview;
  final VoidCallback onPostpone;
  final VoidCallback onCancel;

  @override
  Widget build(BuildContext context) {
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
                  if (patient.time.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 2),
                      child: Text(
                        patient.time,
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
                          patient.name,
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
                      if (patient.status == AppointmentStatus.postponed) ...[
                        const SizedBox(width: 6),
                        Container(
                          padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                          decoration: BoxDecoration(
                            color: const Color(0xFFFFF3CD),
                            borderRadius: BorderRadius.circular(6),
                          ),
                          child: const Text(
                            'مؤجل',
                            style: TextStyle(fontSize: 10, color: Color(0xFF8A6D1D)),
                          ),
                        ),
                      ],
                    ],
                  ),
                  const SizedBox(height: 1),
                  Text(
                    patient.phone,
                    textAlign: TextAlign.right,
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
          Container(
            width: 42,
            height: 42,
            alignment: Alignment.center,
            decoration: const BoxDecoration(color: AppColors.navyBlue, shape: BoxShape.circle),
            child: Text(
              '$displayNumber',
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 17,
                fontWeight: FontWeight.w700,
                color: AppColors.white,
              ),
            ),
          ),
        ],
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
          case 'preview':
            onPreview();
            break;
          case 'postpone':
            onPostpone();
            break;
          case 'cancel':
            onCancel();
            break;
        }
      },
      itemBuilder: (context) => const [
        PopupMenuItem<String>(
          value: 'preview',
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
        PopupMenuItem<String>(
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
        PopupMenuItem<String>(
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
