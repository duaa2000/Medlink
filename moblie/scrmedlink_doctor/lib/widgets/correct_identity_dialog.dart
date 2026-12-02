import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../core/network/api_exception.dart';
import '../core/utils/validators.dart';
import '../models/queue_visit.dart';
import '../services/session_service.dart';

/// "تصحيح البيانات" لموعد واحد (§8.3): رقم هاتف أُدخل خطأً، واسم الحاضر
/// اختياريًا. لا يمسّ الرقم ولا الترتيب ولا الوقت المتوقع.
///
/// يُعيد الموعد كما أعاده الخادم بعد التصحيح، أو `null` إن تراجعت الموظفة.
/// الأخطاء تُعرض داخل الحوار نفسه فلا يضيع ما كُتب.
Future<QueueVisit?> showCorrectIdentityDialog(
  BuildContext context,
  QueueVisit visit, {
  SessionService? sessions,
}) {
  return showDialog<QueueVisit>(
    context: context,
    barrierDismissible: false,
    builder: (_) => _CorrectIdentityDialog(
      visit: visit,
      sessions: sessions ?? SessionService(),
    ),
  );
}

class _CorrectIdentityDialog extends StatefulWidget {
  const _CorrectIdentityDialog({required this.visit, required this.sessions});

  final QueueVisit visit;
  final SessionService sessions;

  @override
  State<_CorrectIdentityDialog> createState() => _CorrectIdentityDialogState();
}

class _CorrectIdentityDialogState extends State<_CorrectIdentityDialog> {
  late final TextEditingController _phone = TextEditingController(
    text: widget.visit.patientPhone,
  );
  late final TextEditingController _name = TextEditingController(
    text: widget.visit.displayName,
  );

  String? _phoneError;
  String? _nameError;
  String? _error;
  bool _saving = false;

  @override
  void dispose() {
    _phone.dispose();
    _name.dispose();
    super.dispose();
  }

  /// الاسم يُرسَل فقط إن عُدِّل: غيابه يُبقيه كما هو على الخادم، وإرسال
  /// الاسم المعروض كما هو قد يكتب اسم صاحب الحساب على الموعد بلا داعٍ.
  String? get _changedName {
    final name = _name.text.trim();
    return name == widget.visit.displayName ? null : name;
  }

  Future<void> _submit() async {
    final phone = _phone.text.trim();
    setState(() {
      _phoneError = Validators.syrianPhone(phone);
      _nameError = Validators.patientName(_name.text);
      _error = null;
    });
    if (_phoneError != null || _nameError != null) return;

    FocusManager.instance.primaryFocus?.unfocus();
    await _send(phone, confirmRelink: false);
  }

  Future<void> _send(String phone, {required bool confirmRelink}) async {
    setState(() => _saving = true);
    try {
      final updated = await widget.sessions.correctIdentity(
        widget.visit.id,
        phone: phone,
        attendeeName: _changedName,
        confirmRelink: confirmRelink,
      );
      if (mounted) Navigator.pop(context, updated);
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _saving = false);
      // الربط بمريض آخر لا يُطبَّق أبدًا من أول ضغطة (§8.3). وإن عاد الخادم
      // يسأل بعد التأكيد فذلك تغيّر في الحالة — لا يُعاد فتح الحوار.
      if (e.code == 'IDENTITY_RELINK_CONFIRMATION_REQUIRED' && !confirmRelink) {
        if (await _confirmRelink(e)) await _send(phone, confirmRelink: true);
        return;
      }
      setState(() {
        _phoneError = e.fieldErrors?['phone'];
        _nameError = e.fieldErrors?['attendee_name'];
        _error = e.message;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _saving = false;
        _error = 'حدث خطأ غير متوقَّع، حاول مرة أخرى.';
      });
    }
  }

  Future<bool> _confirmRelink(ApiException e) async {
    final existing = e.details?['existing_patient'] as Map<String, dynamic>?;
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialogContext) {
        return Directionality(
          textDirection: TextDirection.rtl,
          child: AlertDialog(
            title: const Text('ربط الموعد بمريض آخر؟'),
            content: Text(
              existing == null
                  ? e.message
                  : 'الرقم ${existing['phone']} يخصّ ${existing['name']}، '
                        'ولديه سجل سابق في العيادة. هل تريد ربط هذا الموعد بحسابه؟',
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, false),
                child: const Text('تراجع'),
              ),
              TextButton(
                onPressed: () => Navigator.pop(dialogContext, true),
                child: const Text('ربط الموعد'),
              ),
            ],
          ),
        );
      },
    );
    return confirmed ?? false;
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: AlertDialog(
        title: const Text('تصحيح بيانات المريض'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Text(
                'صحّح رقم الهاتف أو الاسم إن أُدخل خطأً. '
                'رقم الدور ووقت الموعد لا يتغيّران.',
                style: TextStyle(fontSize: 13),
              ),
              const SizedBox(height: 14),
              TextField(
                controller: _phone,
                enabled: !_saving,
                keyboardType: TextInputType.phone,
                inputFormatters: [
                  FilteringTextInputFormatter.digitsOnly,
                  LengthLimitingTextInputFormatter(10),
                ],
                decoration: InputDecoration(
                  labelText: 'رقم الهاتف',
                  hintText: '09xxxxxxxx',
                  errorText: _phoneError,
                ),
              ),
              const SizedBox(height: 8),
              TextField(
                controller: _name,
                enabled: !_saving,
                keyboardType: TextInputType.name,
                inputFormatters: [
                  FilteringTextInputFormatter.deny(RegExp(r'[0-9٠-٩]')),
                ],
                decoration: InputDecoration(
                  labelText: 'اسم المريض',
                  errorText: _nameError,
                ),
              ),
              if (_error != null) ...[
                const SizedBox(height: 12),
                Text(
                  _error!,
                  style: const TextStyle(
                    fontSize: 13,
                    fontWeight: FontWeight.w700,
                    color: Color(0xFFD32F2F),
                  ),
                ),
              ],
            ],
          ),
        ),
        actions: [
          TextButton(
            onPressed: _saving ? null : () => Navigator.pop(context),
            child: const Text('تراجع'),
          ),
          TextButton(
            onPressed: _saving ? null : _submit,
            child: _saving
                ? const SizedBox(
                    width: 18,
                    height: 18,
                    child: CircularProgressIndicator(strokeWidth: 2),
                  )
                : const Text('حفظ التصحيح'),
          ),
        ],
      ),
    );
  }
}
