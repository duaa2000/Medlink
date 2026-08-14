import 'package:flutter/material.dart';
import '../OTP/otp_screen.dart';

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final TextEditingController nameController = TextEditingController();
  final TextEditingController phoneController = TextEditingController();

  bool phoneError = false;

  @override
  void dispose() {
    nameController.dispose();
    phoneController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: Colors.white,
        body: SafeArea(
          child: SingleChildScrollView(
            padding: const EdgeInsets.symmetric(horizontal: 24),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: 20),

                // =========================
                // العنوان
                // =========================
                const Text(
                  'مرحباً بك في MedLink',
                  textAlign: TextAlign.center,
                  style: TextStyle(
                    fontSize: 25,
                    fontWeight: FontWeight.bold,
                    color: Color(0xFF0E2E4A),
                  ),
                ),

                const SizedBox(height: 8),

                // =========================
                // الوصف
                // =========================
                const Text(
                  'سجل دخولك للبدء في تنظيم مواعيدك الطبية بكل\nسهولة',
                  textAlign: TextAlign.center,
                  style: TextStyle(
                    fontSize: 16,
                    color: Colors.grey,
                    height: 1.4,
                  ),
                ),

                const SizedBox(height: 24),

                // =========================
                // صورة العيادة
                // =========================
                Container(
                  height: 220,
                  decoration: BoxDecoration(
                    border: Border.all(
                      color: const Color(0xFF1976D2),
                      width: 4,
                    ),
                    borderRadius: BorderRadius.circular(28),
                  ),
                  child: ClipRRect(
                    borderRadius: BorderRadius.circular(24),
                    child: Image.asset(
                      'assets/images/login.png',
                      fit: BoxFit.cover,
                    ),
                  ),
                ),

                const SizedBox(height: 28),

                // =========================
                // الاسم الكامل
                // =========================
                const Text(
                  'الاسم بالكامل',
                  textAlign: TextAlign.right,
                  style: TextStyle(
                    fontSize: 18,
                    fontWeight: FontWeight.bold,
                    color: Colors.black,
                  ),
                ),

                const SizedBox(height: 8),

                // =========================
                // حقل الاسم
                // =========================
                Container(
                  height: 55,
                  decoration: BoxDecoration(
                    color: const Color(0xFFF2F2F2),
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
                    fontSize: 18,
                    fontWeight: FontWeight.bold,
                    color: Colors.black,
                  ),
                ),

                const SizedBox(height: 8),

                // =========================
                // حقل رقم الهاتف
                // =========================
                Container(
                  height: 55,
                  decoration: BoxDecoration(
                    color: const Color(0xFFF2F2F2),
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
                        color: Colors.red,
                        fontSize: 14,
                      ),
                    ),
                  ),

                const SizedBox(height: 35),

                // =========================
                // زر متابعة
                // =========================
                SizedBox(
                  height: 60,
                  child: ElevatedButton(
                    onPressed: () {
                      if (nameController.text.trim().isEmpty ||
                          phoneController.text.trim().isEmpty) {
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

                      // التحقق من رقم الهاتف
                      final phone = phoneController.text.trim();

                      if (phone.length != 10 ||
                          !phone.startsWith('09')) {
                        setState(() {
                          phoneError = true;
                        });

                        return;
                      }

                      // الرقم صحيح، الانتقال إلى شاشة OTP
                      Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (context) => OtpScreen(
                            phoneNumber: phone,
                          ),
                        ),
                      );
                    },
                    style: ElevatedButton.styleFrom(
                      backgroundColor: const Color(0xFF1E6262),
                      foregroundColor: Colors.white,
                      elevation: 0,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(35),
                      ),
                    ),
                    child: const Text(
                      'متابعة',
                      style: TextStyle(
                        fontSize: 18,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ),
                ),

                const SizedBox(height: 20),
              ],
            ),
          ),
        ),
      ),
    );
  }
}