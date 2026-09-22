/*
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

class OtpScreen extends StatefulWidget {
  final String phoneNumber;

  const OtpScreen({
    super.key,
    required this.phoneNumber,
  });

  @override
  State<OtpScreen> createState() => _OtpScreenState();
}

class _OtpScreenState extends State<OtpScreen> {
  final List<TextEditingController> otpControllers =
  List.generate(4, (_) => TextEditingController());

  final List<FocusNode> focusNodes =
  List.generate(4, (_) => FocusNode());

  Timer? timer;

  int secondsRemaining = 30;

  @override
  void initState() {
    super.initState();
    startTimer();
  }

  // =========================
  // تشغيل العداد
  // =========================
  void startTimer() {
    timer?.cancel();

    setState(() {
      secondsRemaining = 30;
    });

    timer = Timer.periodic(
      const Duration(seconds: 1),
          (timer) {
        if (secondsRemaining > 0) {
          setState(() {
            secondsRemaining--;
          });
        } else {
          timer.cancel();
        }
      },
    );
  }

  // =========================
  // إعادة إرسال الرمز
  // =========================
  void resendCode() {
    if (secondsRemaining > 0) {
      return;
    }

    // هنا لاحقاً نضع كود إرسال OTP من Firebase أو Backend

    startTimer();

    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(
        content: Text(
          'تم إعادة إرسال الرمز',
          textAlign: TextAlign.center,
        ),
      ),
    );
  }

  // =========================
  // التحقق من الرمز
  // =========================
  void verifyCode() {
    String otp = '';

    for (var controller in otpControllers) {
      otp += controller.text;
    }

    if (otp.length < 4) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'يرجى إدخال رمز التحقق كاملًا',
            textAlign: TextAlign.center,
          ),
        ),
      );

      return;
    }

    // الرمز أصبح جاهزاً
    // هنا لاحقاً نربطه مع Firebase أو Backend

    print('OTP: $otp');
    print('Phone: ${widget.phoneNumber}');

    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(
        content: Text(
          'تم التحقق بنجاح',
          textAlign: TextAlign.center,
        ),
      ),
    );

    // لاحقاً ننتقل للواجهة التالية هنا
  }

  // =========================
  // تنسيق رقم الهاتف
  // =========================
  String get maskedPhoneNumber {
    return widget.phoneNumber;
  }


  @override
  void dispose() {
    timer?.cancel();

    for (var controller in otpControllers) {
      controller.dispose();
    }

    for (var node in focusNodes) {
      node.dispose();
    }

    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: Colors.white,

        body: SafeArea(
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 24),
            child: Column(
              children: [
                // =========================
                // المحتوى العلوي
                // =========================
                Expanded(
                  child: Column(
                    children: [
                      const SizedBox(height: 90),

                      // العنوان
                      const Text(
                        'التحقق من رقم الهاتف',
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontSize: 23,
                          fontWeight: FontWeight.bold,
                          color: AppColors.navyBlue,
                        ),
                      ),

                      const SizedBox(height: 8),

                      // الوصف
                      const Text(
                        'لقد أرسلنا رمز التحقق إلى رقمك',
                        textAlign: TextAlign.center,
                        style: TextStyle(
                          fontSize: 15,
                          fontWeight: FontWeight.w500,
                          color: Colors.grey,
                        ),
                      ),

                      const SizedBox(height: 4),

                      // رقم الهاتف
                      Text(
                        maskedPhoneNumber,
                        textAlign: TextAlign.center,
                        textDirection: TextDirection.ltr,
                        style: const TextStyle(
                          fontSize: 15,
                          fontWeight: FontWeight.bold,
                          color: AppColors.navyBlue,
                        ),
                      ),

                      const SizedBox(height: 40),

                      // =========================
                      // خانات OTP
                      // =========================
                      Directionality(
                        textDirection: TextDirection.ltr,
                        child: Row(
                          mainAxisAlignment: MainAxisAlignment.center,
                          children: List.generate(
                            4,
                                (index) {
                              return Container(
                                width: 44,
                                height: 60,
                                margin: const EdgeInsets.symmetric(
                                  horizontal: 6,
                                ),
                                child: TextField(
                                  controller: otpControllers[index],
                                  focusNode: focusNodes[index],

                                  keyboardType: TextInputType.number,

                                  textAlign: TextAlign.center,

                                  style: const TextStyle(
                                    fontSize: 22,
                                    fontWeight: FontWeight.bold,
                                    color: AppColors.navyBlue,
                                  ),

                                  maxLength: 1,

                                  inputFormatters: [
                                    FilteringTextInputFormatter.digitsOnly,
                                  ],

                                  decoration: InputDecoration(
                                    counterText: '',
                                    filled: true,
                                    fillColor: Colors.white,

                                    border: OutlineInputBorder(
                                      borderRadius:
                                      BorderRadius.circular(15),
                                      borderSide: const BorderSide(
                                        color: AppColors.darkGray,
                                        width: 1,
                                      ),
                                    ),

                                    enabledBorder: OutlineInputBorder(
                                      borderRadius:
                                      BorderRadius.circular(15),
                                      borderSide: const BorderSide(
                                        color: AppColors.darkGray,
                                        width: 1,
                                      ),
                                    ),

                                    focusedBorder: OutlineInputBorder(
                                      borderRadius:
                                      BorderRadius.circular(15),
                                      borderSide: const BorderSide(
                                        color: AppColors.dark1Green,
                                        width: 2,
                                      ),
                                    ),
                                  ),

                                  onChanged: (value) {
                                    if (value.isNotEmpty &&
                                        index < 3) {
                                      focusNodes[index + 1].requestFocus();
                                    }

                                    if (value.isEmpty &&
                                        index > 0) {
                                      focusNodes[index - 1].requestFocus();
                                    }

                                    // التحقق تلقائياً عند إدخال الرقم الرابع
                                    if (index == 3 &&
                                        value.isNotEmpty) {
                                      FocusScope.of(context).unfocus();
                                    }
                                  },
                                ),
                              );
                            },
                          ),
                        ),
                      ),

                      const SizedBox(height: 14),

                      // =========================
                      // العداد
                      // =========================
                      Row(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          Text(
                            '00:${secondsRemaining.toString().padLeft(2, '0')}',
                            style: TextStyle(
                              fontSize: 13,
                              color: secondsRemaining > 0
                                  ? Colors.red
                                  : Colors.grey,
                            ),
                          ),

                          const SizedBox(width: 6),

                          const Icon(
                            Icons.access_time_outlined,
                            size: 16,
                            color: Colors.grey,
                          ),
                        ],
                      ),

                      const SizedBox(height: 6),

                      // =========================
                      // إعادة إرسال الرمز
                      // =========================
                      GestureDetector(
                        onTap: resendCode,
                        child: Text(
                          'إعادة إرسال الرمز',
                          style: TextStyle(
                            fontSize: 15,
                            fontWeight: FontWeight.bold,
                            color: secondsRemaining == 0
                                ? AppColors.dark1Green
                                : Colors.grey,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),

                // =========================
                // زر تحقق الآن
                // =========================
                Padding(
                  padding: const EdgeInsets.only(
                    bottom: 55,
                  ),
                  child: SizedBox(
                    width: double.infinity,
                    height: 60,
                    child: ElevatedButton(
                      onPressed: verifyCode,
                      style: ElevatedButton.styleFrom(
                        backgroundColor:
                        AppColors.dark1Green,
                        foregroundColor: Colors.white,
                        elevation: 0,

                        shape: RoundedRectangleBorder(
                          borderRadius:
                          BorderRadius.circular(35),
                        ),
                      ),
                      child: const Text(
                        'تحقق الآن',
                        style: TextStyle(
                          fontSize: 17,
                          fontWeight: FontWeight.bold,
                        ),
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
}*/
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';

// 🟢 API - إضافة جديدة
import '../../../controllers/auth_controller.dart';
import '../../../core/constants/app_colors.dart';
import '../home/patient_home_screen.dart';
import '../widgets/dark_header.dart';
import '../../../services/push_notification_service.dart';

class OtpScreen extends StatefulWidget {
  final String phoneNumber;

  // 🟢 API - إضافة جديدة
  // نحتاج الاسم عند إعادة إرسال OTP
  final String fullName;

  const OtpScreen({
    super.key,
    required this.phoneNumber,

    // 🟢 API - إضافة جديدة
    required this.fullName,
  });

  @override
  State<OtpScreen> createState() => _OtpScreenState();
}

class _OtpScreenState extends State<OtpScreen> {
  // 🟢 API - إضافة جديدة
  // الاتصال بـ AuthController
  final AuthController authController = Get.put(AuthController());

  // =========================
  // خانات OTP - عددها 6
  // =========================
  final List<TextEditingController> otpControllers = List.generate(
    6,
    (_) => TextEditingController(),
  );

  final List<FocusNode> focusNodes = List.generate(6, (_) => FocusNode());

  // =========================
  // العداد
  // =========================
  Timer? timer;

  int secondsRemaining = 30;

  // =========================
  // حالة انتهاء الرمز
  // =========================
  bool isCodeExpired = false;

  @override
  void initState() {
    super.initState();

    startTimer();
  }

  // =========================
  // تشغيل العداد
  // =========================
  void startTimer() {
    timer?.cancel();

    setState(() {
      secondsRemaining = 30;
      isCodeExpired = false;
    });

    timer = Timer.periodic(const Duration(seconds: 1), (timer) {
      if (secondsRemaining > 0) {
        setState(() {
          secondsRemaining--;
        });
      } else {
        timer.cancel();

        setState(() {
          isCodeExpired = true;
        });
      }
    });
  }

  // =========================
  // إعادة إرسال الرمز
  // =========================

  // 🟢 API - تم تعديل الدالة لتصبح async
  Future<void> resendCode() async {
    if (!isCodeExpired) {
      return;
    }

    // 🟢 API
    // إرسال طلب OTP جديد إلى Backend
    final success = await authController.requestOtp(
      phone: widget.phoneNumber,
      fullName: widget.fullName,
    );

    // التأكد أن الشاشة ما زالت موجودة
    if (!mounted) return;

    if (success) {
      // مسح جميع الخانات
      for (var controller in otpControllers) {
        controller.clear();
      }

      // تشغيل العداد من جديد
      startTimer();

      // الانتقال لأول خانة
      FocusScope.of(context).requestFocus(focusNodes[0]);

      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'تم إعادة إرسال رمز التحقق',
            textAlign: TextAlign.center,
          ),
        ),
      );
    } else {
      // 🟢 API
      // في حال فشل الاتصال بالـ Backend
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'تعذر إعادة إرسال رمز التحقق',
            textAlign: TextAlign.center,
          ),
        ),
      );
    }
  }

  // =========================
  // التحقق من الرمز
  // =========================

  // 🟢 API - تم تحويل الدالة إلى Future
  Future<void> verifyCode() async {
    // إذا انتهت صلاحية الرمز
    if (isCodeExpired) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'انتهت صلاحية رمز التحقق، يرجى إعادة إرسال الرمز',
            textAlign: TextAlign.center,
          ),
        ),
      );

      return;
    }

    // تجميع الرمز
    String otp = '';

    for (var controller in otpControllers) {
      otp += controller.text;
    }

    // التأكد من إدخال 6 أرقام
    if (otp.length < 6) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'يرجى إدخال رمز التحقق المكون من 6 أرقام',
            textAlign: TextAlign.center,
          ),
        ),
      );

      return;
    }

    // =========================
    // 🟢 API
    // إرسال OTP إلى Backend
    // =========================

    final success = await authController.verifyOtp(
      phone: widget.phoneNumber,
      code: otp,
    );

    // التأكد أن الشاشة ما زالت موجودة
    if (!mounted) return;

    // =========================
    // نتيجة التحقق
    // =========================

    if (success) {
      // 🟢 API
      // الجلسة صارت موثّقة، فيمكن الآن ربط توكن الجهاز بهذا المريض
      // (NOTIFICATION_SYSTEM_PLAN.md §5.1). لا ننتظر النتيجة: فشل التسجيل
      // أو رفض إذن الإشعارات يجب ألا يمنع الدخول إلى التطبيق.
      unawaited(PushNotificationService.instance.registerDevice());

      // تم التحقق والحصول على Token
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('تم التحقق بنجاح', textAlign: TextAlign.center),
        ),
      );

      // 🟢 API
      // الجلسة أصبحت موثّقة الآن (authController.verifyOtp تكفّل بذلك) —
      // الانتقال إلى Home مع إزالة كل شاشات تسجيل الدخول من المكدس.
      Navigator.pushAndRemoveUntil(
        context,
        MaterialPageRoute(builder: (context) => const PatientHomeScreen()),
        (route) => false,
      );
    } else {
      // 🟢 API
      // OTP غير صحيح أو حصل خطأ في Backend
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('رمز التحقق غير صحيح', textAlign: TextAlign.center),
        ),
      );
    }
  }

  // =========================
  // تنظيف الموارد
  // =========================
  @override
  void dispose() {
    timer?.cancel();

    for (var controller in otpControllers) {
      controller.dispose();
    }

    for (var node in focusNodes) {
      node.dispose();
    }

    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        backgroundColor: AppColors.lightGreen,
        body: Column(
          children: [
            // =========================
            // الرأس الداكن: زر الرجوع والعنوان
            // =========================
            DarkHeader(
              leading: DarkHeaderIconButton(
                icon: Icons.arrow_back,
                onPressed: () => Navigator.of(context).pop(),
              ),
              child: const Text(
                'التحقق من رقم الهاتف',
                textAlign: TextAlign.center,
                style: TextStyle(
                  fontSize: 18,
                  fontWeight: FontWeight.bold,
                  color: AppColors.white,
                ),
              ),
            ),

            Expanded(
              child: SafeArea(
                top: false,
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 24),
                  child: Column(
                    children: [
                      // =========================
                      // المحتوى العلوي
                      // =========================
                      Expanded(
                        child: SingleChildScrollView(
                          child: Column(
                            children: [
                              const SizedBox(height: 28),

                              // =========================
                              // الوصف
                              // =========================
                              const Text(
                                'لقد أرسلنا رمز التحقق إلى رقمك',
                                textAlign: TextAlign.center,
                                style: TextStyle(
                                  fontSize: 15,
                                  fontWeight: FontWeight.w500,
                                  color: Colors.grey,
                                ),
                              ),

                              const SizedBox(height: 4),

                              // =========================
                              // رقم الهاتف كامل
                              // =========================
                              Text(
                                widget.phoneNumber,
                                textAlign: TextAlign.center,
                                textDirection: TextDirection.ltr,
                                style: const TextStyle(
                                  fontSize: 15,
                                  fontWeight: FontWeight.bold,
                                  color: AppColors.navyBlue,
                                ),
                              ),

                              const SizedBox(height: 40),

                              // =========================
                              // خانات OTP - 6 خانات
                              // =========================
                              Directionality(
                                textDirection: TextDirection.ltr,
                                child: Row(
                                  mainAxisAlignment: MainAxisAlignment.center,
                                  children: List.generate(6, (index) {
                                    return Container(
                                      width: 42,
                                      height: 58,
                                      margin: const EdgeInsets.symmetric(
                                        horizontal: 3,
                                      ),
                                      child: TextField(
                                        controller: otpControllers[index],
                                        focusNode: focusNodes[index],
                                        keyboardType: TextInputType.number,
                                        textAlign: TextAlign.center,
                                        style: const TextStyle(
                                          fontSize: 20,
                                          fontWeight: FontWeight.bold,
                                          color: AppColors.navyBlue,
                                        ),
                                        maxLength: 1,
                                        inputFormatters: [
                                          FilteringTextInputFormatter
                                              .digitsOnly,
                                        ],
                                        decoration: InputDecoration(
                                          counterText: '',
                                          filled: true,
                                          fillColor: Colors.white,
                                          border: OutlineInputBorder(
                                            borderRadius: BorderRadius.circular(
                                              14,
                                            ),
                                            borderSide: const BorderSide(
                                              color: AppColors.darkGray,
                                              width: 1,
                                            ),
                                          ),
                                          enabledBorder: OutlineInputBorder(
                                            borderRadius: BorderRadius.circular(
                                              14,
                                            ),
                                            borderSide: const BorderSide(
                                              color: AppColors.darkGray,
                                              width: 1,
                                            ),
                                          ),
                                          focusedBorder: OutlineInputBorder(
                                            borderRadius: BorderRadius.circular(
                                              14,
                                            ),
                                            borderSide: const BorderSide(
                                              color: AppColors.dark1Green,
                                              width: 2,
                                            ),
                                          ),
                                        ),
                                        onChanged: (value) {
                                          // الانتقال للخانة التالية
                                          if (value.isNotEmpty && index < 5) {
                                            focusNodes[index + 1]
                                                .requestFocus();
                                          }

                                          // الرجوع للخانة السابقة
                                          if (value.isEmpty && index > 0) {
                                            focusNodes[index - 1]
                                                .requestFocus();
                                          }

                                          // عند إدخال الرقم السادس
                                          if (index == 5 && value.isNotEmpty) {
                                            FocusScope.of(context).unfocus();
                                          }
                                        },
                                      ),
                                    );
                                  }),
                                ),
                              ),

                              const SizedBox(height: 14),

                              // =========================
                              // العداد
                              // =========================
                              Row(
                                mainAxisAlignment: MainAxisAlignment.center,
                                children: [
                                  Text(
                                    '00:${secondsRemaining.toString().padLeft(2, '0')}',
                                    style: TextStyle(
                                      fontSize: 13,
                                      color: isCodeExpired
                                          ? Colors.grey
                                          : Colors.red,
                                    ),
                                  ),
                                  const SizedBox(width: 6),
                                  const Icon(
                                    Icons.access_time_outlined,
                                    size: 16,
                                    color: Colors.grey,
                                  ),
                                ],
                              ),

                              const SizedBox(height: 6),

                              // =========================
                              // إعادة إرسال الرمز
                              // =========================
                              GestureDetector(
                                onTap: isCodeExpired ? resendCode : null,
                                child: Text(
                                  'إعادة إرسال الرمز',
                                  style: TextStyle(
                                    fontSize: 15,
                                    fontWeight: FontWeight.bold,
                                    color: isCodeExpired
                                        ? AppColors.dark1Green
                                        : Colors.grey,
                                  ),
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),

                      // =========================
                      // زر تحقق الآن
                      // =========================
                      Padding(
                        padding: const EdgeInsets.only(bottom: 55),
                        child: SizedBox(
                          width: double.infinity,
                          height: 60,
                          child: ElevatedButton(
                            onPressed: isCodeExpired ? null : verifyCode,
                            style: ElevatedButton.styleFrom(
                              backgroundColor: AppColors.dark1Green,
                              disabledBackgroundColor: Colors.grey.shade300,
                              foregroundColor: Colors.white,
                              disabledForegroundColor: Colors.grey.shade600,
                              elevation: 0,
                              shape: RoundedRectangleBorder(
                                borderRadius: BorderRadius.circular(35),
                              ),
                            ),
                            child: const Text(
                              'تحقق الآن',
                              style: TextStyle(
                                fontSize: 17,
                                fontWeight: FontWeight.bold,
                              ),
                            ),
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
