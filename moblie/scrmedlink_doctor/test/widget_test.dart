import 'package:flutter_test/flutter_test.dart';
import 'package:scrmedlink/main.dart';

void main() {
  testWidgets('App builds login screen', (WidgetTester tester) async {
    await tester.pumpWidget(const MedLinkApp());

    expect(find.text('مدير العيادة الذكي'), findsOneWidget);
    expect(find.text('دخول'), findsOneWidget);
  });
}
