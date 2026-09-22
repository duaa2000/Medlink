import 'package:flutter/material.dart';
import '../OTP/otp_screen.dart';
import 'package:get/get.dart';
import '../../../controllers/auth_controller.dart';
import '../../../core/constants/app_colors.dart';
import '../../../core/utils/phone_normalizer.dart';
import '../widgets/dark_header.dart';

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final TextEditingController nameController = TextEditingController();
  final TextEditingController phoneController = TextEditingController();

  // 🟢 API: ربط شاشة Login مع AuthController
  final AuthController authController = Get.put(AuthController());

  bool phoneError = false;

  @override
  void dispose() {
    nameController.dispose();
    phoneController.dispose();
    super.dispose();
  }

  // 🟢 API: دالة إرسال بيانات المريض إلى Backend
  Future<void> _requestOtp() async {
    final name = nameController.text.trim();
    final phone = phoneController.text.trim();

    // التحقق من الاسم ورقم الهاتف
    if (name.isEmpty || phone.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'يرجى إدخال الاسم ورقم الهاتف',
            textAlign: TextAlign.center,
          ),
        ),
      );

      return;
    }

    // التحقق من رقم الهاتف، وتحويله إلى الصيغة الدولية (+963...) التي
    // يتوقعها الـ Backend — الرقم المحلي وحده يُرفض بخطأ تحقق (422).
    final normalizedPhone = PhoneNormalizer.toE164(phone);

    if (normalizedPhone == null) {
      setState(() {
        phoneError = true;
      });

      return;
    }

    // 🟢 API: إظهار Loading أثناء الاتصال بالـ Backend
    // 🟢 API: إرسال بيانات المريض إلى Backend
    final success = await authController.requestOtp(
      phone: normalizedPhone,
      fullName: name,
    );

    if (!mounted) return;

    if (success) {
      // 🟢 API: إذا نجح إرسال OTP ننتقل إلى شاشة OTP
      Navigator.push(
        context,
        MaterialPageRoute(
          builder: (context) => OtpScreen(
            phoneNumber: normalizedPhone,

            // 🟢 API - إرسال اسم المريض إلى OTP
            fullName: name,
          ),
        ),
      );
    } else {
      // 🟢 API: إذا فشل الاتصال أو الـ API
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'تعذر إرسال رمز التحقق، حاول مرة أخرى',
            textAlign: TextAlign.center,
          ),
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: AppColors.lightGreen,
        body: SingleChildScrollView(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              // =========================
              // الرأس الداكن: الشعار، العنوان والوصف
              // =========================
              DarkHeader(
                child: Column(
                  children: [
                    Container(
                      width: 56,
                      height: 56,
                      padding: const EdgeInsets.all(8),
                      decoration: const BoxDecoration(
                        color: AppColors.white,
                        shape: BoxShape.circle,
                      ),
                      child: Image.asset(
                        'assets/images/medlink_logo.png',
                        fit: BoxFit.contain,
                      ),
                    ),
                    const SizedBox(height: 14),
                    const Text(
                      'مرحباً بك في MedLink',
                      textAlign: TextAlign.center,
                      style: TextStyle(
                        fontSize: 20,
                        fontWeight: FontWeight.bold,
                        color: AppColors.white,
                      ),
                    ),
                    const SizedBox(height: 6),
                    Text(
                      'سجل دخولك للبدء في تنظيم مواعيدك الطبية بكل سهولة',
                      textAlign: TextAlign.center,
                      style: TextStyle(
                        fontSize: 13,
                        color: AppColors.white.withValues(alpha: 0.8),
                        height: 1.4,
                      ),
                    ),
                  ],
                ),
              ),

              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 24),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    const SizedBox(height: 24),

                    // =========================
                    // صورة العيادة
                    // =========================
                    ClipRRect(
                      borderRadius: BorderRadius.circular(20),
                      child: Image.asset(
                        'assets/images/login.png',
                        height: 180,
                        fit: BoxFit.cover,
                      ),
                    ),

                    const SizedBox(height: 24),

                    // =========================
                // الاسم الكامل
                // =========================
                    Container(
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: AppColors.white,
                        borderRadius: BorderRadius.circular(20),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          const Text(
                            'الاسم بالكامل',
                            textAlign: TextAlign.right,
                            style: TextStyle(
                              fontSize: 16,
                              fontWeight: FontWeight.bold,
                              color: AppColors.navyBlue,
                            ),
                          ),

                          const SizedBox(height: 8),

                          // =========================
                          // حقل الاسم
                          // =========================
                          Container(
                            height: 55,
                            decoration: BoxDecoration(
                              color: AppColors.lightGray,
                              borderRadius: BorderRadius.circular(35),
                            ),
                            child: TextField(
                              controller: nameController,
                              textAlign: TextAlign.right,
                              decoration: const InputDecoration(
                                hintText: 'ادخل اسمك الكامل',
                                hintStyle: TextStyle(
                                  color: Colors.grey,
                                ),
                                prefixIcon: Icon(
                                  Icons.person_outline,
                                  color: Colors.grey,
                                ),
                                border: InputBorder.none,
                                contentPadding: EdgeInsets.symmetric(
                                  vertical: 16,
                                  horizontal: 12,
                                ),
                              ),
                            ),
                          ),

                          const SizedBox(height: 20),

                          // =========================
                          // رقم الهاتف
                          // =========================
                          const Text(
                            'رقم الهاتف',
                            textAlign: TextAlign.right,
                            style: TextStyle(
                              fontSize: 16,
                              fontWeight: FontWeight.bold,
                              color: AppColors.navyBlue,
                            ),
                          ),

                          const SizedBox(height: 8),

                          // =========================
                          // حقل رقم الهاتف
                          // =========================
                          Container(
                            height: 55,
                            decoration: BoxDecoration(
                              color: AppColors.lightGray,
                              borderRadius: BorderRadius.circular(35),
                            ),
                            child: TextField(
                              controller: phoneController,
                              keyboardType: TextInputType.phone,
                              textAlign: TextAlign.right,
                              onChanged: (value) {
                                if (phoneError) {
                                  setState(() {
                                    phoneError = false;
                                  });
                                }
                              },
                              decoration: const InputDecoration(
                                hintText: 'مثال: 0999999999',
                                hintStyle: TextStyle(
                                  color: Colors.grey,
                                ),
                                prefixIcon: Icon(
                                  Icons.phone_outlined,
                                  color: Colors.grey,
                                ),
                                border: InputBorder.none,
                                contentPadding: EdgeInsets.symmetric(
                                  vertical: 16,
                                  horizontal: 12,
                                ),
                              ),
                            ),
                          ),

                          // =========================
                          // رسالة خطأ رقم الهاتف
                          // =========================
                          if (phoneError)
                            const Padding(
                              padding: EdgeInsets.only(
                                top: 8,
                                right: 12,
                              ),
                              child: Text(
                                'الرقم خاطئ',
                                textAlign: TextAlign.right,
                                style: TextStyle(
                                  color: AppColors.red,
                                  fontSize: 14,
                                ),
                              ),
                            ),
                        ],
                      ),
                    ),

                    const SizedBox(height: 24),

                // =========================
                // زر متابعة
                // =========================
                SizedBox(
                  height: 60,
                  child: ElevatedButton(

                    // 🟢 API:
                    // بدل الانتقال المباشر إلى OTP،
                    // أصبحنا نستدعي Backend أولاً.
                    onPressed: _requestOtp,

                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.dark1Green,
                      foregroundColor: Colors.white,
                      elevation: 0,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(35),
                      ),
                    ),

                    // 🟢 API:
                    // تغيير نص الزر أثناء الاتصال بالـ Backend
                    child: Obx(
                          () => authController.isLoading.value
                          ? const SizedBox(
                        width: 25,
                        height: 25,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: Colors.white,
                        ),
                      )
                          : const Text(
                        'متابعة',
                        style: TextStyle(
                          fontSize: 18,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                    ),
                  ),
                ),

                    const SizedBox(height: 20),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}