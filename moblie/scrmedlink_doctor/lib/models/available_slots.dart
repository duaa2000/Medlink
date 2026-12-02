import '../core/utils/wall_clock.dart';

/// موضع واحد يمكن لحجز جديد أخذه الآن (STAFF_API_DOCS §7.9a).
///
/// [slotKey] معرِّف معتم: لا يُعرض أبدًا ولا يُشتق منه وقت أو ترتيب، ويُعاد
/// كما هو في `slot_key` عند الحجز. [time] هو الوقت المتوقَّع الذي سيُنشر به
/// الحجز — تقدير قد يتأخر ولا يتقدّم.
class AvailableSlot {
  const AvailableSlot({required this.slotKey, required this.time});

  final int slotKey;
  final DateTime time;
}

/// لقطة من الأوقات المتاحة لجلسة واحدة، لا حجز ولا احتجاز: قد يأخذ موظف آخر
/// أو مريض أيّ موضع منها قبل الإرسال (§7.9a). تُحفَظ في الذاكرة فقط.
class AvailableSlots {
  const AvailableSlots({
    required this.sessionId,
    required this.defaultSlotKey,
    required this.slots,
  });

  factory AvailableSlots.fromJson(Map<String, dynamic> json) {
    final raw = json['slots'] as List<dynamic>? ?? const [];
    final slots = <AvailableSlot>[];
    for (final item in raw) {
      final map = item as Map<String, dynamic>;
      final time = WallClock.parse(map['time'] as String?);
      final key = map['slot_key'] as int?;
      if (time != null && key != null) {
        slots.add(AvailableSlot(slotKey: key, time: time));
      }
    }
    return AvailableSlots(
      sessionId: json['session_id'] as int,
      defaultSlotKey: json['default_slot_key'] as int?,
      slots: slots,
    );
  }

  final int sessionId;

  /// أبكر موضع — يُحدَّد مسبقًا ليبقى الحجز الاعتيادي ضغطة واحدة.
  final int? defaultSlotKey;

  /// بترتيب الطابور كما أرسله الخادم — لا يُعاد فرزها.
  final List<AvailableSlot> slots;
}
