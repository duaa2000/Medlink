import 'package:flutter/material.dart';
import 'core/theme/app_theme.dart';
import 'screens/secretary/hom2-screen.dart';

void main() {
  runApp(const MedLinkApp());
}

class MedLinkApp extends StatelessWidget {
  const MedLinkApp({super.key});

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: MaterialApp(
        debugShowCheckedModeBanner: false,
        title: 'MedLink',
        theme: AppTheme.lightTheme,
        home: const HomeEmptyScreen(),
      ),
    );
  }
}
