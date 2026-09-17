import 'package:flutter/material.dart';

import '../../../controllers/home_controller.dart';
import '../../../core/constants/app_colors.dart';
import '../../../core/network/api_result.dart';
import '../../../core/utils/clinic_formatters.dart';
import '../../../core/utils/date_formatters.dart';
import '../../../models/appointment.dart';
import '../../../services/appointment_service.dart';
import '../home/patient_home_screen.dart';
import '../widgets/dark_header.dart';

/// Shown after `BookingScreen` creates a real booking (§7.8).
///
/// [appointment] is the server's own `VisitResource` for the created visit —
/// nothing here is computed or guessed. `queue_number` and `expected_time` are
/// real values in this response per PATIENT_API_DOCS §7.8; the one documented
/// case where `queue_number` stays `null` (a staff insertion between two
/// already-numbered appointments) cannot arise from patient self-booking, but
/// the approved copy is still shown if it somehow did, rather than a
/// placeholder.
class BookingSuccessScreen extends StatefulWidget {
  const BookingSuccessScreen({super.key, required this.appointment});

  final Appointment appointment;

  @override
  State<BookingSuccessScreen> createState() => _BookingSuccessScreenState();
}

class _BookingSuccessScreenState extends State<BookingSuccessScreen> {
  final AppointmentService _appointmentService = AppointmentService();
  bool _isCancelling = false;

  Future<void> _cancelAppointment() async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => Directionality(
        textDirection: TextDirection.rtl,
        child: AlertDialog(
          shape:
              RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
          title: const Text('إلغاء الموعد', textAlign: TextAlign.center),
          content: const Text(
            'هل تريد إلغاء هذا الموعد؟',
            textAlign: TextAlign.center,
          ),
          actionsAlignment: MainAxisAlignment.center,
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: const Text('تراجع'),
            ),
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: const Text(
                'تأكيد الإلغاء',
                style: TextStyle(color: AppColors.red),
              ),
            ),
          ],
        ),
      ),
    );

    if (confirmed != true || !mounted) {
      return;
    }

    setState(() => _isCancelling = true);

    final result =
        await _appointmentService.cancelAppointment(widget.appointment.id);

    if (!mounted) {
      return;
    }

    setState(() => _isCancelling = false);

    switch (result) {
      case ApiSuccess():
        _returnHome();

      case ApiError(failure: final failure):
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              failure.serverMessage ?? 'تعذر إلغاء الموعد، حاول مرة أخرى',
              textAlign: TextAlign.center,
            ),
          ),
        );
    }
  }

  /// Home only loads its data once per app session (`HomeController` is a
  /// permanent singleton), so returning to it would otherwise show a stale
  /// list without the appointment just created or cancelled.
  void _returnHome() {
    HomeController.instance.loadHomeData(forceReload: true);

    Navigator.pushAndRemoveUntil(
      context,
      MaterialPageRoute(builder: (context) => const PatientHomeScreen()),
      (route) => false,
    );
  }

  @override
  Widget build(BuildContext context) {
    final appointment = widget.appointment;

    // `expected_time` is the one real date+time this response carries — the
    // creation endpoint returns no `session` block (see `Appointment`'s doc
    // comment), so there is nothing else to derive "تاريخ/وقت الموعد" from.
    //
    // Read as plain text, not through `DateTime.parse`: the string carries the
    // clinic's own offset (e.g. `+03:00`), and `DateTime.parse` would convert
    // it to UTC, silently shifting the displayed wall-clock time away from
    // what the clinic actually means (PATIENT_API_DOCS §8 — never render
    // against anything but the value the server sent).
    final expectedDate = DateFormatters.isoDatePart(appointment.expectedTime);
    final expectedTimeOfDay = DateFormatters.isoTimePart(appointment.expectedTime);

    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: AppColors.lightGreen,
        body: Column(
          children: [
            DarkHeader(
              child: Column(
                children: [
                  Container(
                    width: 64,
                    height: 64,
                    decoration: const BoxDecoration(
                      color: AppColors.white,
                      shape: BoxShape.circle,
                    ),
                    child: const Icon(
                      Icons.check,
                      color: AppColors.dark1Green,
                      size: 32,
                    ),
                  ),
                  const SizedBox(height: 16),
                  const Text(
                    'تم حجز موعدك بنجاح',
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      fontSize: 18,
                      fontWeight: FontWeight.bold,
                      color: AppColors.white,
                    ),
                  ),
                  const SizedBox(height: 6),
                  Text(
                    'تم استلام طلبك وتأكيد الموعد مع الطبيب المختص.',
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      fontSize: 12.5,
                      color: AppColors.white.withValues(alpha: 0.8),
                    ),
                  ),
                ],
              ),
            ),
            Expanded(
              child: SafeArea(
                top: false,
                child: ListView(
                  padding: const EdgeInsets.fromLTRB(24, 20, 24, 24),
                  children: [
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: AppColors.lightGray,
                  borderRadius: BorderRadius.circular(16),
                ),
                child: Column(
                  children: [
                    Row(
                      children: [
                        const Text(
                          'رقم الحجز',
                          style: TextStyle(fontSize: 13, color: Colors.grey),
                        ),
                        const Spacer(),
                        Text(
                          '#${appointment.id}',
                          style: const TextStyle(
                            fontSize: 14,
                            fontWeight: FontWeight.bold,
                            color: AppColors.navyBlue,
                          ),
                        ),
                      ],
                    ),
                    const Padding(
                      padding: EdgeInsets.symmetric(vertical: 12),
                      child: Divider(height: 1),
                    ),
                    Row(
                      children: [
                        const Text(
                          'رقم دورك',
                          style: TextStyle(fontSize: 13, color: Colors.grey),
                        ),
                        const Spacer(),
                        Text(
                          // The one documented exception: staff inserted this
                          // patient between two already-numbered appointments.
                          // Cannot arise from self-booking, but shown honestly
                          // if it somehow did — never a placeholder.
                          appointment.queueNumber?.toString() ??
                              'سيتم تحديده عند الاستدعاء',
                          style: const TextStyle(
                            fontSize: 14,
                            fontWeight: FontWeight.bold,
                            color: AppColors.navyBlue,
                          ),
                        ),
                      ],
                    ),
                    if (expectedDate != null) ...[
                      const Padding(
                        padding: EdgeInsets.symmetric(vertical: 12),
                        child: Divider(height: 1),
                      ),
                      _DetailRow(
                        icon: Icons.calendar_month_outlined,
                        label: 'تاريخ الموعد',
                        value: DateFormatters.weekdayAndDay(expectedDate),
                      ),
                      if (expectedTimeOfDay != null) ...[
                        const SizedBox(height: 12),
                        _DetailRow(
                          icon: Icons.access_time_outlined,
                          label: 'الوقت المتوقع',
                          value:
                              ClinicFormatters.formatTimeLong(expectedTimeOfDay),
                        ),
                      ],
                    ],
                  ],
                ),
              ),
              const SizedBox(height: 16),
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(14),
                decoration: BoxDecoration(
                  color: AppColors.lightGray,
                  borderRadius: BorderRadius.circular(14),
                ),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Icon(Icons.info_outline, size: 18, color: Colors.grey.shade600),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        // Only a promise the app can keep: the expected time
                        // may move later, and cancellation is always available
                        // from this screen and the appointment card.
                        'قد يتغيّر الوقت المتوقع ولن يتقدّم أبدًا عن الوقت '
                        'المعروض. يمكنك إلغاء الموعد في أي وقت من هذه الشاشة '
                        'أو من الصفحة الرئيسية.',
                        style: TextStyle(
                          fontSize: 12.5,
                          color: Colors.grey.shade700,
                          height: 1.5,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 28),
              SizedBox(
                width: double.infinity,
                height: 52,
                child: ElevatedButton.icon(
                  onPressed: _returnHome,
                  icon: const Icon(Icons.arrow_back, size: 18),
                  label: const Text(
                    'العودة إلى الصفحة الرئيسية',
                    style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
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
              const SizedBox(height: 10),
              SizedBox(
                width: double.infinity,
                height: 52,
                child: OutlinedButton.icon(
                  onPressed: _isCancelling ? null : _cancelAppointment,
                  icon: _isCancelling
                      ? const SizedBox(
                          width: 16,
                          height: 16,
                          child: CircularProgressIndicator(
                            strokeWidth: 2,
                            color: AppColors.red,
                          ),
                        )
                      : const Icon(Icons.close, size: 18, color: AppColors.red),
                  label: const Text(
                    'إلغاء الموعد',
                    style: TextStyle(fontWeight: FontWeight.bold, fontSize: 14),
                  ),
                  style: OutlinedButton.styleFrom(
                    foregroundColor: AppColors.red,
                    side: BorderSide(color: Colors.grey.shade300),
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(30),
                    ),
                  ),
                ),
              ),
                  ],
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }

}

class _DetailRow extends StatelessWidget {
  const _DetailRow({required this.icon, required this.label, required this.value});

  final IconData icon;
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Row(
      children: [
        CircleAvatar(
          radius: 16,
          backgroundColor: AppColors.white,
          child: Icon(icon, size: 16, color: AppColors.dark1Green),
        ),
        const SizedBox(width: 10),
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              label,
              style: TextStyle(fontSize: 12, color: Colors.grey.shade600),
            ),
            Text(
              value,
              style: const TextStyle(
                fontSize: 14,
                fontWeight: FontWeight.bold,
                color: AppColors.navyBlue,
              ),
            ),
          ],
        ),
      ],
    );
  }
}
