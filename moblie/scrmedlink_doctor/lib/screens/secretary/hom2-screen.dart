import 'package:flutter/material.dart';

import '../../core/constants/app_colors.dart';

class HomeEmptyScreen extends StatelessWidget {
  const HomeEmptyScreen({super.key});

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: AppColors.lightGreen,
        body: SafeArea(
          bottom: false,
          child: Column(
            children: [
              // ============================================================
              // Header
              // ============================================================

              _buildHeader(),

              // ============================================================
              // Body
              // ============================================================

              Expanded(
                child: SingleChildScrollView(
                  physics: const BouncingScrollPhysics(),
                  padding: const EdgeInsets.fromLTRB(
                    16,
                    24,
                    16,
                    30,
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      // ====================================================
                      // التاريخ
                      // ====================================================

                      const Text(
                        'السبت، 25 أكتوبر',
                        textAlign: TextAlign.right,
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 14,
                          fontWeight: FontWeight.w500,
                          color: AppColors.navyBlue,
                        ),
                      ),

                      const SizedBox(height: 4),

                      // ====================================================
                      // إجمالي المواعيد
                      // ====================================================

                      const Text(
                        'إجمالي المواعيد المحجوزة: 0 مريض',
                        textAlign: TextAlign.right,
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 17,
                          fontWeight: FontWeight.w500,
                          color: AppColors.navyBlue,
                        ),
                      ),

                      const SizedBox(height: 26),

                      // ====================================================
                      // زر إضافة مريض
                      // ====================================================

                      _buildAddPatientButton(),

                      const SizedBox(height: 40),

                      // ====================================================
                      // بطاقة عدم وجود مرضى
                      // ====================================================

                      _buildEmptyAppointmentsCard(),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  // =========================================================================
  // Header
  // =========================================================================

  Widget _buildHeader() {
    return Container(
      height: 85,
      width: double.infinity,
      decoration: const BoxDecoration(
        color: AppColors.navyBlue,
        borderRadius: BorderRadius.only(
          bottomLeft: Radius.circular(38),
          bottomRight: Radius.circular(38),
        ),
        boxShadow: [
          BoxShadow(
            color: Color(0x25000000),
            blurRadius: 5,
            offset: Offset(0, 2),
          ),
        ],
      ),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 22),
        child: Row(
          children: [
            // ==========================================================
            // العنوان
            // ==========================================================

            const Expanded(
              child: Text(
                'الرئيسية',
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 30,
                  fontWeight: FontWeight.w800,
                  color: AppColors.white,
                ),
              ),
            ),

            // ==========================================================
            // الإشعارات
            // ==========================================================

            IconButton(
              onPressed: () {},
              padding: EdgeInsets.zero,
              constraints: const BoxConstraints(
                minWidth: 40,
                minHeight: 40,
              ),
              icon: const Icon(
                Icons.notifications_none_rounded,
                color: AppColors.white,
                size: 27,
              ),
            ),

            // ==========================================================
            // الإعدادات
            // ==========================================================

            IconButton(
              onPressed: () {},
              padding: EdgeInsets.zero,
              constraints: const BoxConstraints(
                minWidth: 40,
                minHeight: 40,
              ),
              icon: const Icon(
                Icons.settings_outlined,
                color: AppColors.white,
                size: 27,
              ),
            ),
          ],
        ),
      ),
    );
  }

  // =========================================================================
  // Add Patient Button
  // =========================================================================

  Widget _buildAddPatientButton() {
    return Container(
      height: 85,
      width: double.infinity,
      decoration: BoxDecoration(
        color: AppColors.dark1Green,
        borderRadius: BorderRadius.circular(15),
        boxShadow: const [
          BoxShadow(
            color: Color(0x30000000),
            blurRadius: 3,
            offset: Offset(0, 2),
          ),
        ],
      ),
      child: Material(
        color: Colors.transparent,
        child: InkWell(
          borderRadius: BorderRadius.circular(15),
          onTap: () {
            // TODO:
            // الانتقال إلى شاشة إضافة مريض
          },
          child: const Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Icon(
                Icons.person_add_alt_1_rounded,
                color: AppColors.white,
                size: 30,
              ),

              SizedBox(height: 3),

              Text(
                'إضافة مريض',
                textAlign: TextAlign.center,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 16,
                  fontWeight: FontWeight.w700,
                  color: AppColors.white,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  // =========================================================================
  // Empty Appointments Card
  // =========================================================================

  Widget _buildEmptyAppointmentsCard() {
    return Container(
      width: double.infinity,
      height: 470,
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(16),
        boxShadow: const [
          BoxShadow(
            color: Color(0x35000000),
            blurRadius: 3,
            offset: Offset(0, 3),
          ),
        ],
      ),
      child: Column(
        mainAxisAlignment: MainAxisAlignment.start,
        children: [
          const SizedBox(height: 104),

          // ==============================================================
          // أيقونة عدم وجود المرضى
          // ==============================================================

          _buildEmptyIcon(),

          const SizedBox(height: 24),

          // ==============================================================
          // العنوان
          // ==============================================================

          const Text(
            'لا يوجد مرضى',
            textAlign: TextAlign.center,
            style: TextStyle(
              fontFamily: 'Tajawal',
              fontSize: 20,
              fontWeight: FontWeight.w800,
              color: Color(0xFF202020),
            ),
          ),

          const SizedBox(height: 9),

          // ==============================================================
          // الوصف
          // ==============================================================

          const Padding(
            padding: EdgeInsets.symmetric(horizontal: 45),
            child: Text(
              'قائمة الانتظار فارغة حالياً، يمكنك إضافة مريض '
                  'جديد أو مراجعة المواعيد القادمة.',
              textAlign: TextAlign.center,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 13,
                height: 1.8,
                fontWeight: FontWeight.w400,
                color: Color(0xFF686868),
              ),
            ),
          ),
        ],
      ),
    );
  }

  // =========================================================================
  // Empty Icon
  // =========================================================================

  Widget _buildEmptyIcon() {
    return SizedBox(
      width: 90,
      height: 70,
      child: Stack(
        alignment: Alignment.center,
        children: [
          // --------------------------------------------------------------
          // أيقونة الأشخاص
          // --------------------------------------------------------------

          Icon(
            Icons.group_outlined,
            size: 62,
            color: Colors.grey.shade300,
          ),

          // --------------------------------------------------------------
          // علامة X
          // --------------------------------------------------------------

          Positioned(
            right: 2,
            top: 17,
            child: Container(
              width: 28,
              height: 28,
              color: AppColors.white,
              alignment: Alignment.center,
              child: Icon(
                Icons.close_rounded,
                size: 29,
                color: Colors.grey.shade700,
              ),
            ),
          ),
        ],
      ),
    );
  }
}