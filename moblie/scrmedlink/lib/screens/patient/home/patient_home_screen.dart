import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../../controllers/auth_controller.dart';
import '../../../controllers/home_controller.dart';
import '../../../core/constants/api_error_codes.dart';
import '../../../core/constants/app_colors.dart';
import '../../../core/network/api_result.dart';
import '../../../core/utils/date_formatters.dart';
import '../../../models/appointment.dart';
import '../../../models/doctor.dart';
import '../../../models/patient.dart';
import '../booking/booking_screen.dart';
import '../login/login_screen.dart';
import '../queue/queue_tracking_screen.dart';
import 'widgets/doctor_card.dart';
import 'widgets/doctor_search_field.dart';
import 'widgets/doctors_section_header.dart';
import 'widgets/home_top_bar.dart';
import 'widgets/today_appointment_card.dart';
import '../widgets/dark_header.dart';
import '../../../services/push_notification_service.dart';

/// The patient's Home screen.
///
/// Session validation and logout come from [AuthController]; the doctors list
/// and the featured appointment from [HomeController]. No API call is made from
/// this widget.
class PatientHomeScreen extends StatefulWidget {
  const PatientHomeScreen({super.key});

  @override
  State<PatientHomeScreen> createState() => _PatientHomeScreenState();
}

class _PatientHomeScreenState extends State<PatientHomeScreen> {
  final AuthController _authController = AuthController.instance;
  final HomeController _homeController = HomeController.instance;
  final TextEditingController _searchController = TextEditingController();
  final ScrollController _scrollController = ScrollController();

  Worker? _sessionWorker;
  /// إشعارات النظام معطّلة للتطبيق. `null` قبل انتهاء الفحص، فلا يومض
  /// البانر لحظة ثم يختفي.
  bool? _notificationsBlocked;
  bool _isLoadingPatient = false;
  bool _isLeaving = false;
  String? _loadErrorMessage;

  @override
  void initState() {
    super.initState();

    // The shared API client may end the session at any time, for example when a
    // refresh is refused during a background request.
    _sessionWorker = ever<bool>(_authController.isAuthenticated, (
      isAuthenticated,
    ) {
      if (!isAuthenticated && mounted) {
        _openLogin();
      }
    });

    // Session initialisation only runs when the patient has not already been
    // validated in this session.
    if (_authController.patient.value == null) {
      _loadPatient();
    }

    _scrollController.addListener(_onScroll);
    _homeController.loadHomeData();
    _checkNotificationPermission();
  }

  /// §5.3 — تعطيل الإشعارات من إعدادات النظام لا يمكن كشفه من الخادم
  /// إطلاقًا، فالتنبيه مسؤولية التطبيق وحده. فحص فقط، بلا طلب إذن: طلبه
  /// تمّ عند تسجيل الدخول، وتكراره هنا مزعج بلا فائدة.
  Future<void> _checkNotificationPermission() async {
    final enabled = await PushNotificationService.instance.notificationsEnabled();
    if (mounted) setState(() => _notificationsBlocked = !enabled);
  }

  @override
  void dispose() {
    _sessionWorker?.dispose();
    _scrollController.removeListener(_onScroll);
    _scrollController.dispose();
    _searchController.dispose();
    super.dispose();
  }

  /// Infinite scroll, driven by the server's `has_more`.
  void _onScroll() {
    final position = _scrollController.position;

    if (position.pixels >= position.maxScrollExtent - 320) {
      _homeController.loadMoreDoctors();
    }
  }

  Future<void> _loadPatient() async {
    setState(() {
      _isLoadingPatient = true;
      _loadErrorMessage = null;
    });

    final result = await _authController.loadCurrentPatient();

    if (!mounted) {
      return;
    }

    setState(() {
      _isLoadingPatient = false;
      _loadErrorMessage = switch (result) {
        ApiSuccess() => null,
        ApiError(failure: final failure) => switch (failure.kind) {
            ApiFailureKind.network =>
              'لا يوجد اتصال بالإنترنت، يرجى المحاولة مرة أخرى',
            ApiFailureKind.server => 'الخدمة غير متاحة حاليًا، حاول مرة أخرى',
            _ => failure.serverMessage ?? 'تعذر تحميل بياناتك، حاول مرة أخرى',
          },
      };
    });
  }

  Future<void> _confirmLogout() async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => Directionality(
        textDirection: TextDirection.rtl,
        child: AlertDialog(
          shape:
              RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
          title: const Text('تسجيل الخروج', textAlign: TextAlign.center),
          content: const Text(
            'هل أنت متأكد من تسجيل الخروج؟',
            textAlign: TextAlign.center,
          ),
          actionsAlignment: MainAxisAlignment.center,
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: const Text('رجوع'),
            ),
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: const Text(
                'تسجيل الخروج',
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

    await _logout();
  }

  Future<void> _logout() async {
    final result = await _authController.logout();

    if (!mounted) {
      return;
    }

    // Local credentials are already cleared; a server-side failure is only
    // reported so the patient knows revocation may not have completed.
    if (result case ApiError(failure: final failure)) {
      if (failure.kind == ApiFailureKind.server ||
          failure.kind == ApiFailureKind.network) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'تم تسجيل الخروج من الجهاز، وتعذر تأكيد ذلك مع الخدمة',
              textAlign: TextAlign.center,
            ),
          ),
        );
      }
    }

    _openLogin();
  }

  void _openLogin() {
    if (_isLeaving) {
      return;
    }

    _isLeaving = true;

    Navigator.pushAndRemoveUntil(
      context,
      MaterialPageRoute(builder: (context) => const LoginScreen()),
      (route) => false,
    );
  }

  void _showMessage(String message) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(message, textAlign: TextAlign.center)),
    );
  }

  void _showComingSoon(String feature) => _showMessage('$feature قيد التطوير');

  void _trackQueue(Appointment appointment) {
    Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) => QueueTrackingScreen(
          appointmentId: appointment.id,
          doctorName: _resolveDoctorName(appointment),
        ),
      ),
    );
  }

  Future<void> _confirmCancelAppointment(Appointment appointment) async {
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

    if (confirmed != true) {
      return;
    }

    final failure = await _homeController.cancelAppointment(appointment.id);

    if (!mounted) {
      return;
    }

    if (failure == null) {
      _showMessage('تم إلغاء الموعد');

      return;
    }

    _showMessage(_messageForCancelFailure(failure));
  }

  String _messageForCancelFailure(ApiFailure failure) {
    // The appointment has already been re-fetched by the controller, so the card
    // now shows its real state.
    if (failure.code == ApiErrorCodes.cancellationNotAllowed) {
      return failure.serverMessage ??
          'لا يمكن إلغاء هذا الموعد في حالته الحالية';
    }

    return switch (failure.kind) {
      ApiFailureKind.network =>
        'لا يوجد اتصال بالإنترنت، يرجى المحاولة مرة أخرى',
      ApiFailureKind.server => 'الخدمة غير متاحة حاليًا، حاول مرة أخرى',
      _ => failure.serverMessage ?? 'تعذر إلغاء الموعد، حاول مرة أخرى',
    };
  }

  void _openBooking(Doctor doctor, Clinic clinic) {
    Navigator.push(
      context,
      MaterialPageRoute(
        builder: (context) => BookingScreen(doctor: doctor, clinic: clinic),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final bool showHomeContent = !_isLoadingPatient && _loadErrorMessage == null;

    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: AppColors.lightGreen,
        body: Column(
          children: [
            showHomeContent ? _buildTopBar() : _buildSimpleHeader(),
            if (_notificationsBlocked == true) _buildNotificationsBlockedBanner(),
            Expanded(child: SafeArea(top: false, child: _buildBody())),
          ],
        ),
      ),
    );
  }

  Widget _buildTopBar() {
    final fullName = _authController.patient.value?.fullName.trim() ?? '';
    final firstName =
        fullName.isEmpty ? '' : fullName.split(RegExp(r'\s+')).first;

    return HomeTopBar(
      onLogout: _confirmLogout,
      onNotifications: () => _showComingSoon('الإشعارات'),
      greetingName: firstName,
    );
  }

  /// تنبيه دائم ما دامت الإشعارات معطّلة: المريض لن يصله تأكيد حجز ولا
  /// تذكير ولا إخطار بتأخّر دوره، ولا وسيلة أخرى لإعلامه بذلك.
  Widget _buildNotificationsBlockedBanner() {
    return Container(
      width: double.infinity,
      color: const Color(0xFFFFF3CD),
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
      child: Row(
        children: [
          const Icon(Icons.notifications_off_outlined,
              size: 20, color: Color(0xFF8A6D3B)),
          const SizedBox(width: 10),
          const Expanded(
            child: Text(
              'الإشعارات معطّلة، فلن تصلك تذكيرات موعدك أو تغيّر دورك. '
              'فعّلها من إعدادات الهاتف.',
              style: TextStyle(fontSize: 13, color: Color(0xFF8A6D3B)),
            ),
          ),
          TextButton(
            onPressed: _checkNotificationPermission,
            child: const Text('تحقّق', style: TextStyle(fontSize: 13)),
          ),
        ],
      ),
    );
  }

  Widget _buildSimpleHeader() {
    return const DarkHeader(
      child: Text(
        'MedLink',
        style: TextStyle(
          fontWeight: FontWeight.bold,
          fontSize: 18,
          color: AppColors.white,
        ),
      ),
    );
  }

  Widget _buildBody() {
    if (_isLoadingPatient) {
      return const Center(
        child: CircularProgressIndicator(
          strokeWidth: 2,
          color: AppColors.dark1Green,
        ),
      );
    }

    if (_loadErrorMessage != null) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 24),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Text(
                _loadErrorMessage!,
                textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 15, color: Colors.grey),
              ),
              const SizedBox(height: 16),
              ElevatedButton(
                onPressed: _loadPatient,
                style: ElevatedButton.styleFrom(
                  backgroundColor: AppColors.dark1Green,
                  foregroundColor: AppColors.white,
                  elevation: 0,
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(35),
                  ),
                  padding: const EdgeInsets.symmetric(
                    horizontal: 32,
                    vertical: 14,
                  ),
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

    return Obx(() => _buildHomeContent(_authController.patient.value));
  }

  Widget _buildHomeContent(Patient? patient) {
    final fullName = patient?.fullName.trim() ?? '';

    return RefreshIndicator(
      color: AppColors.dark1Green,
      onRefresh: () => _homeController.loadHomeData(forceReload: true),
      child: ListView(
        controller: _scrollController,
        padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 16),
        children: [
          Obx(() => _buildAppointmentSection(fullName)),
          DoctorSearchField(
            controller: _searchController,
            onChanged: _homeController.onSearchChanged,
          ),
          const SizedBox(height: 20),
          DoctorsSectionHeader(onViewAll: () => _showComingSoon('عرض الكل')),
          const SizedBox(height: 14),
          Obx(_buildDoctorsSection),
        ],
      ),
    );
  }

  Widget _buildAppointmentSection(String patientFullName) {
    final appointments = _homeController.upcomingAppointments;

    if (appointments.isEmpty) {
      return const SizedBox.shrink();
    }

    return Padding(
      padding: const EdgeInsets.only(bottom: 20),
      child: Column(
        children: [
          for (final appointment in appointments)
            Padding(
              padding: EdgeInsets.only(
                bottom: appointment == appointments.last ? 0 : 14,
              ),
              child: TodayAppointmentCard(
                appointment: appointment,
                isToday: _isToday(appointment.session?.sessionDate),
                patientName: appointment.attendeeName ?? patientFullName,
                doctorName: _resolveDoctorName(appointment),
                isCancelling: _homeController.cancellingAppointmentId.value ==
                    appointment.id,
                onTrackQueue: () => _trackQueue(appointment),
                onCancel: () => _confirmCancelAppointment(appointment),
              ),
            ),
        ],
      ),
    );
  }

  /// `patient/visits` returns the clinic but no doctor, so the name is looked up
  /// in the already-loaded discovery list by clinic id. Null when that clinic's
  /// doctor is not on a page currently held — the card then shows the location.
  String? _resolveDoctorName(Appointment appointment) {
    final clinicId = appointment.clinic?.id;

    if (clinicId == null) {
      return null;
    }

    for (final doctor in _homeController.doctors) {
      for (final clinic in doctor.clinics) {
        if (clinic.id == clinicId) {
          return doctor.fullName;
        }
      }
    }

    return null;
  }

  bool _isToday(String? sessionDate) =>
      sessionDate != null && sessionDate == DateFormatters.todayIso();

  Widget _buildDoctorsSection() {
    if (_homeController.isLoadingDoctors.value) {
      return const Padding(
        padding: EdgeInsets.symmetric(vertical: 40),
        child: Center(
          child: CircularProgressIndicator(
            strokeWidth: 2,
            color: AppColors.dark1Green,
          ),
        ),
      );
    }

    final errorMessage = _homeController.doctorsErrorMessage.value;

    if (errorMessage != null) {
      return Padding(
        padding: const EdgeInsets.symmetric(vertical: 32),
        child: Column(
          children: [
            Text(
              errorMessage,
              textAlign: TextAlign.center,
              style: const TextStyle(fontSize: 14, color: Colors.grey),
            ),
            const SizedBox(height: 12),
            TextButton(
              onPressed: () => _homeController.loadHomeData(forceReload: true),
              child: const Text(
                'إعادة المحاولة',
                style: TextStyle(
                  color: AppColors.green,
                  fontWeight: FontWeight.bold,
                ),
              ),
            ),
          ],
        ),
      );
    }

    final doctors = _homeController.doctors;

    if (doctors.isEmpty) {
      return Padding(
        padding: const EdgeInsets.symmetric(vertical: 40),
        child: Center(
          child: Text(
            'لا يوجد أطباء مطابقون للبحث',
            style: TextStyle(color: Colors.grey.shade600),
          ),
        ),
      );
    }

    return Column(
      children: [
        for (final doctor in doctors)
          Obx(
            () => DoctorCard(
              doctor: doctor,
              isExpanded: _homeController.expandedDoctorId.value == doctor.id,
              onToggleDetails: () =>
                  _homeController.toggleDoctorDetails(doctor.id),
              onBookClinic: (clinic) => _openBooking(doctor, clinic),
            ),
          ),
        if (_homeController.isLoadingMoreDoctors.value)
          const Padding(
            padding: EdgeInsets.symmetric(vertical: 16),
            child: Center(
              child: SizedBox(
                width: 22,
                height: 22,
                child: CircularProgressIndicator(
                  strokeWidth: 2,
                  color: AppColors.dark1Green,
                ),
              ),
            ),
          ),
      ],
    );
  }
}
