/// إعدادات العيادة الكاملة (STAFF_API_DOCS.md §5).
///
/// ملاحظة تحويل: `examination_fee` يصل من الخادم **نصًّا** لا رقمًا (decimal
/// cast في Laravel)، لذا يُحوَّل هنا لعرضه، ويُرسَل رقمًا عند الحفظ (الخادم
/// يقبل numeric ويُعيده لاحقًا نصًّا مجددًا).
class ClinicSettings {
  const ClinicSettings({
    required this.clinicId,
    required this.showPhoneToPatients,
    required this.standardAppointmentDurationMinutes,
    required this.advanceBookingWindowDays,
    required this.dailyBookingEnabled,
    required this.allowPatientTimeSelection,
    required this.status,
    this.addressText,
    this.contactPhone,
    this.timezone,
    this.examinationFee,
    this.patientNotes,
    this.dailyBookingOpensMinutesBefore,
    this.dailyBookingOpensAt,
    this.dailyBookingOpensDaysBefore = 0,
    this.dailyBookingClosesMinutesBefore,
  });

  factory ClinicSettings.fromJson(Map<String, dynamic> json) {
    return ClinicSettings(
      clinicId: json['clinic_id'] as int,
      addressText: json['address_text'] as String?,
      contactPhone: json['contact_phone'] as String?,
      showPhoneToPatients: json['show_phone_to_patients'] as bool? ?? false,
      timezone: json['timezone'] as String?,
      examinationFee: json['examination_fee'] as String?,
      patientNotes: json['patient_notes'] as String?,
      standardAppointmentDurationMinutes:
          json['standard_appointment_duration_minutes'] as int? ?? 15,
      advanceBookingWindowDays:
          json['advance_booking_window_days'] as int? ?? 7,
      dailyBookingEnabled: json['daily_booking_enabled'] as bool? ?? false,
      dailyBookingOpensMinutesBefore:
          json['daily_booking_opens_minutes_before'] as int?,
      dailyBookingOpensAt: json['daily_booking_opens_at'] as String?,
      dailyBookingOpensDaysBefore:
          json['daily_booking_opens_days_before'] as int? ?? 0,
      dailyBookingClosesMinutesBefore:
          json['daily_booking_closes_minutes_before'] as int?,
      allowPatientTimeSelection:
          json['allow_patient_time_selection'] as bool? ?? false,
      status: json['status'] as String? ?? 'active',
    );
  }

  final int clinicId;
  final String? addressText;
  final String? contactPhone;
  final bool showPhoneToPatients;
  final String? timezone;

  /// كنص عشري كما يرسله الخادم، مثل "50000.00".
  final String? examinationFee;

  /// تعليمات تظهر للمريض عند الحجز — اختيارية دومًا.
  final String? patientNotes;

  final int standardAppointmentDurationMinutes;
  final int advanceBookingWindowDays;
  final bool dailyBookingEnabled;
  final int? dailyBookingOpensMinutesBefore;

  /// وقت مطلق "HH:mm" لفتح نافذة الحجز اليومي، **وهو المرجع حين يُضبَط**
  /// (STAFF_API_DOCS §5.1، أُضيف 2026-09-16). `null` يعني أن العيادة تعتمد
  /// [dailyBookingOpensMinutesBefore] بدلًا منه — وهو سلوك كل العيادات قبل
  /// وجود هذا الحقل.
  final String? dailyBookingOpensAt;

  /// أي يوم يقع فيه [dailyBookingOpensAt]: `0` صباح يوم الجلسة نفسه، `1`
  /// مساء اليوم السابق. ليس عدد أيام حرًّا — الخادم يقبل 0 أو 1 فقط.
  final int dailyBookingOpensDaysBefore;

  final int? dailyBookingClosesMinutesBefore;
  final bool allowPatientTimeSelection;

  /// حالة اشتراك العيادة في MedLink — **للقراءة فقط**، تديرها إدارة MedLink
  /// لا الطاقم، ومحظور إرسالها في التحديث.
  final String status;

  /// هل للعيادة إزاحة نسبية محفوظة؟ تُعاد كما هي عند الحفظ للحفاظ على
  /// إعدادها الاحتياطي، ولأن قاعدة `lte` للإغلاق تحتاج معاملها حاضرًا في
  /// الطلب وإلا فشل التحقق برسالة عن حقل لا تراه الموظفة (مطابقة للويب).
  bool get hasStoredOffset => dailyBookingOpensMinutesBefore != null;

  /// كلفة المعاينة كعدد صحيح، جاهزة لحقل نصي في الواجهة.
  int? get examinationFeeAsInt {
    final value = examinationFee;
    if (value == null || value.isEmpty) return null;
    return double.tryParse(value)?.round();
  }
}
