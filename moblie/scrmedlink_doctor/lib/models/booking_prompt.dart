import '../core/network/api_exception.dart';
import 'booking_confirmations.dart';

/// تأكيد يطلبه الخادم بردّ 409 قبل إنشاء حجز (§7.9) أو تأجيل (§7.7)، مبني
/// كله من الردّ نفسه — لا أرقام ولا أوقات تُحسب محليًا.
///
/// [next] هي الأعلام الكاملة للمحاولة التالية عند الموافقة: ما سبق تأكيده
/// في هذا التبادل مضافًا إليه علم هذا التأكيد.
class BookingPrompt {
  const BookingPrompt({
    required this.title,
    required this.lines,
    required this.confirmLabel,
    required this.next,
  });

  final String title;
  final List<String> lines;
  final String confirmLabel;
  final BookingConfirmations next;

  /// يُعيد `null` إن لم يكن الردّ طلب تأكيد، **أو** إن كان يطلب تأكيدًا
  /// أُرسل فعلًا في هذا التبادل — فالخادم لا يعيد السؤال عن شيء مؤكَّد إلا
  /// إن تغيّرت الحالة، وإعادة فتح الحوار حينها حلقة لا تنتهي.
  static BookingPrompt? fromException(
    ApiException e,
    BookingConfirmations sent,
  ) {
    switch (e.code) {
      case 'OVER_CAPACITY_CONFIRMATION_REQUIRED':
        final capacity = e.capacityDetails;
        if (sent.overCapacity || capacity == null) return null;
        return _overCapacity(capacity, sent);

      case 'SCHEDULE_DRIFT_CONFIRMATION_REQUIRED':
      case 'POSTPONE_SCHEDULE_DRIFT_CONFIRMATION_REQUIRED':
        final placement = e.details?['placement_time'] as String?;
        // نفس الموضع الذي أُكّد يُطلب ثانيةً = حلقة. موضع مختلف = تغيّر الطابور
        // تحت القفل، وهو نتيجة جديدة تستحق عرضها (§7.9).
        if (sent.scheduleDrift && placement == sent.confirmedPlacementTime) {
          return null;
        }
        return BookingPrompt(
          title: 'تأكيد وقت الموعد',
          lines: [e.message],
          confirmLabel: 'تأكيد',
          next: sent.withScheduleDrift(placement),
        );

      case 'ADVANCE_QUOTA_CONFIRMATION_REQUIRED':
        if (sent.advanceQuota) return null;
        return _advanceQuota(e, sent);
    }
    return null;
  }

  static BookingPrompt _overCapacity(
    Map<String, dynamic> capacity,
    BookingConfirmations sent,
  ) {
    final current = capacity['current'] as Map<String, dynamic>?;
    final resulting = capacity['resulting'] as Map<String, dynamic>?;
    return BookingPrompt(
      title: 'تجاوز السعة المخطَّطة',
      lines: [
        'سيتجاوز هذا الحجز السعة المخططة لهذه الجلسة '
            '(${capacity['max_patients']} مريضًا).',
        if (current != null)
          'الحالي: ${current['active_booked_visits']} محجوز '
              '(${current['over_capacity_count']} تجاوز)',
        if (resulting != null)
          'بعد هذا الحجز: ${resulting['active_booked_visits']} محجوز '
              '(${resulting['over_capacity_count']} تجاوز)',
      ],
      confirmLabel: 'تأكيد المتابعة رغم تجاوز السعة',
      next: sent.withOverCapacity(),
    );
  }

  static BookingPrompt _advanceQuota(
    ApiException e,
    BookingConfirmations sent,
  ) {
    final quota = e.details?['advance_quota'] as Map<String, dynamic>?;
    return BookingPrompt(
      title: 'تجاوز حصة الحجز المسبق',
      lines: [
        e.message,
        if (quota != null) ...[
          'حصة الحجز المسبق: ${quota['quota']}',
          'المسبق المحجوز: ${quota['advance_booked_now']} الآن، '
              'و${quota['advance_booked_after']} بعد هذا الحجز',
          'السعة اليومية: ${quota['daily_capacity_now']} الآن، '
              'و${quota['daily_capacity_after']} بعد هذا الحجز',
        ],
      ],
      confirmLabel: 'تأكيد',
      next: sent.withAdvanceQuota(),
    );
  }
}
