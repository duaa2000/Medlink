import 'dart:async';

import 'package:get/get.dart';

import '../core/network/api_result.dart';
import '../models/appointment.dart';
import '../models/doctor.dart';
import '../services/appointment_service.dart';
import '../services/doctor_service.dart';
import 'auth_controller.dart';

/// Single owner of the patient Home screen state.
///
/// Screens never call [DoctorService] or [AppointmentService] themselves, and
/// never derive availability, queue position or expected time — the server is
/// the sole authority for all of those.
class HomeController extends GetxController {
  HomeController({
    DoctorService? doctorService,
    AppointmentService? appointmentService,
  })  : _doctorService = doctorService ?? DoctorService(),
        _appointmentService = appointmentService ?? AppointmentService();

  /// One instance for the whole app, so Home state survives screen rebuilds.
  static HomeController get instance => Get.isRegistered<HomeController>()
      ? Get.find<HomeController>()
      : Get.put(HomeController(), permanent: true);

  /// Keeps typing from firing a request per keystroke against the public
  /// endpoint's 60-requests-per-minute limit.
  static const Duration _searchDebounce = Duration(milliseconds: 400);

  final DoctorService _doctorService;
  final AppointmentService _appointmentService;

  final RxList<Doctor> doctors = <Doctor>[].obs;
  final RxBool isLoadingDoctors = false.obs;
  final RxBool isLoadingMoreDoctors = false.obs;
  final RxnString doctorsErrorMessage = RxnString();
  final RxBool hasMoreDoctors = false.obs;

  /// Id of the doctor whose clinic details are expanded, if any.
  final Rxn<int> expandedDoctorId = Rxn<int>();

  /// Every active appointment, nearest session first. The Home screen shows
  /// one card per entry rather than picking a single "featured" one, since a
  /// patient may hold bookings with more than one doctor at once.
  final RxList<Appointment> upcomingAppointments = <Appointment>[].obs;

  /// The id of the appointment currently being cancelled, if any — only that
  /// one card shows a spinner, the rest stay interactive.
  final Rxn<int> cancellingAppointmentId = Rxn<int>();

  final RxString searchQuery = ''.obs;

  Timer? _searchDebounceTimer;
  int _page = 1;
  bool _hasLoaded = false;

  @override
  void onClose() {
    _searchDebounceTimer?.cancel();
    super.onClose();
  }

  /// Loads the first page of doctors and the featured appointment.
  ///
  /// Safe to call repeatedly; only the first call does the work unless
  /// [forceReload] is set, which is what pull-to-refresh uses.
  Future<void> loadHomeData({bool forceReload = false}) async {
    if (_hasLoaded && !forceReload) {
      return;
    }

    _hasLoaded = true;

    await Future.wait([
      _loadFirstDoctorPage(),
      refreshUpcomingAppointments(),
    ]);
  }

  // =========================
  // GET /api/v1/doctors
  // =========================

  Future<void> _loadFirstDoctorPage() async {
    isLoadingDoctors.value = true;
    doctorsErrorMessage.value = null;

    final result = await _doctorService.searchDoctors(
      query: searchQuery.value,
      page: 1,
    );

    isLoadingDoctors.value = false;

    switch (result) {
      case ApiSuccess(data: final page):
        _page = 1;
        doctors.assignAll(page.doctors);
        hasMoreDoctors.value = page.hasMore;
        expandedDoctorId.value = null;

      case ApiError(failure: final failure):
        doctors.clear();
        hasMoreDoctors.value = false;
        doctorsErrorMessage.value = _messageForDoctorsFailure(failure);
    }
  }

  /// Appends the next page. Driven by `has_more`, never by comparing counts.
  Future<void> loadMoreDoctors() async {
    if (!hasMoreDoctors.value ||
        isLoadingMoreDoctors.value ||
        isLoadingDoctors.value) {
      return;
    }

    isLoadingMoreDoctors.value = true;

    final result = await _doctorService.searchDoctors(
      query: searchQuery.value,
      page: _page + 1,
    );

    isLoadingMoreDoctors.value = false;

    // A failed page-append leaves the pages already shown untouched: dropping
    // them would lose the patient's place for a recoverable error.
    if (result case ApiSuccess(data: final page)) {
      _page++;
      doctors.addAll(page.doctors);
      hasMoreDoctors.value = page.hasMore;
    }
  }

  /// Search is applied by the server, so it covers every doctor rather than
  /// only the page currently loaded.
  void onSearchChanged(String query) {
    searchQuery.value = query;
    _searchDebounceTimer?.cancel();
    _searchDebounceTimer = Timer(_searchDebounce, _loadFirstDoctorPage);
  }

  void toggleDoctorDetails(int doctorId) {
    expandedDoctorId.value =
        expandedDoctorId.value == doctorId ? null : doctorId;
  }

  // =========================
  // GET /api/v1/patient/visits
  // =========================

  /// Loads every active appointment, nearest session first.
  ///
  /// The endpoint orders sessions newest-first, so this reverses that order
  /// locally for display — purely a sort, never a filter: it never reorders a
  /// queue or derives a time.
  Future<void> refreshUpcomingAppointments() async {
    final result = await _appointmentService.fetchUpcomingAppointments();

    switch (result) {
      case ApiSuccess(data: final appointments):
        upcomingAppointments.assignAll(_sortedByNearest(appointments));

      case ApiError(failure: final failure):
        upcomingAppointments.clear();

        // A refused session is terminal: credentials are cleared and Login is
        // shown. `PHONE_NOT_VERIFIED` arrives as `forbidden` and lands here too,
        // which is the documented handling — restart the OTP flow.
        if (failure.isSessionOver) {
          await AuthController.instance.endSession();
        }
    }
  }

  List<Appointment> _sortedByNearest(List<Appointment> appointments) {
    final sorted = [...appointments];

    sorted.sort((a, b) {
      final dateA = a.session?.sessionDate;
      final dateB = b.session?.sessionDate;

      if (dateA == null && dateB == null) return 0;
      if (dateA == null) return 1; // an appointment with no date sorts last
      if (dateB == null) return -1;

      // ISO dates sort correctly as plain strings.
      return dateA.compareTo(dateB);
    });

    return sorted;
  }

  // =========================
  // POST /api/v1/patient/visits/{visit}/cancel
  // =========================

  /// Returns `null` when the appointment was cancelled, otherwise the failure so
  /// the screen can explain it.
  ///
  /// The local copy is never trusted after a refusal: the list is re-fetched so
  /// every card shows its real state.
  Future<ApiFailure?> cancelAppointment(int appointmentId, {String? reason}) async {
    if (cancellingAppointmentId.value != null) {
      return null;
    }

    cancellingAppointmentId.value = appointmentId;

    final result = await _appointmentService.cancelAppointment(
      appointmentId,
      reason: reason,
    );

    cancellingAppointmentId.value = null;

    switch (result) {
      case ApiSuccess():
        await refreshUpcomingAppointments();

        return null;

      case ApiError(failure: final failure):
        await refreshUpcomingAppointments();

        return failure;
    }
  }

  String _messageForDoctorsFailure(ApiFailure failure) {
    return switch (failure.kind) {
      ApiFailureKind.network => 'لا يوجد اتصال بالإنترنت، يرجى المحاولة مرة أخرى',
      ApiFailureKind.server => 'الخدمة غير متاحة حاليًا، حاول مرة أخرى',
      ApiFailureKind.rateLimited =>
        'تم إرسال عدد كبير من الطلبات، يرجى المحاولة بعد قليل',
      _ => failure.serverMessage ?? 'تعذر تحميل قائمة الأطباء، حاول مرة أخرى',
    };
  }
}
