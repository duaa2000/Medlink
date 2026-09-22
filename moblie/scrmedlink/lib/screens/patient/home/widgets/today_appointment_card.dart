import 'package:flutter/material.dart';

import '../../../../core/constants/app_colors.dart';
import '../../../../core/utils/clinic_formatters.dart';
import '../../../../models/appointment.dart';

/// The featured appointment card shown above the search bar.
///
/// Everything displayed here comes from the server. The queue number and the
/// expected time are never computed, guessed, or substituted with a placeholder:
/// a patient must never see a number that is later replaced.
class TodayAppointmentCard extends StatelessWidget {
  const TodayAppointmentCard({
    super.key,
    required this.appointment,
    required this.isToday,
    required this.patientName,
    required this.isCancelling,
    required this.onTrackQueue,
    required this.onCancel,
    this.doctorName,
  });

  final Appointment appointment;

  /// Whether the appointment's session falls on today's date.
  final bool isToday;

  /// Falls back to the account holder when the appointment carries no
  /// `attendee_name`, i.e. it was booked for the patient themselves.
  final String patientName;

  final bool isCancelling;
  final VoidCallback onTrackQueue;
  final VoidCallback onCancel;

  /// Resolved from the discovery list where possible — `patient/visits` carries
  /// the clinic but no doctor, so this may legitimately be null.
  final String? doctorName;

  @override
  Widget build(BuildContext context) {
    final session = appointment.session;
    final title = isToday
        ? 'لديك موعد اليوم'
        : 'لديك موعد بتاريخ ${session?.sessionDate ?? ''}';
    final time = ClinicFormatters.formatTime(session?.startTime);
    final location = [
      appointment.clinic?.governorate?.nameAr,
      appointment.clinic?.addressText,
    ].whereType<String>().where((part) => part.isNotEmpty).join(' - ');

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(20),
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
            title,
            style: const TextStyle(
              fontSize: 17,
              fontWeight: FontWeight.bold,
              color: AppColors.navyBlue,
            ),
          ),
          if (time.isNotEmpty) ...[
            const SizedBox(height: 10),
            Align(
              alignment: Alignment.centerLeft,
              child: Container(
                padding:
                    const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
                decoration: BoxDecoration(
                  color: AppColors.lightGreen,
                  borderRadius: BorderRadius.circular(20),
                ),
                child: Text(
                  time,
                  style: const TextStyle(
                    fontSize: 13,
                    fontWeight: FontWeight.w600,
                    color: AppColors.navyBlue,
                  ),
                ),
              ),
            ),
          ],
          const SizedBox(height: 14),
          Row(
            children: [
              const Icon(
                Icons.badge_outlined,
                size: 20,
                color: AppColors.navyBlue,
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  doctorName ?? (location.isEmpty ? 'العيادة' : location),
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(
                    fontSize: 15,
                    fontWeight: FontWeight.bold,
                    color: AppColors.navyBlue,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 6),
          Padding(
            padding: const EdgeInsets.only(right: 28),
            child: Text(
              'المريض: $patientName',
              style: TextStyle(fontSize: 13, color: Colors.grey.shade600),
            ),
          ),
          const SizedBox(height: 16),
          SizedBox(
            width: double.infinity,
            height: 48,
            child: ElevatedButton.icon(
              onPressed: onTrackQueue,
              icon: const Icon(Icons.confirmation_number_outlined, size: 18),
              label: const Text(
                'تتبع الدور',
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
              style: ElevatedButton.styleFrom(
                backgroundColor: AppColors.dark1Green,
                foregroundColor: AppColors.white,
                elevation: 0,
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(30),
                ),
              ),
            ),
          ),

          // Only a `booked` appointment can be cancelled by the patient; once it
          // is called or in progress the action is withheld rather than shown
          // and refused.
          if (appointment.isCancellable) ...[
            const SizedBox(height: 4),
            Center(
              child: isCancelling
                  ? const Padding(
                      padding: EdgeInsets.symmetric(vertical: 12),
                      child: SizedBox(
                        width: 18,
                        height: 18,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: AppColors.red,
                        ),
                      ),
                    )
                  : TextButton(
                      onPressed: onCancel,
                      child: const Text(
                        'إلغاء الموعد',
                        style: TextStyle(
                          color: AppColors.red,
                          fontWeight: FontWeight.w600,
                          fontSize: 13,
                        ),
                      ),
                    ),
            ),
          ],
        ],
      ),
    );
  }
}
