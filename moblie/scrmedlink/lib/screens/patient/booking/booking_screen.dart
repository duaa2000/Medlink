import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../../controllers/auth_controller.dart';
import '../../../controllers/booking_controller.dart';
import '../../../core/constants/app_colors.dart';
import '../../../core/network/api_result.dart';
import '../../../models/doctor.dart';
import '../widgets/dark_header.dart';
import 'booking_success_screen.dart';
import 'widgets/available_days_list.dart';
import 'widgets/booking_option_card.dart';

/// Lets the patient pick a slot for one clinic: same-day ("Daily") booking
/// when the clinic's Daily window is genuinely open right now, or an Advance
/// booking for any day the clinic still has Advance capacity for.
///
/// Everything here is real, live data: `GET .../availability` (§7.3) for the
/// day list, `GET .../availability/{date}` (§7.4) for the Daily-window state
/// and the real `session_visit_id` to book, and `POST /patient/visits` (§7.8)
/// to create the booking itself.
class BookingScreen extends StatefulWidget {
  const BookingScreen({super.key, required this.doctor, required this.clinic});

  final Doctor doctor;
  final Clinic clinic;

  @override
  State<BookingScreen> createState() => _BookingScreenState();
}

class _BookingScreenState extends State<BookingScreen> {
  late final BookingController _controller;
  final TextEditingController _nameController = TextEditingController();

  @override
  void initState() {
    super.initState();

    _controller = BookingController(clinicId: widget.clinic.id);
    _nameController.text =
        AuthController.instance.patient.value?.fullName ?? '';
    _controller.load();
  }

  @override
  void dispose() {
    _nameController.dispose();
    _controller.dispose();
    super.dispose();
  }

  /// The name typed only counts as a different attendee when it actually
  /// differs from the account holder's own name — otherwise it is the
  /// patient booking for themselves, and `attendee_name` should stay unset.
  String? _attendeeName() {
    final entered = _nameController.text.trim();
    final accountName =
        AuthController.instance.patient.value?.fullName.trim();

    if (entered.isEmpty || entered == accountName) {
      return null;
    }

    return entered;
  }

  Future<void> _confirmBooking() async {
    final result =
        await _controller.confirmBooking(attendeeName: _attendeeName());

    if (!mounted) {
      return;
    }

    switch (result) {
      case ApiSuccess(data: final appointment):
        Navigator.pushReplacement(
          context,
          MaterialPageRoute(
            builder: (context) => BookingSuccessScreen(appointment: appointment),
          ),
        );

      case ApiError(failure: final failure):
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              failure.serverMessage ?? 'تعذر إتمام الحجز، حاول مرة أخرى',
              textAlign: TextAlign.center,
            ),
          ),
        );
    }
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
                'حجز موعد',
                style: TextStyle(
                  fontWeight: FontWeight.bold,
                  fontSize: 18,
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

                  return _buildForm();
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
              onPressed: _controller.load,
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

  Widget _buildForm() {
    return Container(
      margin: const EdgeInsets.fromLTRB(16, 12, 16, 16),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(20),
      ),
      child: ListView(
        shrinkWrap: true,
        padding: const EdgeInsets.fromLTRB(20, 20, 20, 24),
        children: [
        Text(
          widget.doctor.fullName,
          textAlign: TextAlign.center,
          style: const TextStyle(
            fontSize: 16,
            fontWeight: FontWeight.bold,
            color: AppColors.navyBlue,
          ),
        ),
        const SizedBox(height: 20),
        const Text(
          'اسم المريض',
          style: TextStyle(
            fontSize: 14,
            fontWeight: FontWeight.w600,
            color: AppColors.navyBlue,
          ),
        ),
        const SizedBox(height: 8),
        Container(
          decoration: BoxDecoration(
            color: AppColors.lightGray,
            borderRadius: BorderRadius.circular(14),
          ),
          child: TextField(
            controller: _nameController,
            textAlign: TextAlign.right,
            style: const TextStyle(fontSize: 14, color: AppColors.navyBlue),
            decoration: InputDecoration(
              hintText: 'أدخل اسم المريض بالكامل',
              hintStyle: TextStyle(color: Colors.grey.shade500, fontSize: 14),
              border: InputBorder.none,
              contentPadding:
                  const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
            ),
          ),
        ),
        const SizedBox(height: 24),
        const Text(
          'كيف تود حجز موعدك؟',
          style: TextStyle(
            fontSize: 15,
            fontWeight: FontWeight.bold,
            color: AppColors.navyBlue,
          ),
        ),
        const SizedBox(height: 12),

        // Only offered while today's Daily window has actually opened — never
        // shown as a guess. See BookingController.isDailyBookingOpen for what
        // the backend can and cannot currently confirm about it.
        Obx(() {
          if (!_controller.isDailyBookingOpen.value) {
            return const SizedBox.shrink();
          }

          return Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: BookingOptionCard(
              icon: Icons.bolt,
              title: 'احجز موعد يومي',
              subtitle: 'الحجز اليومي متاح الآن لهذه الجلسة.',
              isSelected: _controller.mode.value == BookingMode.daily,
              onTap: () => _controller.selectMode(BookingMode.daily),
            ),
          );
        }),
        Obx(
          () => BookingOptionCard(
            icon: Icons.calendar_month_outlined,
            title: 'اختر أقرب موعد',
            subtitle: 'اختر التاريخ المفضل لديك.',
            isSelected: _controller.mode.value == BookingMode.advance,
            onTap: () => _controller.selectMode(BookingMode.advance),
          ),
        ),

        // The daily option needs nothing further to confirm — it is always
        // today's already-open session. Only the Advance option drills down
        // into a day list.
        Obx(() {
          if (_controller.mode.value != BookingMode.advance) {
            return const SizedBox.shrink();
          }

          return Padding(
            padding: const EdgeInsets.only(top: 16),
            child: AvailableDaysList(
              days: _controller.availableDays,
              selectedDate: _controller.selectedDate.value,
              onSelect: _controller.selectDate,
            ),
          );
        }),

        const SizedBox(height: 24),
        Obx(() {
          final canSubmit =
              _controller.hasCandidate && !_controller.isSubmitting.value;

          return SizedBox(
            width: double.infinity,
            height: 52,
            child: ElevatedButton.icon(
              onPressed: canSubmit ? _confirmBooking : null,
              icon: _controller.isSubmitting.value
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                        color: AppColors.white,
                      ),
                    )
                  : const Icon(Icons.check_circle_outline, size: 20),
              label: const Text(
                'تأكيد الحجز',
                style: TextStyle(fontWeight: FontWeight.bold, fontSize: 15),
              ),
              style: ElevatedButton.styleFrom(
                backgroundColor: AppColors.dark1Green,
                foregroundColor: AppColors.white,
                disabledBackgroundColor: Colors.grey.shade300,
                elevation: 0,
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(30),
                ),
              ),
            ),
          );
        }),
        ],
      ),
    );
  }
}
