/// أعلام التأكيد المرسلة مع حجز (§7.9) أو تأجيل (§7.7).
///
/// كلها مُنزَلة في المحاولة الأولى. الخادم يطلبها واحدًا تلو الآخر بردّ
/// 409، فيُرفَع كل علم بتأكيد صريح من الموظفة ويبقى ما سبق تأكيده مرفوعًا
/// في المحاولة التالية — وإلا عاد الخادم يسأل عنه من جديد.
class BookingConfirmations {
  const BookingConfirmations({
    this.overCapacity = false,
    this.scheduleDrift = false,
    this.confirmedPlacementTime,
    this.advanceQuota = false,
  });

  final bool overCapacity;
  final bool scheduleDrift;

  /// `errors.details.placement_time` كما عُرض على الموظفة حرفيًا — يقبل
  /// الخادم التأكيد فقط إن بقي الموضع، بعد إعادة الحساب تحت القفل، هو نفسه.
  final String? confirmedPlacementTime;

  final bool advanceQuota;

  BookingConfirmations withOverCapacity() => _copy(overCapacity: true);

  BookingConfirmations withScheduleDrift(String? placementTime) =>
      _copy(scheduleDrift: true, confirmedPlacementTime: placementTime);

  BookingConfirmations withAdvanceQuota() => _copy(advanceQuota: true);

  BookingConfirmations _copy({
    bool? overCapacity,
    bool? scheduleDrift,
    String? confirmedPlacementTime,
    bool? advanceQuota,
  }) {
    return BookingConfirmations(
      overCapacity: overCapacity ?? this.overCapacity,
      scheduleDrift: scheduleDrift ?? this.scheduleDrift,
      confirmedPlacementTime:
          confirmedPlacementTime ?? this.confirmedPlacementTime,
      advanceQuota: advanceQuota ?? this.advanceQuota,
    );
  }

  /// الأعلام المرفوعة فقط — المنزَلة هي القيمة الافتراضية لدى الخادم.
  Map<String, dynamic> toBody() => {
    if (overCapacity) 'confirm_over_capacity': true,
    if (scheduleDrift) 'confirm_schedule_drift': true,
    if (confirmedPlacementTime != null)
      'confirmed_placement_time': confirmedPlacementTime,
    if (advanceQuota) 'confirm_advance_quota': true,
  };
}
