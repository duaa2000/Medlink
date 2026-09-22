import 'package:flutter/material.dart';

import '../../../core/constants/app_colors.dart';

/// The dark, rounded-bottom header used at the top of every patient screen
/// in the redesigned visual identity (Splash excluded — it has no header).
///
/// Purely presentational: it lays out an optional leading/trailing icon row
/// above whatever [child] the screen supplies (a title, a greeting, a logo
/// badge...). No screen behaviour lives here — every `onPressed` is passed in
/// by the caller unchanged.
class DarkHeader extends StatelessWidget {
  const DarkHeader({
    super.key,
    required this.child,
    this.leading,
    this.actions = const [],
  });

  final Widget child;
  final Widget? leading;
  final List<Widget> actions;

  @override
  Widget build(BuildContext context) {
    final hasIconRow = leading != null || actions.isNotEmpty;

    return Container(
      width: double.infinity,
      decoration: const BoxDecoration(
        color: AppColors.navyBlue,
        borderRadius: BorderRadius.only(
          bottomLeft: Radius.circular(38),
          bottomRight: Radius.circular(38),
        ),
        // Matches the clinic-staff app's header exactly (scrmedlink_doctor
        // home_screen.dart, add_patient.dart, table_appointments.dart,
        // postponing_appointments.dart) — same radius and shadow, so both
        // apps read as one product.
        boxShadow: [
          BoxShadow(color: Color(0x25000000), blurRadius: 5, offset: Offset(0, 2)),
        ],
      ),
      child: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 20),
          child: Column(
            children: [
              if (hasIconRow)
                Row(
                  children: [
                    leading ?? const SizedBox(width: 48),
                    const Spacer(),
                    ...actions,
                  ],
                ),
              child,
            ],
          ),
        ),
      ),
    );
  }
}

/// A round icon button styled for use inside [DarkHeader] (white icon on the
/// transparent dark background).
class DarkHeaderIconButton extends StatelessWidget {
  const DarkHeaderIconButton({
    super.key,
    required this.icon,
    required this.onPressed,
    this.tooltip,
  });

  final IconData icon;
  final VoidCallback? onPressed;
  final String? tooltip;

  @override
  Widget build(BuildContext context) {
    return IconButton(
      tooltip: tooltip,
      onPressed: onPressed,
      icon: Icon(icon, color: AppColors.white),
    );
  }
}
