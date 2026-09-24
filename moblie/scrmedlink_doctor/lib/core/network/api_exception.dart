/// فشل نداء واحد من واجهة v1 المغلَّفة، برسالة عربية جاهزة للعرض.
///
/// `errors.details` (STAFF_API_DOCS.md §2) تصل عند فشل التحقق (422) مفتاحة
/// بأسماء الحقول — تُحفَظ في [fieldErrors] لعرض كل رسالة تحت حقلها مباشرة،
/// بدل رسالة عامة واحدة لا تدلّ على أي حقل تحديدًا.
class ApiException implements Exception {
  const ApiException(
    this.message, {
    this.code,
    this.fieldErrors,
    this.capacityDetails,
    this.details,
    this.postponement,
  });

  final String message;

  /// `errors.code` من المغلّف — للتفرّع البرمجي، لا `message` (قد تتغيّر).
  final String? code;

  final Map<String, String>? fieldErrors;

  /// `errors.details` كما وصل تمامًا. [fieldErrors] يُسطِّحه لرسالة نصية لكل
  /// حقل، وهو ما يكفي لفشل التحقق (422) لكنه يُسقط القيم المركَّبة — مثل
  /// `CURRENT_PATIENT_EXISTS` التي تحمل كائنَي مريض كاملين (§8.1a). تُقرأ
  /// هذه عند الحاجة لتلك البنية.
  final Map<String, dynamic>? details;

  /// `errors.capacity` — يصل حصرًا مع الكود `OVER_CAPACITY_CONFIRMATION_REQUIRED`
  /// (STAFF_API_DOCS.md §7.9): `{max_patients, current:{...}, resulting:{...}}`.
  /// يُترك خامًا (لا نموذج مخصَّص) لأنه استخدام واحد محدود، لا شكل عام متكرر.
  final Map<String, dynamic>? capacityDetails;

  /// `errors.postponement` — يصل حصرًا مع `POSTPONE_CONFIRMATION_REQUIRED`
  /// (§7.7): عدد المواعيد المتأثرة، ولكل موعد وقته المنشور الآن وما سيصير
  /// إليه. يُعرض للموظفة كما هو قبل أي تأكيد.
  final Map<String, dynamic>? postponement;

  @override
  String toString() => message;
}
