import 'package:flutter/material.dart';

/// حوار تأكيد الإلغاء — السبب **اختياري** منذ 2026-10-06 (§8.2): زر
/// التأكيد لا يُعطَّل على حقل فارغ.
///
/// يُعيد `null` إن تراجعت الموظفة، و`''` لإلغاء بلا سبب، وإلا السبب كما كُتب.
Future<String?> showCancelVisitDialog(
  BuildContext context,
  String patientName,
) {
  return showDialog<String>(
    context: context,
    builder: (_) => _CancelVisitDialog(patientName: patientName),
  );
}

/// الحوار يملك متحكم الحقل ويُتلفه في `dispose` الخاص به — أي بعد انتهاء
/// حركة الإغلاق فعلًا. إتلافه من المستدعي فور `await` يقع والحقل ما زال
/// مرسومًا أثناء الحركة، فيُسقط الإطار شاشة حمراء.
class _CancelVisitDialog extends StatefulWidget {
  const _CancelVisitDialog({required this.patientName});

  final String patientName;

  @override
  State<_CancelVisitDialog> createState() => _CancelVisitDialogState();
}

class _CancelVisitDialogState extends State<_CancelVisitDialog> {
  final TextEditingController _reason = TextEditingController();

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  void _close([String? result]) {
    FocusManager.instance.primaryFocus?.unfocus();
    Navigator.pop(context, result);
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: AlertDialog(
        title: const Text('إلغاء الموعد'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              'سيتم إلغاء موعد ${widget.patientName}. '
              'يمكنك كتابة سبب الإلغاء إن رغبت.',
            ),
            const SizedBox(height: 14),
            TextField(
              controller: _reason,
              textDirection: TextDirection.rtl,
              maxLength: 255,
              decoration: const InputDecoration(
                labelText: 'سبب الإلغاء (اختياري)',
                hintText: 'مثال: المريض اعتذر عن الحضور',
              ),
            ),
          ],
        ),
        actions: [
          TextButton(onPressed: _close, child: const Text('تراجع')),
          TextButton(
            onPressed: () => _close(_reason.text.trim()),
            child: const Text(
              'تأكيد الإلغاء',
              style: TextStyle(color: Color(0xFFD32F2F)),
            ),
          ),
        ],
      ),
    );
  }
}
