import '../core/utils/wall_clock.dart';

/// أرقام سعة الجلسة (STAFF_API_DOCS.md §7.1/§7.2) — كلها للعرض فقط، لا
/// حساب محليًا لأي قرار قبول/رفض (الخادم هو المرجع الوحيد للسعة).
class SessionCapacity {
  const SessionCapacity({
    required this.maxPatients,
    required this.bookedCount,
    required this.remainingCapacity,
    required this.advanceCount,
    required this.dailyCount,
    required this.overCapacityCount,
    this.advanceBookingQuota,
    this.remainingAdvanceQuota,
  });

  factory SessionCapacity.fromJson(Map<String, dynamic> json) {
    return SessionCapacity(
      maxPatients: json['max_patients'] as int,
      bookedCount: json['booked_count'] as int,
      remainingCapacity: json['remaining_capacity'] as int,
      advanceCount: json['advance_count'] as int,
      dailyCount: json['daily_count'] as int,
      overCapacityCount: json['over_capacity_count'] as int,
      advanceBookingQuota: json['advance_booking_quota'] as int?,
      remainingAdvanceQuota: json['remaining_advance_quota'] as int?,
    );
  }

  final int maxPatients;
  final int bookedCount;
  final int remainingCapacity;
  final int advanceCount;
  final int dailyCount;
  final int overCapacityCount;
  final int? advanceBookingQuota;
  final int? remainingAdvanceQuota;
}

/// جلسة عمل يومية فعلية، مُولَّدة من الجدول الأسبوعي (STAFF_API_DOCS §7.1).
/// `startTime`/`endTime` هما القيمتان المُلقَطتان على هذه الجلسة تحديدًا —
/// المصدر الصحيح لتوليد أوقات "إضافة مريض"، لا Template الأسبوعي الحيّ
/// (الذي قد يُعدَّل لاحقًا دون أن يمسّ يومًا سبق توليده).
class ClinicSession {
  const ClinicSession({
    required this.id,
    required this.sessionDate,
    required this.startTime,
    required this.endTime,
    required this.status,
    required this.isStarted,
    required this.canStart,
    required this.delayMinutes,
    required this.capacity,
    this.plannedStartAt,
    this.actualStartedAt,
  });

  factory ClinicSession.fromJson(Map<String, dynamic> json) {
    return ClinicSession(
      id: json['id'] as int,
      sessionDate: json['session_date'] as String,
      startTime: json['start_time'] as String,
      endTime: json['end_time'] as String,
      status: json['status'] as String,
      isStarted: json['is_started'] as bool? ?? false,
      canStart: json['can_start'] as bool? ?? false,
      delayMinutes: json['delay_minutes'] as int? ?? 0,
      // تُعرض كساعة على الرئيسية — قراءة حرفية لا تحويل UTC (راجع WallClock).
      plannedStartAt: WallClock.parse(json['planned_start_at'] as String?),
      actualStartedAt: WallClock.parse(json['actual_started_at'] as String?),
      capacity: SessionCapacity.fromJson(
        json['capacity'] as Map<String, dynamic>,
      ),
    );
  }

  final int id;

  /// بصيغة "YYYY-MM-DD".
  final String sessionDate;

  /// بصيغة "HH:mm" — مُلقَطة وقت توليد هذه الجلسة (راجع تعليق الصنف).
  final String startTime;
  final String endTime;

  /// open, paused, completed, cancelled.
  final String status;

  final bool isStarted;

  /// حالة زر "ابدأ استقبال المواعيد" — من الخادم حصرًا، لا من ساعة الجهاز.
  final bool canStart;
  final int delayMinutes;

  final SessionCapacity capacity;

  /// البدء **المخطط** — خطة لا حدث. يُعرض تحت الزر المعطَّل ليعرف الطاقم
  /// متى يصبح البدء ممكنًا (§7.8).
  final DateTime? plannedStartAt;

  /// لحظة تأكيد الطاقم أن الطبيب بدأ فعلًا. `null` تعني أن المعاينات لم
  /// تبدأ مهما قالت الساعة (§7.8).
  final DateTime? actualStartedAt;

  /// الجلسة متوقفة مؤقتًا — لا تُقبل فيها حجوزات جديدة حتى الاستئناف (§7.4).
  bool get isPaused => status == 'paused';

  bool get isOpen => status == 'open';

  /// تحكّم الاستقبال (إيقاف/استئناف) يظهر فقط لجلسة بدأت فعلًا وما زالت
  /// مفتوحة أو متوقفة — قبل البدء لا شيء يُوقَف، واليوم المنتهي لا يُستأنف (§7.4).
  bool get canControlIntake => isStarted && (isOpen || isPaused);
}
