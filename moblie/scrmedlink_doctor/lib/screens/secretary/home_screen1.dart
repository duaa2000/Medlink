import 'package:flutter/material.dart';

import '../../core/constants/app_colors.dart';
import 'setting1.dart';

class HomeScreen1 extends StatelessWidget {
  const HomeScreen1({super.key});

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: const Color(0xFFEAF7F7),
        body: SafeArea(
          child: Column(
            children: [
              _buildHeader(context),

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
                      // =====================================================
                      // التاريخ + إجمالي المواعيد
                      // =====================================================

                      _buildSummary(),

                      const SizedBox(height: 24),

                      // =====================================================
                      // أزرار الإجراءات
                      // =====================================================

                      Row(
                        children: [
                          Expanded(
                            child: _buildActionCard(
                              title: 'إضافة مريض',
                              icon: Icons.person_add_alt_1_rounded,
                              bgColor: AppColors.dark1Green,
                              textColor: AppColors.white,
                              iconColor: AppColors.white,
                            ),
                          ),

                          const SizedBox(width: 14),

                          Expanded(
                            child: _buildActionCard(
                              title: 'تأجيل المواعيد',
                              icon: Icons.calendar_month_outlined,
                              bgColor: const Color(0xFFF5F5F5),
                              textColor: AppColors.navyBlue,
                              iconColor: AppColors.navyBlue,
                              border: true,
                            ),
                          ),
                        ],
                      ),

                      const SizedBox(height: 27),

                      // =====================================================
                      // المريض الحالي
                      // =====================================================

                      const Text(
                        'المريض الحالي',
                        textAlign: TextAlign.right,
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 20,
                          fontWeight: FontWeight.w700,
                          color: AppColors.navyBlue,
                        ),
                      ),

                      const SizedBox(height: 10),

                      _buildPatientCard(),

                      const SizedBox(height: 27),

                      // =====================================================
                      // قائمة مواعيد اليوم
                      // =====================================================

                      const Text(
                        'قائمة مواعيد اليوم',
                        textAlign: TextAlign.right,
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 20,
                          fontWeight: FontWeight.w700,
                          color: AppColors.navyBlue,
                        ),
                      ),

                      const SizedBox(height: 11),

                      _buildAppointmentItem(
                        name: 'فاطمة عبد الرحمن',
                        phone: '050 123 4567',
                        badge: '1',
                      ),

                      const SizedBox(height: 11),

                      _buildAppointmentItem(
                        name: 'محمد خالد',
                        phone: '055 987 6543',
                        badge: '2',
                      ),

                      const SizedBox(height: 11),

                      _buildAppointmentItem(
                        name: 'سارة يوسف',
                        phone: '052 345 6789',
                        badge: '3',
                      ),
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

  Widget _buildHeader(BuildContext context) {
    return Container(
      width: double.infinity,
      height: 86,
      padding: const EdgeInsets.symmetric(horizontal: 20),
      decoration: const BoxDecoration(
        color: AppColors.navyBlue,
        borderRadius: BorderRadius.only(
          bottomLeft: Radius.circular(32),
          bottomRight: Radius.circular(32),
        ),
      ),
      child: Row(
        children: [
          // ---------------------------------------------------------------
          // العنوان
          // ---------------------------------------------------------------

          const Expanded(
            child: Text(
              'الرئيسية',
              textAlign: TextAlign.right,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 31,
                fontWeight: FontWeight.w800,
                color: AppColors.white,
              ),
            ),
          ),

          // ---------------------------------------------------------------
          // الإشعارات والإعدادات
          // ---------------------------------------------------------------

          Row(
            children: [
              IconButton(
                onPressed: () {},
                padding: EdgeInsets.zero,
                constraints: const BoxConstraints(
                  minWidth: 38,
                  minHeight: 38,
                ),
                icon: const Icon(
                  Icons.notifications_none_rounded,
                  color: AppColors.white,
                  size: 27,
                ),
              ),

              IconButton(
                onPressed: () {
                  Navigator.push(
                    context,
                    MaterialPageRoute(
                      builder: (context) => GeneralSettingsScreen(),
                    ),
                  );
                },
                padding: EdgeInsets.zero,
                constraints: const BoxConstraints(
                  minWidth: 38,
                  minHeight: 38,
                ),
                icon: const Icon(
                  Icons.settings_outlined,
                  color: AppColors.white,
                  size: 27,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  // =========================================================================
  // Summary
  // =========================================================================

  Widget _buildSummary() {
    return Column(
      children: [
        const Text(
          'السبت، 25 أكتوبر',
          textAlign: TextAlign.center,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 16,
            fontWeight: FontWeight.w500,
            color: Color(0xFF4E4E4E),
          ),
        ),

        const SizedBox(height: 4),

        const Text(
          'إجمالي المواعيد المحجوزة: 15 مريض',
          textAlign: TextAlign.center,
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 17,
            fontWeight: FontWeight.w500,
            color: AppColors.navyBlue,
          ),
        ),
      ],
    );
  }

  // =========================================================================
  // Action Card
  // =========================================================================

  Widget _buildActionCard({
    required String title,
    required IconData icon,
    required Color bgColor,
    required Color textColor,
    required Color iconColor,
    bool border = false,
  }) {
    return Container(
      height: 87,
      decoration: BoxDecoration(
        color: bgColor,
        borderRadius: BorderRadius.circular(16),
        border: border
            ? Border.all(
          color: const Color(0xFFD8E1E1),
          width: 1,
        )
            : null,
        boxShadow: const [
          BoxShadow(
            color: Color(0x22000000),
            blurRadius: 2,
            offset: Offset(0, 2),
          ),
        ],
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(16),
        onTap: () {},
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Icon(
              icon,
              color: iconColor,
              size: 29,
            ),

            const SizedBox(height: 5),

            Text(
              title,
              textAlign: TextAlign.center,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 16,
                fontWeight: FontWeight.w700,
                color: textColor,
              ),
            ),
          ],
        ),
      ),
    );
  }

  // =========================================================================
  // Current Patient
  // =========================================================================

  Widget _buildPatientCard() {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.fromLTRB(14, 12, 16, 12),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(
          color: const Color(0xFFD4DDDD),
          width: 1,
        ),
        boxShadow: const [
          BoxShadow(
            color: Color(0x18000000),
            blurRadius: 2,
            offset: Offset(0, 1),
          ),
        ],
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            textDirection: TextDirection.rtl,
            children: [
              const Expanded(
                child: Padding(
                  padding: EdgeInsets.only(left: 8),
                  child: Text(
                    'أحمد محمد علي',
                    textAlign: TextAlign.right,
                    style: TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 21,
                      fontWeight: FontWeight.w800,
                      color: AppColors.navyBlue,
                    ),
                  ),
                ),
              ),
              const Icon(
                Icons.person_outline_rounded,
                color: AppColors.dark1Green,
                size: 27,
              ),
            ],
          ),
          const SizedBox(height: 8),
          const Padding(
            padding: EdgeInsets.only(left: 0),
            child: Text(
              '050 123 4567',
              textAlign: TextAlign.right,
              style: TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 17,
                fontWeight: FontWeight.w500,
                color: Color(0xFF3D3D3D),
              ),
            ),
          ),
          const SizedBox(height: 12),
          SizedBox(
            height: 56,
            child: Container(
              decoration: BoxDecoration(
                gradient: const LinearGradient(
                  begin: Alignment.centerRight,
                  end: Alignment.centerLeft,
                  colors: [
                    AppColors.dark1Green,
                    AppColors.navyBlue,
                  ],
                ),
                borderRadius: BorderRadius.circular(18),
                boxShadow: const [
                  BoxShadow(
                    color: Color(0x22000000),
                    blurRadius: 3,
                    offset: Offset(0, 2),
                  ),
                ],
              ),
              child: TextButton(
                onPressed: () {},
                style: TextButton.styleFrom(
                  foregroundColor: AppColors.white,
                  padding: EdgeInsets.zero,
                ),
                child: const Text(
                  'انتهت المعاينة',
                  style: TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 17,
                    fontWeight: FontWeight.w700,
                    color: AppColors.white,
                  ),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }

  // =========================================================================
  // Appointment Item
  // =========================================================================

  Widget _buildAppointmentItem({
    required String name,
    required String phone,
    required String badge,
  }) {
    return Container(
      height: 62,
      width: double.infinity,
      padding: const EdgeInsets.symmetric(
        horizontal: 9,
        vertical: 7,
      ),
      decoration: BoxDecoration(
        color: AppColors.white,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(
          color: const Color(0xFFD6E0E0),
          width: 1,
        ),
        boxShadow: const [
          BoxShadow(
            color: Color(0x14000000),
            blurRadius: 2,
            offset: Offset(0, 1),
          ),
        ],
      ),
      child: Row(
        textDirection: TextDirection.ltr,
        children: [
          // ===============================================================
          // الثلاث نقاط - أقصى اليسار
          // ===============================================================

          _buildAppointmentMenu(
            name: name,
          ),

          const SizedBox(width: 12),

          // ===============================================================
          // معلومات المريض
          // ===============================================================

          Expanded(
            child: Align(
              alignment: Alignment.centerRight,
              child: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  Text(
                    name,
                    textAlign: TextAlign.right,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 15,
                      fontWeight: FontWeight.w700,
                      color: AppColors.navyBlue,
                    ),
                  ),

                  const SizedBox(height: 1),

                  Text(
                    phone,
                    textAlign: TextAlign.right,
                    style: TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 12,
                      fontWeight: FontWeight.w500,
                      color: AppColors.navyBlue.withValues(
                        alpha: 0.85,
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),

          const SizedBox(width: 12),

          // ===============================================================
          // رقم الدور - أقصى اليمين
          // ===============================================================

          Container(
            width: 42,
            height: 42,
            alignment: Alignment.center,
            decoration: const BoxDecoration(
              color: AppColors.navyBlue,
              shape: BoxShape.circle,
            ),
            child: Text(
              badge,
              style: const TextStyle(
                fontFamily: 'Tajawal',
                fontSize: 17,
                fontWeight: FontWeight.w700,
                color: AppColors.white,
              ),
            ),
          ),
        ],
      ),
    );
  }

  // =========================================================================
  // Appointment Popup Menu
  // =========================================================================

  Widget _buildAppointmentMenu({
    required String name,
  }) {
    return PopupMenuButton<String>(
      tooltip: 'خيارات الموعد',

      // يجعل القائمة تظهر بالقرب من الثلاث نقاط
      position: PopupMenuPosition.over,

      // شكل القائمة
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(12),
      ),

      elevation: 8,

      padding: EdgeInsets.zero,

      icon: const Icon(
        Icons.more_vert_rounded,
        color: AppColors.navyBlue,
        size: 25,
      ),

      onSelected: (value) {
        switch (value) {
          case 'preview':
            _previewAppointment(name);
            break;

          case 'postpone':
            _postponeAppointment(name);
            break;

          case 'delay':
            _delayAppointment(name);
            break;
        }
      },

      itemBuilder: (context) {
        return [
          const PopupMenuItem<String>(
            value: 'preview',
            child: SizedBox(
              width: 150,
              child: Text(
                'معاينة الآن',
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 14,
                  fontWeight: FontWeight.w600,
                  color: AppColors.navyBlue,
                ),
              ),
            ),
          ),

          const PopupMenuItem<String>(
            value: 'postpone',
            child: SizedBox(
              width: 150,
              child: Text(
                'تأجيل الموعد',
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 14,
                  fontWeight: FontWeight.w600,
                  color: AppColors.navyBlue,
                ),
              ),
            ),
          ),

          const PopupMenuItem<String>(
            value: 'delay',
            child: SizedBox(
              width: 150,
              child: Text(
                'تأخير الموعد',
                textAlign: TextAlign.right,
                style: TextStyle(
                  fontFamily: 'Tajawal',
                  fontSize: 14,
                  fontWeight: FontWeight.w600,
                  color: AppColors.navyBlue,
                ),
              ),
            ),
          ),
        ];
      },
    );
  }

  // =========================================================================
  // Popup Actions
  // =========================================================================

  void _previewAppointment(String patientName) {
    debugPrint('معاينة الآن: $patientName');

    // TODO:
    // الانتقال إلى شاشة المعاينة
  }

  void _postponeAppointment(String patientName) {
    debugPrint('تأجيل الموعد: $patientName');

    // TODO:
    // تنفيذ عملية تأجيل الموعد
  }

  void _delayAppointment(String patientName) {
    debugPrint('تأخير الموعد: $patientName');

    // TODO:
    // تنفيذ عملية تأخير الموعد
  }
}