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
  String? phoneError;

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

                // العنوان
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

                // الوصف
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

                // صورة العيادة
                Container(
                  height: 320,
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

                // الاسم الكامل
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

                TextField(
                  controller: nameController,
                  textAlign: TextAlign.right,
                  decoration: InputDecoration(
                    hintText: 'ادخل اسمك الكامل',
                    hintStyle: const TextStyle(
                      color: Colors.grey,
                    ),
                    prefixIcon: const Icon(
                      Icons.person_outline,
                      color: Colors.grey,
                    ),
                    border: InputBorder.none,
                    filled: true,
                    fillColor: Colors.white,
                  ),
                ),

                const SizedBox(height: 20),

                // رقم الهاتف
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

                Row(
                  children: [
                    // رمز الدولة
                    const SizedBox(
                      width: 65,
                      child: Text(
                        '+963',
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontSize: 16,
                          color: Colors.black87,
                        ),
                      ),
                    ),

                    const SizedBox(width: 8),

                    Expanded(
                      child: TextField(
                        controller: phoneController,
                        keyboardType: TextInputType.phone,
                        textAlign: TextAlign.right,
                        onChanged: (value) {
                          if (phoneError != null) {
                            final v = value.trim();
                            final allDigits = v.isNotEmpty && v.codeUnits.every((c) => c >= 48 && c <= 57);
                            if (allDigits && v.length == 10) {
                              setState(() { phoneError = null; });
                            }
                          }
                        },
                        decoration: InputDecoration(
                          hintText:'مثال: 0999999999',
                          hintStyle: const TextStyle(

                            color: Colors.grey,
                          ),
                          prefixIcon: const Icon(
                            Icons.phone_outlined,
                            color: Colors.grey,
                          ),
                          errorText: phoneError,
                          errorStyle: const TextStyle(color: Colors.red),
                          border: InputBorder.none,
                          filled: true,
                          fillColor: Colors.white,
                        ),
                      ),
                    ),
                  ],
                ),

                const SizedBox(height: 35),

                // زر متابعة
                SizedBox(
                  height: 60,
                  child: ElevatedButton(
                    onPressed: () {
                      final phone = phoneController.text.trim();
                      if (nameController.text.trim().isEmpty || phone.isEmpty) {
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

                      final v = phone;
                      final allDigits = v.isNotEmpty && v.codeUnits.every((c) => c >= 48 && c <= 57);
                      if (!(allDigits && v.length == 10)) {
                        setState(() {
                          phoneError = 'الرقم خاطئ';
                        });
                        return;
                      }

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
                    child: const Row(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Text(
                          'متابعة',
                          style: TextStyle(
                            fontSize: 18,
                            fontWeight: FontWeight.bold,
                          ),
                        ),
                        SizedBox(width: 8),
                        Icon(Icons.arrow_back),
                      ],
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