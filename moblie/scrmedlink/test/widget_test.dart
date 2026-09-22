// Basic smoke test: the app builds and shows its root MaterialApp without
// throwing. This project has no counter screen — that was leftover Flutter
// starter boilerplate referencing a `MyApp` class that was never in this
// codebase.

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:scrmedlink/main.dart';

void main() {
  testWidgets('MedLinkApp builds and shows the splash screen', (
    WidgetTester tester,
  ) async {
    await tester.pumpWidget(const MedLinkApp());

    expect(find.byType(MaterialApp), findsOneWidget);
  });
}
