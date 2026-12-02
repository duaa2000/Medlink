import 'package:flutter/material.dart';
import 'package:get/get.dart';

import '../controllers/notifications_controller.dart';
import '../core/constants/app_colors.dart';

/// ورقة سفلية تعرض إشعارات [NotificationsController] الحالية. مشتركة بين
/// أي شاشة فيها أيقونة الجرس (حاليًا: الرئيسية وإضافة مريض)، حتى لا يتكرر
/// نفس المنطق في كل شاشة.
void showNotificationsSheet(BuildContext context) {
  // الفتح نفسه هو "الاطّلاع": يُطفئ النقطة ويُحدّث السجل من الخادم.
  Get.find<NotificationsController>().markSeenAndRefresh();

  showModalBottomSheet(
    context: context,
    backgroundColor: Colors.transparent,
    isScrollControlled: true,
    builder: (context) {
      return Directionality(
        textDirection: TextDirection.rtl,
        child: Container(
          constraints: BoxConstraints(
            maxHeight: MediaQuery.of(context).size.height * 0.6,
          ),
          decoration: const BoxDecoration(
            color: AppColors.white,
            borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const SizedBox(height: 12),
              Container(
                width: 40,
                height: 4,
                decoration: BoxDecoration(
                  color: AppColors.darkGray,
                  borderRadius: BorderRadius.circular(2),
                ),
              ),
              const Padding(
                padding: EdgeInsets.fromLTRB(20, 16, 20, 8),
                child: Align(
                  alignment: Alignment.centerRight,
                  child: Text(
                    'الإشعارات',
                    style: TextStyle(
                      fontFamily: 'Tajawal',
                      fontSize: 18,
                      fontWeight: FontWeight.w700,
                      color: AppColors.navyBlue,
                    ),
                  ),
                ),
              ),
              Flexible(
                child: Obx(() {
                  final controller = Get.find<NotificationsController>();
                  final items = controller.items;
                  if (controller.isLoading.value && items.isEmpty) {
                    return const Padding(
                      padding: EdgeInsets.all(32),
                      child: Center(child: CircularProgressIndicator()),
                    );
                  }
                  if (items.isEmpty) {
                    return const Padding(
                      padding: EdgeInsets.all(32),
                      child: Text(
                        'لا توجد إشعارات حالياً.',
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontFamily: 'Tajawal',
                          fontSize: 14,
                          color: AppColors.navyBlue,
                        ),
                      ),
                    );
                  }
                  return ListView.separated(
                    shrinkWrap: true,
                    padding: const EdgeInsets.symmetric(
                      horizontal: 20,
                      vertical: 8,
                    ),
                    itemCount: items.length,
                    separatorBuilder: (_, _) => const Divider(height: 20),
                    itemBuilder: (context, index) {
                      final n = items[index];
                      return Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          const Icon(
                            Icons.notifications_none_rounded,
                            color: AppColors.green,
                            size: 22,
                          ),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Text(
                              n.message,
                              textDirection: TextDirection.rtl,
                              textAlign: TextAlign.right,
                              style: const TextStyle(
                                fontFamily: 'Tajawal',
                                fontSize: 14,
                                color: AppColors.navyBlue,
                              ),
                            ),
                          ),
                        ],
                      );
                    },
                  );
                }),
              ),
              const SizedBox(height: 12),
            ],
          ),
        ),
      );
    },
  );
}
