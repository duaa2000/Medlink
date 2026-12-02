import 'package:flutter/material.dart';

import '../models/booking_prompt.dart';

/// حوار تأكيد حجز/تأجيل — يعرض ما أرسله الخادم كما هو، ولا يُعيد الإرسال
/// إلا بموافقة صريحة (`true`). الإغلاق أو "تراجع" يُنهيان التبادل.
Future<bool> showBookingPromptDialog(
  BuildContext context,
  BookingPrompt prompt,
) async {
  final confirmed = await showDialog<bool>(
    context: context,
    builder: (dialogContext) {
      return Directionality(
        textDirection: TextDirection.rtl,
        child: AlertDialog(
          title: Text(prompt.title, textAlign: TextAlign.right),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            // تحت RTL تعني `start` اليمين.
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              for (final line in prompt.lines)
                Padding(
                  padding: const EdgeInsets.only(bottom: 6),
                  child: Text(line, textAlign: TextAlign.right),
                ),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: const Text('تراجع'),
            ),
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: Text(
                prompt.confirmLabel,
                style: const TextStyle(color: Color(0xFFD32F2F)),
              ),
            ),
          ],
        ),
      );
    },
  );
  return confirmed ?? false;
}
