import 'package:flutter/material.dart';
import '../constants/app_colors.dart';

/// The app's single styling layer.
///
/// Only visual properties live here: colors, typography, radii, elevation and
/// the default look of buttons, inputs, cards, dialogs and snackbars. No
/// screen behaviour, navigation or data handling is affected by this file.
class AppTheme {
  static const double _pillRadius = 30;
  static const double _cardRadius = 16;
  static const double _fieldRadius = 14;

  static ThemeData lightTheme = ThemeData(
    useMaterial3: true,

    fontFamily: 'Tajawal',

    scaffoldBackgroundColor: AppColors.lightGreen,

    colorScheme: ColorScheme.fromSeed(
      seedColor: AppColors.green,
      primary: AppColors.green,
      secondary: AppColors.navyBlue,
      surface: AppColors.white,
      error: AppColors.red,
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

      titleMedium: TextStyle(
        fontSize: 16,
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

      labelLarge: TextStyle(
        fontSize: 15,
        fontWeight: FontWeight.bold,
        color: AppColors.white,
      ),
    ),

    appBarTheme: const AppBarTheme(
      backgroundColor: AppColors.white,
      foregroundColor: AppColors.navyBlue,
      surfaceTintColor: AppColors.white,
      elevation: 0,
      centerTitle: true,
      titleTextStyle: TextStyle(
        fontFamily: 'Tajawal',
        fontSize: 20,
        fontWeight: FontWeight.bold,
        color: AppColors.navyBlue,
      ),
      iconTheme: IconThemeData(color: AppColors.navyBlue),
    ),

    cardTheme: CardThemeData(
      color: AppColors.white,
      surfaceTintColor: AppColors.white,
      elevation: 0,
      margin: EdgeInsets.zero,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(_cardRadius),
      ),
    ),

    elevatedButtonTheme: ElevatedButtonThemeData(
      style: ElevatedButton.styleFrom(
        backgroundColor: AppColors.dark1Green,
        foregroundColor: AppColors.white,
        disabledBackgroundColor: AppColors.lightGray,
        disabledForegroundColor: AppColors.darkGray,
        elevation: 0,
        minimumSize: const Size.fromHeight(52),
        textStyle: const TextStyle(
          fontFamily: 'Tajawal',
          fontSize: 15,
          fontWeight: FontWeight.bold,
        ),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(_pillRadius),
        ),
      ),
    ),

    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(
        foregroundColor: AppColors.navyBlue,
        side: const BorderSide(color: AppColors.darkGray),
        minimumSize: const Size.fromHeight(52),
        textStyle: const TextStyle(
          fontFamily: 'Tajawal',
          fontSize: 14,
          fontWeight: FontWeight.bold,
        ),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(_pillRadius),
        ),
      ),
    ),

    textButtonTheme: TextButtonThemeData(
      style: TextButton.styleFrom(
        foregroundColor: AppColors.green,
        textStyle: const TextStyle(
          fontFamily: 'Tajawal',
          fontSize: 13,
          fontWeight: FontWeight.w600,
        ),
      ),
    ),

    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: AppColors.lightGray,
      hintStyle: const TextStyle(
        fontFamily: 'Tajawal',
        fontSize: 14,
        color: AppColors.darkGray,
      ),
      prefixIconColor: AppColors.green,
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
      border: OutlineInputBorder(
        borderRadius: BorderRadius.circular(_fieldRadius),
        borderSide: BorderSide.none,
      ),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(_fieldRadius),
        borderSide: BorderSide.none,
      ),
      focusedBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(_fieldRadius),
        borderSide: const BorderSide(color: AppColors.green, width: 1.5),
      ),
      errorBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(_fieldRadius),
        borderSide: const BorderSide(color: AppColors.red, width: 1.5),
      ),
      focusedErrorBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(_fieldRadius),
        borderSide: const BorderSide(color: AppColors.red, width: 1.5),
      ),
      errorStyle: const TextStyle(
        fontFamily: 'Tajawal',
        fontSize: 12.5,
        color: AppColors.red,
      ),
    ),

    dialogTheme: DialogThemeData(
      backgroundColor: AppColors.white,
      surfaceTintColor: AppColors.white,
      elevation: 0,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
      titleTextStyle: const TextStyle(
        fontFamily: 'Tajawal',
        fontSize: 17,
        fontWeight: FontWeight.bold,
        color: AppColors.navyBlue,
      ),
      contentTextStyle: const TextStyle(
        fontFamily: 'Tajawal',
        fontSize: 14,
        color: AppColors.navyBlue,
      ),
    ),

    snackBarTheme: SnackBarThemeData(
      backgroundColor: AppColors.navyBlue,
      contentTextStyle: const TextStyle(
        fontFamily: 'Tajawal',
        fontSize: 13.5,
        color: AppColors.white,
      ),
      behavior: SnackBarBehavior.floating,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
    ),

    progressIndicatorTheme: const ProgressIndicatorThemeData(
      color: AppColors.dark1Green,
      linearTrackColor: AppColors.lightGreen,
    ),

    dividerTheme: const DividerThemeData(
      color: AppColors.lightGray,
      thickness: 1,
      space: 1,
    ),

    chipTheme: ChipThemeData(
      backgroundColor: AppColors.lightGreen,
      labelStyle: const TextStyle(
        fontFamily: 'Tajawal',
        fontSize: 12.5,
        fontWeight: FontWeight.w600,
        color: AppColors.dark1Green,
      ),
      side: BorderSide.none,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
    ),

    iconTheme: const IconThemeData(color: AppColors.green),
  );
}
