import 'package:get/get.dart';

class HomeController extends GetxController {
  final RxInt patientCount = 0.obs;
  final RxString selectedDate = 'السبت، 25 أكتوبر'.obs;

  String get summaryText => 'إجمالي المواعيد المحجوزة: ${patientCount.value} مريض';

  void addPatient() {
    patientCount.value++;
  }

  void clearPatients() {
    patientCount.value = 0;
  }

  void changeDate(String date) {
    selectedDate.value = date;
  }
}
