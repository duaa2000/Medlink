import 'dart:ui' as ui;

import 'package:flutter/material.dart';

import '../../core/constants/app_colors.dart';
import 'setting1.dart';


class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final TextEditingController _phoneController = TextEditingController(
    text: '0949759275',
  );

  final TextEditingController _passwordController =
  TextEditingController();

  bool _obscurePassword = true;

  @override
  void dispose() {
    _phoneController.dispose();
    _passwordController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final size = MediaQuery.of(context).size;

    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        resizeToAvoidBottomInset: true,
        body: Container(
          width: double.infinity,
          height: double.infinity,
          decoration: const BoxDecoration(
            gradient: LinearGradient(
              begin: Alignment.topCenter,
              end: Alignment.bottomCenter,
              colors: [
                AppColors.dark2Green,
                AppColors.green,
              ],
              stops: [
                0.0,
                0.45,
              ],
            ),
          ),
          child: SafeArea(
            bottom: false,
            child: Column(
              children: [
                // =========================================================
                // Header
                // =========================================================

                SizedBox(
                  height: size.height * 0.345,
                  child: _buildHeader(),
                ),

                // =========================================================
                // Login Form
                // =========================================================

                Expanded(
                  child: Container(
                    width: double.infinity,
                    padding: const EdgeInsets.fromLTRB(
                      28,
                      30,
                      28,
                      20,
                    ),
                    decoration: const BoxDecoration(
                      color: AppColors.lightGreen,
                      borderRadius: BorderRadius.only(
                        topLeft: Radius.circular(48),
                        topRight: Radius.circular(48),
                      ),
                    ),
                    child: SingleChildScrollView(
                      physics: const BouncingScrollPhysics(),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          // =================================================
                          // Phone
                          // =================================================

                          _buildFieldLabel('رقم الهاتف'),

                          const SizedBox(height: 9),

                          _buildInputField(
                            controller: _phoneController,
                            keyboardType: TextInputType.phone,
                            textInputAction: TextInputAction.next,
                            obscureText: false,
                            rightIcon: Icons.phone_iphone_rounded,
                          ),

                          const SizedBox(height: 28),

                          // =================================================
                          // Password
                          // =================================================

                          _buildFieldLabel('كلمة سر العيادة'),

                          const SizedBox(height: 9),

                          _buildInputField(
                            controller: _passwordController,
                            keyboardType:
                            TextInputType.visiblePassword,
                            textInputAction: TextInputAction.done,
                            obscureText: _obscurePassword,

                            // العين أصبحت في اليمين
                            rightIcon: _obscurePassword
                                ? Icons.visibility_outlined
                                : Icons.visibility_off_outlined,

                            // القفل أصبح في اليسار
                            leftIcon: const Icon(
                              Icons.lock_outline_rounded,
                              color: AppColors.navyBlue,
                              size: 23,
                            ),

                            onRightIconPressed: () {
                              setState(() {
                                _obscurePassword =
                                !_obscurePassword;
                              });
                            },
                          ),

                          const SizedBox(height: 48),

                          // =================================================
                          // Login Button
                          // =================================================

                          Container(
                            height: 58,
                            decoration: BoxDecoration(
                              gradient: const LinearGradient(
                                begin: Alignment.centerRight,
                                end: Alignment.centerLeft,
                                colors: [
                                  AppColors.dark2Green,
                                  AppColors.navyBlue,
                                ],
                              ),
                              borderRadius: BorderRadius.circular(18),
                              boxShadow: const [
                                BoxShadow(
                                  color: Color(0x33000000),
                                  blurRadius: 5,
                                  offset: Offset(0, 2),
                                ),
                              ],
                            ),
                            child: ElevatedButton(
                              onPressed: () {
                                Navigator.push(
                                  context,
                                  MaterialPageRoute(
                                    builder: (context) =>
                                        GeneralSettingsScreen(),
                                  ),
                                );
                              },
                              style: ElevatedButton.styleFrom(
                                backgroundColor: Colors.transparent,
                                foregroundColor: AppColors.white,
                                shadowColor: Colors.transparent,
                                elevation: 0,
                                padding: const EdgeInsets.symmetric(
                                  horizontal: 20,
                                ),
                                shape: RoundedRectangleBorder(
                                  borderRadius:
                                  BorderRadius.circular(18),
                                ),
                              ),
                              child: Row(
                                mainAxisAlignment:
                                MainAxisAlignment.center,
                                children: const [
                                  Icon(
                                    Icons.login_rounded,
                                    size: 21,
                                  ),
                                  SizedBox(width: 6),
                                  Text(
                                    'دخول',
                                    style: TextStyle(
                                      fontSize: 18,
                                      fontWeight: FontWeight.w700,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),

                          const SizedBox(height: 28),

                          // =================================================
                          // Forgot Password
                          // =================================================

                          const Text(
                            'هل نسيت كلمة السر؟ تواصل مع الإدارة',
                            textAlign: TextAlign.center,
                            style: TextStyle(
                              color: AppColors.navyBlue,
                              fontSize: 12,
                              fontWeight: FontWeight.w600,
                            ),
                          ),

                          const SizedBox(height: 12),
                        ],
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  // =========================================================================
  // Header
  // =========================================================================

  Widget _buildHeader() {
    return Column(
      mainAxisAlignment: MainAxisAlignment.start,
      children: [
        const SizedBox(height: 25),

        // =========================================================
        // Logo + Drop Shadow
        // X = 0
        // Y = 4
        // Blur = 4
        // Black = 25%
        // =========================================================

        SizedBox(
          height: 135,
          child: Center(
            child: Stack(
              alignment: Alignment.center,
              children: [
                // ---------------------------------------------------------
                // Logo Shadow
                // ---------------------------------------------------------
                Transform.translate(
                  offset: const Offset(0, 4),
                  child: Opacity(
                    opacity: 0.25,
                    child: ImageFiltered(
                      imageFilter: ui.ImageFilter.blur(
                        sigmaX: 2,
                        sigmaY: 2,
                      ),
                      child: ColorFiltered(
                        colorFilter: const ColorFilter.mode(
                          Colors.black,
                          BlendMode.srcIn,
                        ),
                        child: Image.asset(
                          'assets/images/تفريغ لوجو [Recovered].png',
                          width: 145,
                          height: 120,
                          fit: BoxFit.contain,
                        ),
                      ),
                    ),
                  ),
                ),

                // ---------------------------------------------------------
                // White Logo
                // ---------------------------------------------------------
                ColorFiltered(
                  colorFilter: const ColorFilter.mode(
                    AppColors.white,
                    BlendMode.srcIn,
                  ),
                  child: Image.asset(
                    'assets/images/تفريغ لوجو [Recovered].png',
                    width: 145,
                    height: 120,
                    fit: BoxFit.contain,
                  ),
                ),
              ],
            ),
          ),
        ),

        const SizedBox(height: 5),

        // =========================================================
        // App Title
        // =========================================================

        const Text(
          'مدير العيادة الذكي',
          textAlign: TextAlign.center,
          style: TextStyle(
            color: AppColors.white,
            fontSize: 27,
            fontWeight: FontWeight.w800,
            height: 1.15,
          ),
        ),
      ],
    );
  }

  // =========================================================================
  // Field Label
  // =========================================================================

  Widget _buildFieldLabel(String text) {
    return Padding(
      padding: const EdgeInsetsDirectional.only(
        start: 8,
        end: 4,
      ),
      child: Text(
        text,
        textAlign: TextAlign.right,
        style: const TextStyle(
          color: AppColors.navyBlue,
          fontSize: 17,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }

  // =========================================================================
  // Input Field
  // =========================================================================

  Widget _buildInputField({
    required TextEditingController controller,
    required TextInputType keyboardType,
    required TextInputAction textInputAction,
    required bool obscureText,
    required IconData rightIcon,
    Widget? leftIcon,
    VoidCallback? onRightIconPressed,
  }) {
    return Container(
      height: 57,
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(19),
        boxShadow: const [
          BoxShadow(
            color: Color(0x22000000),
            blurRadius: 6,
            offset: Offset(0, 2),
          ),
        ],
      ),
      child: TextField(
        controller: controller,
        keyboardType: keyboardType,
        textInputAction: textInputAction,
        obscureText: obscureText,

        textDirection: TextDirection.rtl,
        textAlign: TextAlign.right,

        style: const TextStyle(
          color: Color(0xFF78909C),
          fontSize: 16,
          fontWeight: FontWeight.w500,
        ),

        decoration: InputDecoration(
          border: InputBorder.none,

          // ---------------------------------------------------------------
          // رفع/خفض النص داخل الحقل
          // ---------------------------------------------------------------
          //
          // الرقم أصبح أخفض قليلًا داخل الحقل
          //
          contentPadding: const EdgeInsets.only(
            left: 16,
            right: 16,
            top: 19,
            bottom: 13,
          ),

          // ---------------------------------------------------------------
          // الأيقونة الموجودة في اليمين
          // ---------------------------------------------------------------

          suffixIcon: GestureDetector(
            onTap: onRightIconPressed,
            child: Padding(
              padding: const EdgeInsetsDirectional.only(
                start: 10,
                end: 12,
              ),
              child: Icon(
                rightIcon,
                color: AppColors.navyBlue,
                size: 23,
              ),
            ),
          ),

          suffixIconConstraints: const BoxConstraints(
            minWidth: 48,
            minHeight: 48,
          ),

          // ---------------------------------------------------------------
          // الأيقونة الموجودة في اليسار
          // ---------------------------------------------------------------

          prefixIcon: leftIcon,

          prefixIconConstraints: const BoxConstraints(
            minWidth: 48,
            minHeight: 48,
          ),
        ),
      ),
    );
  }
}