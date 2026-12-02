import '../core/utils/wall_clock.dart';

/// حالة الموعد كما يرسلها الخادم (STAFF_API_DOCS §7.3/§8.1).
///
/// `called` لم يعد يُنتَج من أي مسار في الخادم، لكنه يبقى مقبولًا كمصدر
/// للصفوف القديمة السابقة لتغيير النموذج التشغيلي (2026-09-20)، لذا نقرؤه
/// ولا نُنتجه.
enum VisitStatus {
  booked,
  called,
  inProgress,
  completed,
  noShow,
  cancelled,
  deferred;

  static VisitStatus fromJson(String? value) {
    switch (value) {
      case 'called':
        return VisitStatus.called;
      case 'in_progress':
        return VisitStatus.inProgress;
      case 'completed':
        return VisitStatus.completed;
      case 'no_show':
        return VisitStatus.noShow;
      case 'cancelled':
        return VisitStatus.cancelled;
      case 'deferred':
        return VisitStatus.deferred;
      default:
        return VisitStatus.booked;
    }
  }

  /// الحالات التي ما زالت العيادة مدينة فيها بمعاينة للمريض (§7.5).
  bool get isActive =>
      this == VisitStatus.booked ||
      this == VisitStatus.called ||
      this == VisitStatus.inProgress ||
      this == VisitStatus.deferred;

  /// ينتظر دوره — الحالات التي تقبل "معاينة الآن" وتصحيح البيانات (§8.1a، §8.3).
  bool get isWaiting =>
      this == VisitStatus.booked ||
      this == VisitStatus.called ||
      this == VisitStatus.deferred;

  /// نصوص العرض — مطابقة حرفيًا لِما تعرضه لوحة الويب (`ui.js`
  /// STATUS_LABELS) حتى لا تختلف تسمية الحالة نفسها بين السطحين.
  String get label {
    switch (this) {
      case VisitStatus.booked:
        return 'منتظر';
      case VisitStatus.called:
        return 'تمت المناداة';
      case VisitStatus.inProgress:
        return 'جارٍ الآن';
      case VisitStatus.completed:
        return 'تمت المعاينة';
      case VisitStatus.noShow:
        return 'لم يحضر';
      case VisitStatus.deferred:
        return 'متأخر';
      case VisitStatus.cancelled:
        return 'ملغى';
    }
  }

  /// حالة نهائية لا إجراء عليها (`ui.js` TERMINAL).
  bool get isTerminal =>
      this == VisitStatus.completed ||
      this == VisitStatus.noShow ||
      this == VisitStatus.cancelled;

  /// قيمة الفلترة كما يرسلها الخادم.
  String get apiValue {
    switch (this) {
      case VisitStatus.booked:
        return 'booked';
      case VisitStatus.called:
        return 'called';
      case VisitStatus.inProgress:
        return 'in_progress';
      case VisitStatus.completed:
        return 'completed';
      case VisitStatus.noShow:
        return 'no_show';
      case VisitStatus.deferred:
        return 'deferred';
      case VisitStatus.cancelled:
        return 'cancelled';
    }
  }
}

/// موعد واحد في طابور جلسة (STAFF_API_DOCS §7.3).
class QueueVisit {
  const QueueVisit({
    required this.id,
    required this.status,
    required this.patientName,
    required this.patientPhone,
    required this.bookingChannel,
    required this.isOverCapacity,
    this.internalQueueNumber,
    this.queueNumber,
    this.expectedTime,
    this.attendeeName,
    this.cancellationReason,
  });

  factory QueueVisit.fromJson(Map<String, dynamic> json) {
    final patient = json['patient'] as Map<String, dynamic>?;
    return QueueVisit(
      id: json['id'] as int,
      internalQueueNumber: json['internal_queue_number'] as int?,
      queueNumber: json['queue_number'] as int?,
      expectedTime: WallClock.parse(json['expected_time'] as String?),
      status: VisitStatus.fromJson(json['status'] as String?),
      patientName: patient?['full_name'] as String? ?? '',
      patientPhone: patient?['phone'] as String? ?? '',
      attendeeName: json['attendee_name'] as String?,
      bookingChannel: json['booking_channel'] as String? ?? 'advance',
      isOverCapacity: json['is_over_capacity'] as bool? ?? false,
      cancellationReason: json['cancellation_reason'] as String?,
    );
  }

  final int id;

  /// مفتاح الترتيب الداخلي — **للفرز فقط، لا يُعرض أبدًا**: قيمه تسير بخطوة
  /// 1000 فعرضها يُظهر للمريض رقمًا مثل 2000 (§7.3 قاعدة 3). `null` لمريض
  /// عُوين قبل دوره فأُفرغ موضعه (§7.3 قاعدة 9، v11).
  final int? internalQueueNumber;

  /// الرقم الذي يُعرض للمريض، **كما هو تمامًا**: لا فهرس مصفوفة ولا إعادة
  /// ترقيم لسدّ فجوة. `null` في ثلاث حالات (§7.3 قاعدة 5): مُدخَل في فجوة،
  /// موعد مُفرَغ (ملغى/لم يحضر/مؤجَّل)، أو مريض عُوين قبل دوره.
  final int? queueNumber;

  /// وقت مشتق من الخادم، قد يتأخر ولا يتقدّم أبدًا. لا يُحسب محليًا (§12).
  final DateTime? expectedTime;

  final VisitStatus status;
  final String patientName;
  final String patientPhone;

  /// اسم المرافق حين يحضر غير المريض نفسه — يُعرض بجانب اسم المريض (§7.3).
  final String? attendeeName;

  final String bookingChannel;

  /// لقطة لحظة الإنشاء لا الحالة الحالية للجلسة — تُعرض كتاريخ لا كتحذير
  /// راهن (§7.3).
  final bool isOverCapacity;

  final String? cancellationReason;

  /// ما يُعرض في دائرة الرقم: الرقم الحقيقي أو شرطة للحالة غير المرقَّمة.
  String get displayNumber => queueNumber?.toString() ?? '—';

  bool get hasQueueNumber => queueNumber != null;

  /// منتظر بلا رقم — مُدخَل في فجوة: "يحصل على رقمه عند المناداة".
  bool get awaitsNumber => status.isWaiting && queueNumber == null;

  /// عُوين قبل دوره فأُفرغ موضعه ورقمه (v11) — لا يُعرض له "عند المناداة"
  /// أبدًا، فهو في الغرفة أو انتهى (§7.3 قاعدة 5).
  bool get wasExaminedOutOfTurn =>
      (status == VisitStatus.inProgress || status == VisitStatus.completed) &&
      queueNumber == null &&
      internalQueueNumber == null;

  /// الاسم الذي يجب عرضه بارزًا في كل مكان: الحاضر الفعلي إن اختلف عن
  /// صاحب الحساب، وإلا صاحب الحساب نفسه. `patients.full_name` لا يُعاد
  /// تسميته أبدًا عند الحجز بحساب موجود مسبقًا (قد يخص شخصًا آخر تمامًا —
  /// أحد والدَي الحاضر مثلًا)، فعرضه بارزًا بدل اسم الحاضر الفعلي يُظهر
  /// اسمًا خاطئًا للموظفة عند حضور المريض.
  String get displayName => attendeeName ?? patientName;

  /// هل يطابق [query] أيًّا من الاسمين — الحاضر الفعلي أو صاحب الحساب —
  /// لأن الموظفة قد تعرف أحدهما فقط.
  bool matchesSearch(String query) =>
      patientName.contains(query) || (attendeeName?.contains(query) ?? false);
}

/// طابور جلسة كامل كما يرجع من `GET /sessions/{id}/visits` (§7.3).
class SessionQueue {
  const SessionQueue({
    required this.items,
    required this.total,
    this.currentPatient,
  });

  factory SessionQueue.fromJson(Map<String, dynamic> json) {
    final items = (json['items'] as List<dynamic>? ?? const [])
        .map((item) => QueueVisit.fromJson(item as Map<String, dynamic>))
        .toList();
    final current = json['current_patient'] as Map<String, dynamic>?;
    final counts = json['counts'] as Map<String, dynamic>?;

    return SessionQueue(
      items: items,
      currentPatient: current == null ? null : QueueVisit.fromJson(current),
      total: counts?['total'] as int? ?? items.length,
    );
  }

  /// مرتَّبة تصاعديًا بـ`internal_queue_number` من الخادم — لا يُعاد فرزها
  /// محليًا ولا تُجمَّع حسب قناة الحجز (§7.3 قاعدة 1).
  final List<QueueVisit> items;

  /// الموعد الوحيد الذي حالته `in_progress`، أو `null` إن كانت الغرفة
  /// شاغرة. إسقاط جاهز من الخادم لا يحتاج مسح [items] (§7.3 قاعدة 8).
  final QueueVisit? currentPatient;

  final int total;

  /// المنتظرون: كل ما لم ينتهِ بعد، عدا من هو قيد المعاينة الآن.
  List<QueueVisit> get waiting => items
      .where((v) => v.status.isActive && v.status != VisitStatus.inProgress)
      .toList();
}
