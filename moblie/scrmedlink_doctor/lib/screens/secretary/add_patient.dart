import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';

import '../../controllers/add_patient_controller.dart';
import '../../core/constants/app_colors.dart';
import '../../widgets/date_pill_grid.dart';
import '../../widgets/notifications_bottom_sheet.dart';
import '../../widgets/time_pill_grid.dart';
import '../../widgets/toggle_section_card.dart';
import 'setting1.dart';

class AddPatientScreen extends StatefulWidget {
  const AddPatientScreen({super.key});

  @override
  State<AddPatientScreen> createState() => _AddPatientScreenState();
}

class _AddPatientScreenState extends State<AddPatientScreen> {
  final AddPatientController controller = Get.put(AddPatientController());

  @override
  void dispose() {
    Get.delete<AddPatientController>();
    super.dispose();
  }

  void _handleAddPressed() {
    if (controller.submit()) {
      Navigator.pop(context);
    }
  }

  void _openSettings() {
    Navigator.push(
      context,
      MaterialPageRoute(builder: (context) => const GeneralSettingsScreen()),
    );
  }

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
              _buildHeader(),
              Expanded(
                child: SingleChildScrollView(
                  physics: const BouncingScrollPhysics(),
                  padding: const EdgeInsets.fromLTRB(20, 22, 20, 30),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      _buildFieldLabel('اسم المريض'),
                      const SizedBox(height: 9),
                      Obx(
                        () => _buildTextField(
                          controller: controller.nameController,
                          keyboardType: TextInputType.name,
                          rightIcon: Icons.people_alt_rounded,
                          inputFormatters: [
                            FilteringTextInputFormatter.deny(
                              RegExp(r'[0-9٠-٩]'),
                            ),
                          ],
                          onChanged: controller.onNameChanged,
                          errorText: controller.nameError.value,
                        ),
                      ),

                      const SizedBox(height: 22),

                      _buildFieldLabel('رقم الهاتف'),
                      const SizedBox(height: 9),
                      Obx(
                        () => _buildTextField(
                          controller: controller.phoneController,
                          keyboardType: TextInputType.phone,
                          rightIcon: Icons.phone_iphone_rounded,
                          hintText: '9xx xxx xxx',
                          inputFormatters: [
                            FilteringTextInputFormatter.digitsOnly,
                            LengthLimitingTextInputFormatter(10),
                          ],
                          onChanged: controller.onPhoneChanged,
                          errorText: controller.phoneError.value,
                        ),
                      ),

                      const SizedBox(height: 22),

                      Obx(
                        () => ToggleSectionCard(
                          title: 'اختر التاريخ',
                          enabled: controller.isDateSectionEnabled.value,
                          onToggle: controller.toggleDateSection,
                          errorText: controller.dateError.value,
                          child: Obx(
                            () => DatePillGrid(
                              options: controller.dateOptions,
                              selectedIndex: controller.selectedDateIndex.value,
                              onSelect: controller.selectDate,
                            ),
                          ),
                        ),
                      ),

                      const SizedBox(height: 22),

                      Obx(
                        () => ToggleSectionCard(
                          title: 'اختر الوقت',
                          enabled: controller.isTimeSectionEnabled.value,
                          onToggle: controller.toggleTimeSection,
                          errorText: controller.timeError.value,
                          child: Obx(
                            () => TimePillGrid(
                              options: AddPatientController.timeOptions,
                              selectedIndex: controller.selectedTimeIndex.value,
                              onSelect: controller.selectTime,
                            ),
                          ),
                        ),
                      ),

                      const SizedBox(height: 26),

                      _buildAddButton(),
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
          BoxShadow(color: Color(0x25000000), blurRadius: 5, offset: Offset(0, 2)),
        ],
      ),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12),
        child: Row(
          children: [
            const Expanded(
              child: Padding(
                padding: EdgeInsets.only(right: 10),
                child: Text(
                  'إضافة مريض',
                  textDirection: TextDirection.rtl,
                  textAlign: TextAlign.right,
                  style: TextStyle(
                    fontFamily: 'Tajawal',
                    fontSize: 26,
                    fontWeight: FontWeight.w800,
                    color: AppColors.white,
                  ),
                ),
              ),
            ),
            IconButton(
              onPressed: _openSettings,
              icon: const Icon(
                Icons.settings_outlined,
                color: AppColors.white,
                size: 26,
              ),
            ),
            IconButton(
              onPressed: () => showNotificationsSheet(context),
              icon: const Icon(
                Icons.notifications_none_rounded,
                color: AppColors.white,
                size: 26,
              ),
            ),
            // سهم رجوع إلى الرئيسية (إضافة مطلوبة صراحة، ليست في التصميم
            // المرجعي، وضعناها في أقصى الطرف الخارجي كعادة أزرار الرجوع).
            IconButton(
              onPressed: () => Navigator.pop(context),
              icon: const Icon(
                Icons.arrow_back_rounded,
                color: AppColors.white,
                size: 26,
              ),
            ),
          ],
        ),
      ),
    );
  }

  // =========================================================================
  // Field label + text field (بنفس نمط login_screen: أيقونة على اليمين
  // تحت RTL عبر prefixIcon)
  // =========================================================================

  Widget _buildFieldLabel(String text) {
    return Padding(
      padding: const EdgeInsetsDirectional.only(start: 8, end: 4),
      child: Text(
        text,
        textDirection: TextDirection.rtl,
        textAlign: TextAlign.right,
        style: const TextStyle(
          color: AppColors.navyBlue,
          fontSize: 16,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }

  Widget _buildTextField({
    required TextEditingController controller,
    required TextInputType keyboardType,
    required IconData rightIcon,
    String? hintText,
    List<TextInputFormatter>? inputFormatters,
    ValueChanged<String>? onChanged,
    String? errorText,
  }) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Container(
          height: 57,
          decoration: BoxDecoration(
            color: AppColors.white,
            borderRadius: BorderRadius.circular(19),
            boxShadow: const [
              BoxShadow(color: Color(0x22000000), blurRadius: 6, offset: Offset(0, 2)),
            ],
          ),
          child: TextField(
            controller: controller,
            keyboardType: keyboardType,
            textDirection: TextDirection.rtl,
            textAlign: TextAlign.right,
            inputFormatters: inputFormatters,
            onChanged: onChanged,
            style: const TextStyle(
              color: AppColors.navyBlue,
              fontSize: 16,
              fontWeight: FontWeight.w500,
            ),
            decoration: InputDecoration(
              border: InputBorder.none,
              hintText: hintText,
              hintTextDirection: TextDirection.rtl,
              hintStyle: const TextStyle(color: AppColors.darkGray, fontSize: 15),
              contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 16),
              prefixIcon: Icon(rightIcon, color: AppColors.navyBlue, size: 22),
              prefixIconConstraints: const BoxConstraints(minWidth: 46, minHeight: 46),
            ),
          ),
        ),
        if (errorText != null && errorText.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: 6, start: 4),
            child: Text(
              errorText,
              textDirection: TextDirection.rtl,
              textAlign: TextAlign.right,
              style: const TextStyle(
                color: Color(0xFFD32F2F),
                fontSize: 12,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
      ],
    );
  }

  // =========================================================================
  // Add Button
  // =========================================================================

  Widget _buildAddButton() {
    return SizedBox(
      width: double.infinity,
      height: 57,
      child: ElevatedButton(
        onPressed: _handleAddPressed,
        style: ElevatedButton.styleFrom(
          backgroundColor: AppColors.navyBlue,
          foregroundColor: AppColors.white,
          elevation: 2,
          shadowColor: Colors.black26,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        ),
        child: const Text(
          'إضافة',
          style: TextStyle(
            fontFamily: 'Tajawal',
            fontSize: 17,
            fontWeight: FontWeight.w700,
          ),
        ),
      ),
    );
  }
}
