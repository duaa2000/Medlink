import 'package:flutter/material.dart';
import '../constants/app_colors.dart';

class AppTheme {
  static ThemeData lightTheme = ThemeData(
    useMaterial3: true,

    fontFamily: 'Tajawal',

    scaffoldBackgroundColor: AppColors.white,

    colorScheme: ColorScheme.fromSeed(
      seedColor: AppColors.green,
      primary: AppColors.green,
      secondary: AppColors.navyBlue,
    ),

    textTheme: const TextTheme(
      headlineLarge: TextStyle(
        fontSize: 24,
        fontWeight: FontWeight.bold,
        color: AppColors.navyBlue,
      ),

      headlineMedium: TextStyle(
        fontSize: 20,
        fontWeight: FontWeight.bold,
        color: AppColors.navyBlue,
      ),

      titleLarge: TextStyle(
        fontSize: 18,
        fontWeight: FontWeight.w600,
        color: AppColors.navyBlue,
      ),

      bodyLarge: TextStyle(
        fontSize: 16,
        color: AppColors.navyBlue,
      ),

      bodyMedium: TextStyle(
        fontSize: 14,
        color: AppColors.darkGray,
      ),

      bodySmall: TextStyle(
        fontSize: 12,
        color: AppColors.darkGray,
      ),
    ),
  );
}