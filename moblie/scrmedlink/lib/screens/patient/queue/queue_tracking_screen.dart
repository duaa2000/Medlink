import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../../controllers/queue_tracking_controller.dart';
import '../../../core/constants/app_colors.dart';
import '../../../core/utils/clinic_formatters.dart';
import '../../../core/utils/date_formatters.dart';
import '../../../models/appointment.dart';
import '../widgets/dark_header.dart';

/// Live view of the patient's own queue position — opened from the "تتبع
/// الدور" button on today's appointment card.
///
/// Shows exactly what PATIENT_API_DOCS actually exposes to a patient:
/// `queue_number` and `expected_time`, polled every 15 seconds so they update
/// without a manual refresh (US-P19). **Deliberately does not show "the number
/// currently being examined" or "patients remaining before your turn"** — no
/// endpoint anywhere in the API returns either value; the 12-endpoint contract
/// in PATIENT_API_DOCS §10 has nothing that would supply them, and inventing a
/// number here would be exactly the kind of fabricated queue data the project
/// rules forbid. `session_state` (doctor-started / delay) is rendered when
/// present, ready for the day `VisitResource.php` starts emitting it — see
/// `SessionState`'s doc comment; today it never is, so that section stays
/// hidden rather than showing a false "not started" guess.
class QueueTrackingScreen extends StatefulWidget {
  const QueueTrackingScreen({
    super.key,
    required this.appointmentId,
    this.doctorName,
  });

  final int appointmentId;
  final String? doctorName;

  @override
  State<QueueTrackingScreen> createState() => _QueueTrackingScreenState();
}

class _QueueTrackingScreenState extends State<QueueTrackingScreen> {
  late final QueueTrackingController _controller;

  @override
  void initState() {
    super.initState();

    _controller = QueueTrackingController(appointmentId: widget.appointmentId);
    _controller.start();
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: AppColors.lightGreen,
        body: Column(
          children: [
            DarkHeader(
              leading: DarkHeaderIconButton(
                icon: Icons.arrow_back,
                onPressed: () => Navigator.of(context).pop(),
              ),
              child: const Text(
                'تتبع دورك المباشر',
                style: TextStyle(
                  fontWeight: FontWeight.bold,
                  fontSize: 16,
                  color: AppColors.white,
                ),
              ),
            ),
            Expanded(
              child: SafeArea(
                top: false,
                child: Obx(() {
                  if (_controller.isLoading.value) {
                    return const Center(
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                        color: AppColors.dark1Green,
                      ),
                    );
                  }

                  final errorMessage = _controller.errorMessage.value;

                  if (errorMessage != null) {
                    return _buildError(errorMessage);
                  }

                  final appointment = _controller.appointment.value;

                  if (appointment == null) {
                    return const SizedBox.shrink();
                  }

                  return _buildContent(appointment);
                }),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildError(String message) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 24),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Text(
              message,
              textAlign: TextAlign.center,
              style: const TextStyle(fontSize: 15, color: Colors.grey),
            ),
            const SizedBox(height: 16),
            ElevatedButton(
              onPressed: _controller.refreshNow,
              style: ElevatedButton.styleFrom(
                backgroundColor: AppColors.dark1Green,
                foregroundColor: AppColors.white,
                elevation: 0,
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(35),
                ),
                padding:
                    const EdgeInsets.symmetric(horizontal: 32, vertical: 14),
              ),
              child: const Text(
                'إعادة المحاولة',
                style: TextStyle(fontWeight: FontWeight.bold),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildContent(Appointment appointment) {
    return ListView(
      padding: const EdgeInsets.fromLTRB(20, 8, 20, 24),
      children: [
        Text(
          widget.doctorName == null
              ? 'يرجى البقاء بالقرب من عيادة الطبيب'
              : 'يرجى البقاء بالقرب من عيادة ${widget.doctorName}',
          textAlign: TextAlign.center,
          style: TextStyle(fontSize: 13, color: Colors.grey.shade600),
        ),
        const SizedBox(height: 20),
        if (!appointment.isTrackable)
          _StatusNotice(status: appointment.status)
        else ...[
          _CurrentNumberCard(queueNumber: appointment.queueNumber),
          const SizedBox(height: 16),
          if (appointment.expectedTime != null)
            _ExpectedTimeCard(expectedTime: appointment.expectedTime!),
          if (appointment.sessionState != null) ...[
            const SizedBox(height: 16),
            _SessionStateNotice(sessionState: appointment.sessionState!),
          ],
        ],
        const SizedBox(height: 28),
        SizedBox(
          width: double.infinity,
          height: 52,
          child: ElevatedButton.icon(
            onPressed: () => Navigator.of(context).pop(),
            icon: const Icon(Icons.home_outlined, size: 18),
            label: const Text(
              'العودة إلى الصفحة الرئيسية',
              style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
            ),
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.dark1Green,
              foregroundColor: AppColors.white,
              elevation: 0,
              shape:
                  RoundedRectangleBorder(borderRadius: BorderRadius.circular(30)),
            ),
          ),
        ),
      ],
    );
  }
}

extension on Appointment {
  /// Whether a moving queue position is still meaningful to show. Once the
  /// visit is no longer active, the number stops changing and showing it as
  /// live would be misleading.
  bool get isTrackable =>
      status == 'booked' || status == 'called' || status == 'in_progress' || status == 'late';
}

class _CurrentNumberCard extends StatelessWidget {
  const _CurrentNumberCard({required this.queueNumber});

  final int? queueNumber;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(vertical: 28),
      decoration: BoxDecoration(
        color: AppColors.navyBlue,
        borderRadius: BorderRadius.circular(20),
      ),
      child: Column(
        children: [
          Text(
            'رقم دورك الحالي',
            style: TextStyle(fontSize: 13, color: Colors.white.withValues(alpha: 0.7)),
          ),
          const SizedBox(height: 10),
          Text(
            // The one documented case with no number yet: staff inserted this
            // patient between two already-numbered appointments. Never a
            // placeholder or a guess — the approved copy, smaller since it is
            // a sentence rather than a number.
            queueNumber?.toString() ?? 'بانتظار الاستدعاء',
            style: TextStyle(
              fontSize: queueNumber != null ? 56 : 22,
              fontWeight: FontWeight.bold,
              color: AppColors.white,
              height: 1,
            ),
          ),
          const SizedBox(height: 14),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
            decoration: BoxDecoration(
              color: Colors.white.withValues(alpha: 0.12),
              borderRadius: BorderRadius.circular(20),
            ),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Container(
                  width: 7,
                  height: 7,
                  decoration: const BoxDecoration(
                    color: AppColors.green,
                    shape: BoxShape.circle,
                  ),
                ),
                const SizedBox(width: 6),
                const Text(
                  'يتم التحديث تلقائيًا',
                  style: TextStyle(fontSize: 11.5, color: AppColors.white),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _ExpectedTimeCard extends StatelessWidget {
  const _ExpectedTimeCard({required this.expectedTime});

  /// ISO-8601, e.g. `"2026-08-23T11:45:00+03:00"`.
  final String expectedTime;

  @override
  Widget build(BuildContext context) {
    final timeOfDay = DateFormatters.isoTimePart(expectedTime);
    final minutesUntil = DateFormatters.minutesUntil(expectedTime);

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.lightGreen,
        borderRadius: BorderRadius.circular(16),
      ),
      child: Row(
        children: [
          const Icon(Icons.access_time_outlined, size: 22, color: AppColors.dark1Green),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text(
                  'وقت الدخول المتوقع',
                  style: TextStyle(fontSize: 12, color: Colors.grey),
                ),
                const SizedBox(height: 2),
                Text(
                  timeOfDay == null
                      ? '—'
                      : ClinicFormatters.formatTimeLong(timeOfDay),
                  style: const TextStyle(
                    fontSize: 16,
                    fontWeight: FontWeight.bold,
                    color: AppColors.navyBlue,
                  ),
                ),
              ],
            ),
          ),
          if (minutesUntil != null && minutesUntil > 0)
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
              decoration: BoxDecoration(
                color: AppColors.white,
                borderRadius: BorderRadius.circular(20),
              ),
              child: Text(
                '~$minutesUntil دقيقة',
                style: const TextStyle(
                  fontSize: 12,
                  fontWeight: FontWeight.w600,
                  color: AppColors.dark1Green,
                ),
              ),
            ),
        ],
      ),
    );
  }
}

class _SessionStateNotice extends StatelessWidget {
  const _SessionStateNotice({required this.sessionState});

  final SessionState sessionState;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: AppColors.lightGray,
        borderRadius: BorderRadius.circular(14),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(
            sessionState.doctorStarted
                ? Icons.check_circle_outline
                : Icons.info_outline,
            size: 18,
            color: Colors.grey.shade600,
          ),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              sessionState.message ??
                  (sessionState.doctorStarted
                      ? 'بدأ الطبيب باستقبال المرضى.'
                      : 'لم يبدأ الطبيب استقبال المرضى بعد.'),
              style: TextStyle(fontSize: 12.5, color: Colors.grey.shade700),
            ),
          ),
        ],
      ),
    );
  }
}

class _StatusNotice extends StatelessWidget {
  const _StatusNotice({required this.status});

  final String status;

  static const Map<String, String> _labels = {
    'completed': 'انتهى هذا الموعد.',
    'no_show': 'تم تسجيل هذا الموعد كغياب.',
    'cancelled': 'تم إلغاء هذا الموعد.',
  };

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(
        color: AppColors.lightGray,
        borderRadius: BorderRadius.circular(16),
      ),
      child: Text(
        _labels[status] ?? 'لم يعد بالإمكان تتبع هذا الموعد.',
        textAlign: TextAlign.center,
        style: const TextStyle(
          fontSize: 14,
          fontWeight: FontWeight.w600,
          color: AppColors.navyBlue,
        ),
      ),
    );
  }
}
