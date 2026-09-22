import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../../../../controllers/auth_controller.dart';
import '../../../../core/constants/app_colors.dart';
import '../../widgets/dark_header.dart';

/// The Home screen's dark header: logout, the MedLink wordmark, notifications,
/// and the patient's greeting.
class HomeTopBar extends StatelessWidget {
  const HomeTopBar({
    super.key,
    required this.onLogout,
    required this.onNotifications,
    required this.greetingName,
  });

  final VoidCallback onLogout;
  final VoidCallback onNotifications;

  /// The patient's first name, or `''` when not yet loaded.
  final String greetingName;

  @override
  Widget build(BuildContext context) {
    final authController = AuthController.instance;

    return DarkHeader(
      leading: Obx(
        () => DarkHeaderIconButton(
          icon: Icons.logout,
          tooltip: 'تسجيل الخروج',
          onPressed: authController.isLoading.value ? null : onLogout,
        ),
      ),
      actions: [
        DarkHeaderIconButton(
          icon: Icons.notifications_none_rounded,
          tooltip: 'الإشعارات',
          onPressed: onNotifications,
        ),
      ],
      child: Column(
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Image.asset(
                'assets/images/medlink_logo.png',
                height: 22,
              ),
              const SizedBox(width: 8),
              const Text(
                'MedLink',
                style: TextStyle(
                  fontWeight: FontWeight.bold,
                  fontSize: 18,
                  color: AppColors.white,
                ),
              ),
            ],
          ),
          const SizedBox(height: 12),
          Text(
            'أهلاً بك، $greetingName',
            textAlign: TextAlign.center,
            style: const TextStyle(
              fontSize: 20,
              fontWeight: FontWeight.bold,
              color: AppColors.white,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            'ابحث عن طبيب واحجز موعدك بسهولة',
            textAlign: TextAlign.center,
            style: TextStyle(
              fontSize: 13,
              color: AppColors.white.withValues(alpha: 0.75),
            ),
          ),
        ],
      ),
    );
  }
}
