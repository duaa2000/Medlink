import 'package:flutter_test/flutter_test.dart';
import 'package:scrmedlink/core/utils/clinic_formatters.dart';
import 'package:scrmedlink/models/appointment.dart';
import 'package:scrmedlink/models/doctor.dart';

/// A doctor exactly as `GET /api/v1/doctors` serialises one.
Map<String, dynamic> doctorJson() => {
      'id': 12,
      'full_name': 'د. ليلى حداد',
      'photo_url': 'https://api.medlink.sy/storage/doctors/12.jpg',
      'specialization': {'id': 3, 'name': 'أطفال'},
      'clinic_count': 2,
      'governorates': [
        {'id': 1, 'code': 'Damascus', 'name_ar': 'دمشق'},
      ],
      'nearest_distance_km': null,
      'clinics': [
        {
          'clinic_id': 45,
          'address': {
            'governorate': {'id': 1, 'code': 'Damascus', 'name_ar': 'دمشق'},
            'text': 'المزة، شارع الجلاء',
            'latitude': '33.510414',
            'longitude': '36.278336',
          },
          'phone_number': '+963112345678',
          'working_hours': [
            {
              'day_of_week': 'sunday',
              'start_time': '09:00',
              'end_time': '13:00',
              'daily_booking_opening_time': '07:30',
            },
          ],
          'is_available': true,
          'notes': 'يرجى الحضور قبل الموعد بعشر دقائق.',
          'examination_fee': '50000.00',
          'timezone': 'Asia/Damascus',
        },
        {
          'clinic_id': 61,
          'address': {
            'governorate': {'id': 9, 'code': 'Aleppo', 'name_ar': 'حلب'},
            'text': null,
            'latitude': null,
            'longitude': null,
          },
          'phone_number': null,
          'working_hours': <dynamic>[],
          'is_available': false,
          'notes': null,
          'examination_fee': null,
          'timezone': 'Asia/Damascus',
        },
      ],
    };

void main() {
  group('Doctor.tryParse', () {
    test('parses the documented payload', () {
      final doctor = Doctor.tryParse(doctorJson())!;

      expect(doctor.id, 12);
      expect(doctor.fullName, 'د. ليلى حداد');
      expect(doctor.specialization?.name, 'أطفال');
      expect(doctor.governorates.single.nameAr, 'دمشق');
      expect(doctor.clinics, hasLength(2));
      expect(doctor.nearestDistanceKm, isNull);
    });

    test('a hidden phone stays null rather than becoming an empty string', () {
      final doctor = Doctor.tryParse(doctorJson())!;

      expect(doctor.clinics[0].phoneNumber, '+963112345678');
      expect(doctor.clinics[1].phoneNumber, isNull);
    });

    test('is_available reflects the subscription, not the hours', () {
      final doctor = Doctor.tryParse(doctorJson())!;

      expect(doctor.clinics[0].isAvailable, isTrue);
      expect(doctor.clinics[1].isAvailable, isFalse);
    });

    test('the fee stays a decimal string', () {
      final doctor = Doctor.tryParse(doctorJson())!;

      expect(doctor.clinics[0].examinationFee, '50000.00');
      expect(doctor.clinics[1].examinationFee, isNull);
    });

    test('returns null when the payload identifies no doctor', () {
      expect(Doctor.tryParse({'full_name': 'بلا معرف'}), isNull);
      expect(Doctor.tryParse('not a map'), isNull);
    });
  });

  group('Appointment.tryParse', () {
    Map<String, dynamic> visitJson({String status = 'booked'}) => {
          'id': 9001,
          'clinic': doctorJson()['clinics'][0],
          'session': {
            'session_date': '2026-08-23',
            'start_time': '09:00',
            'end_time': '13:00',
            'status': 'open',
          },
          'status': status,
          'booking_channel': 'advance',
          'attendee_name': null,
          'queue_number': null,
          'expected_time': null,
          'booked_at': '2026-08-16T10:22:41+03:00',
          'checked_in_at': null,
          'cancellation_reason': null,
        };

    test('parses the documented payload', () {
      final appointment = Appointment.tryParse(visitJson())!;

      expect(appointment.id, 9001);
      expect(appointment.status, 'booked');
      expect(appointment.session?.sessionDate, '2026-08-23');
      expect(appointment.clinic?.id, 45);
      expect(appointment.bookingChannel, 'advance');
    });

    test('an unassigned queue number stays null', () {
      final appointment = Appointment.tryParse(visitJson())!;

      expect(appointment.queueNumber, isNull);
      expect(appointment.expectedTime, isNull);
    });

    test('only a booked appointment is cancellable', () {
      expect(Appointment.tryParse(visitJson())!.isCancellable, isTrue);

      for (final status in ['called', 'in_progress', 'late']) {
        expect(
          Appointment.tryParse(visitJson(status: status))!.isCancellable,
          isFalse,
          reason: '$status must not offer cancellation',
        );
      }
    });
  });

  group('ClinicFormatters.groupWorkingHours', () {
    WorkingHours hours(String day, String start, String end) =>
        WorkingHours(dayOfWeek: day, startTime: start, endTime: end);

    test('collapses consecutive days that share hours', () {
      final groups = ClinicFormatters.groupWorkingHours([
        hours('sunday', '09:00', '15:00'),
        hours('monday', '09:00', '15:00'),
        hours('tuesday', '09:00', '15:00'),
        hours('wednesday', '09:00', '15:00'),
        hours('thursday', '09:00', '15:00'),
      ]);

      expect(groups, hasLength(1));
      expect(groups.single.daysLabel, 'الأحد إلى الخميس');
      expect(groups.single.timeLabel, '9:00 ص - 3:00 م');
    });

    test('a single day is not rendered as a range', () {
      final groups =
          ClinicFormatters.groupWorkingHours([hours('sunday', '09:00', '13:00')]);

      expect(groups.single.daysLabel, 'الأحد');
    });

    test('a gap in the week starts a new group', () {
      final groups = ClinicFormatters.groupWorkingHours([
        hours('sunday', '09:00', '13:00'),
        hours('tuesday', '09:00', '13:00'),
      ]);

      expect(groups.map((group) => group.daysLabel), ['الأحد', 'الثلاثاء']);
    });

    test('differing hours on adjacent days stay separate', () {
      final groups = ClinicFormatters.groupWorkingHours([
        hours('sunday', '09:00', '13:00'),
        hours('monday', '16:00', '20:00'),
      ]);

      expect(groups, hasLength(2));
      expect(groups[1].timeLabel, '4:00 م - 8:00 م');
    });

    test('two sessions on one day are kept apart', () {
      final groups = ClinicFormatters.groupWorkingHours([
        hours('sunday', '09:00', '13:00'),
        hours('sunday', '16:00', '20:00'),
      ]);

      expect(groups, hasLength(2));
    });

    test('entries with no times are skipped', () {
      final groups = ClinicFormatters.groupWorkingHours([
        const WorkingHours(dayOfWeek: 'sunday'),
      ]);

      expect(groups, isEmpty);
    });
  });

  group('ClinicFormatters.formatTime', () {
    test('reformats to a 12-hour Arabic clock without converting', () {
      expect(ClinicFormatters.formatTime('00:30'), '12:30 ص');
      expect(ClinicFormatters.formatTime('09:00'), '9:00 ص');
      expect(ClinicFormatters.formatTime('12:00'), '12:00 م');
      expect(ClinicFormatters.formatTime('13:05'), '1:05 م');
      expect(ClinicFormatters.formatTime('23:45'), '11:45 م');
    });

    test('is empty for a missing time', () {
      expect(ClinicFormatters.formatTime(null), '');
    });
  });

  group('ClinicFormatters.formatFee', () {
    test('groups thousands and drops the decimals', () {
      expect(ClinicFormatters.formatFee('50000.00'), '50,000 ل.س');
      expect(ClinicFormatters.formatFee('750.00'), '750 ل.س');
      expect(ClinicFormatters.formatFee('1234567.89'), '1,234,567 ل.س');
    });

    test('is null when the clinic published no fee', () {
      expect(ClinicFormatters.formatFee(null), isNull);
      expect(ClinicFormatters.formatFee(''), isNull);
    });
  });

  group('ClinicFormatters.clinicLabel', () {
    test('labels clinics by their stable position', () {
      expect(ClinicFormatters.clinicLabel(0), 'العيادة الأولى');
      expect(ClinicFormatters.clinicLabel(1), 'العيادة الثانية');
      expect(ClinicFormatters.clinicLabel(9), 'العيادة 10');
    });
  });
}
