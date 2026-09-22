import 'package:flutter/material.dart';

import '../../../../core/constants/app_colors.dart';
import '../../../../core/utils/clinic_formatters.dart';
import '../../../../models/doctor.dart';

/// A doctor card in the "الأطباء المتاحون" list.
///
/// Collapsed it shows the doctor's name, specialty and governorates. Expanded it
/// lists every clinic with the public detail the API returns, and a booking
/// action per clinic.
class DoctorCard extends StatelessWidget {
  const DoctorCard({
    super.key,
    required this.doctor,
    required this.isExpanded,
    required this.onToggleDetails,
    required this.onBookClinic,
  });

  final Doctor doctor;
  final bool isExpanded;
  final VoidCallback onToggleDetails;
  final ValueChanged<Clinic> onBookClinic;

  @override
  Widget build(BuildContext context) {
    final governorates =
        doctor.governorates.map((governorate) => governorate.nameAr).join('، ');

    return Container(
      width: double.infinity,
      margin: const EdgeInsets.only(bottom: 14),
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(16),
        boxShadow: [
          BoxShadow(
            color: AppColors.navyBlue.withValues(alpha: 0.06),
            blurRadius: 12,
            offset: const Offset(0, 3),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            doctor.fullName,
            style: const TextStyle(
              fontSize: 16,
              fontWeight: FontWeight.bold,
              color: AppColors.navyBlue,
            ),
          ),
          if (doctor.specialization != null) ...[
            const SizedBox(height: 4),
            Text(
              doctor.specialization!.name,
              style: TextStyle(fontSize: 13, color: Colors.grey.shade600),
            ),
          ],
          if (governorates.isNotEmpty) ...[
            const SizedBox(height: 2),
            Text(
              governorates,
              style: TextStyle(fontSize: 12, color: Colors.grey.shade500),
            ),
          ],
          const SizedBox(height: 8),
          TextButton(
            onPressed: onToggleDetails,
            style: TextButton.styleFrom(
              padding: EdgeInsets.zero,
              minimumSize: const Size(0, 0),
              tapTargetSize: MaterialTapTargetSize.shrinkWrap,
            ),
            child: Text(
              isExpanded ? 'إخفاء التفاصيل' : 'مزيد من التفاصيل',
              style: const TextStyle(
                color: AppColors.green,
                fontWeight: FontWeight.w600,
                fontSize: 13,
              ),
            ),
          ),
          if (isExpanded) ...[
            const SizedBox(height: 4),
            const Divider(height: 1),
            const SizedBox(height: 14),
            for (var i = 0; i < doctor.clinics.length; i++) ...[
              _ClinicBlock(
                clinic: doctor.clinics[i],
                label: ClinicFormatters.clinicLabel(i),
                onBook: () => onBookClinic(doctor.clinics[i]),
              ),
              const SizedBox(height: 14),
            ],
          ],
        ],
      ),
    );
  }
}

class _ClinicBlock extends StatelessWidget {
  const _ClinicBlock({
    required this.clinic,
    required this.label,
    required this.onBook,
  });

  final Clinic clinic;
  final String label;
  final VoidCallback onBook;

  @override
  Widget build(BuildContext context) {
    final fee = ClinicFormatters.formatFee(clinic.examinationFee);
    final workingHours = ClinicFormatters.groupWorkingHours(clinic.workingHours);
    final location = [
      clinic.governorate?.nameAr,
      clinic.addressText,
    ].whereType<String>().where((part) => part.isNotEmpty).join(' - ');

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.lightGray,
        borderRadius: BorderRadius.circular(14),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            label,
            style: const TextStyle(
              fontWeight: FontWeight.bold,
              fontSize: 14,
              color: AppColors.navyBlue,
            ),
          ),
          const SizedBox(height: 8),
          if (location.isNotEmpty)
            _InfoRow(
              icon: Icons.location_on_outlined,
              label: 'موقع العيادة',
              value: location,
            ),
          if (fee != null)
            _InfoRow(
              icon: Icons.credit_card_outlined,
              label: 'كلفة المعاينة',
              value: fee,
            ),

          // A null phone number means the clinic chose not to publish it, so the
          // row is hidden rather than shown empty.
          if (clinic.phoneNumber != null)
            _InfoRow(
              icon: Icons.call_outlined,
              label: 'رقم التواصل',
              value: clinic.phoneNumber!,
              ltrValue: true,
            ),

          if (workingHours.isNotEmpty) _WorkingHours(groups: workingHours),

          // Clinic-supplied text: rendered as plain text, never as markup.
          if (clinic.notes != null) ...[
            const SizedBox(height: 10),
            _ClinicNotes(notes: clinic.notes!),
          ],

          const SizedBox(height: 12),
          SizedBox(
            width: double.infinity,
            height: 44,
            child: clinic.isAvailable
                ? ElevatedButton(
                    onPressed: onBook,
                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.dark1Green,
                      foregroundColor: AppColors.white,
                      elevation: 0,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(30),
                      ),
                    ),
                    child: const Text(
                      'احجز موعد',
                      style: TextStyle(fontWeight: FontWeight.bold),
                    ),
                  )
                // The clinic's subscription is inactive, so it cannot be booked
                // at all — the action is replaced, not merely disabled.
                : Center(
                    child: Text(
                      'العيادة غير متاحة للحجز حاليًا',
                      style: TextStyle(
                        fontSize: 13,
                        color: Colors.grey.shade600,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ),
          ),
        ],
      ),
    );
  }
}

/// Weekly hours, with consecutive identical days collapsed into one run.
class _WorkingHours extends StatelessWidget {
  const _WorkingHours({required this.groups});

  final List<WorkingHoursGroup> groups;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(
            Icons.access_time_outlined,
            size: 16,
            color: AppColors.green,
          ),
          const SizedBox(width: 6),
          const Text(
            'أوقات الدوام:',
            style: TextStyle(
              fontSize: 12.5,
              color: AppColors.navyBlue,
              fontWeight: FontWeight.w600,
            ),
          ),
          const SizedBox(width: 6),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                for (final group in groups)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 6),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          group.daysLabel,
                          style: const TextStyle(
                            fontSize: 12.5,
                            fontWeight: FontWeight.w600,
                            color: AppColors.navyBlue,
                          ),
                        ),
                        Text(
                          group.timeLabel,
                          style: TextStyle(
                            fontSize: 12.5,
                            color: Colors.grey.shade700,
                          ),
                        ),
                      ],
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _InfoRow extends StatelessWidget {
  const _InfoRow({
    required this.icon,
    required this.label,
    required this.value,
    this.ltrValue = false,
  });

  final IconData icon;
  final String label;
  final String value;
  final bool ltrValue;

  @override
  Widget build(BuildContext context) {
    final valueText = Text(
      value,
      style: TextStyle(fontSize: 12.5, color: Colors.grey.shade700),
    );

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, size: 16, color: AppColors.green),
          const SizedBox(width: 6),
          Text(
            '$label: ',
            style: const TextStyle(
              fontSize: 12.5,
              color: AppColors.navyBlue,
              fontWeight: FontWeight.w600,
            ),
          ),
          Expanded(
            child: ltrValue
                ? Directionality(
                    textDirection: TextDirection.ltr,
                    child: valueText,
                  )
                : valueText,
          ),
        ],
      ),
    );
  }
}

class _ClinicNotes extends StatelessWidget {
  const _ClinicNotes({required this.notes});

  final String notes;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(12),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
            'ملاحظات الطبيب:',
            style: TextStyle(
              fontWeight: FontWeight.bold,
              fontSize: 12.5,
              color: AppColors.navyBlue,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            notes,
            style: TextStyle(fontSize: 12.5, color: Colors.grey.shade700),
          ),
        ],
      ),
    );
  }
}
