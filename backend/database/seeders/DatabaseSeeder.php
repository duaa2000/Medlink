<?php

namespace Database\Seeders;

use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Governorate;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->seedAdmin();

        $this->seedDoctorWithClinicAndSecretary(
            doctorName: 'عمر كشكة',
            doctorPhone: '0999777888',
            specializationName: 'عصبية',
            clinicAddress: 'الجسر الأبيض',
            secretaryName: 'نها العلي',
            secretaryPhone: '0912121212',
            secretaryPassword: '0123456789',
        );

        $this->seedDoctorWithClinicAndSecretary(
            doctorName: 'رامي باغ',
            doctorPhone: '0911122233',
            specializationName: 'عينية',
            clinicAddress: 'الجسر الأبيض',
            secretaryName: 'منيرة الخطيب',
            secretaryPhone: '0999232323',
            secretaryPassword: '987654321',
        );
    }

    /**
     * Admin credentials come from config/seeder.php (backed by the local .env), never
     * hard-coded here, so the real password never lands in version control.
     */
    private function seedAdmin(): void
    {
        $admin = config('seeder.admin');

        if (! $admin['email'] || ! $admin['password']) {
            throw new RuntimeException(
                'SEED_ADMIN_EMAIL and SEED_ADMIN_PASSWORD must be set in .env before running db:seed.'
            );
        }

        User::query()->firstOrCreate(
            ['email' => $admin['email']],
            [
                'name' => $admin['name'] ?? 'MedLink Admin',
                'password' => $admin['password'],
            ],
        );
    }

    /**
     * Seed data is expected to run repeatedly against a dev/staging database, so every
     * lookup is keyed by its natural identifier (phone, name, code) to stay idempotent.
     */
    private function seedDoctorWithClinicAndSecretary(
        string $doctorName,
        string $doctorPhone,
        string $specializationName,
        string $clinicAddress,
        string $secretaryName,
        string $secretaryPhone,
        string $secretaryPassword,
    ): void {
        $specialization = Specialization::query()->firstOrCreate(['name' => $specializationName]);

        $damascus = Governorate::query()->firstOrCreate(
            ['code' => 'Damascus'],
            ['name_ar' => 'دمشق'],
        );

        $doctor = Doctor::query()->firstOrCreate(
            ['phone' => $doctorPhone],
            [
                'full_name' => $doctorName,
                'specialization_id' => $specialization->id,
                'status' => 'active',
            ],
        );

        $clinic = Clinic::query()->firstOrCreate(
            ['doctor_id' => $doctor->id],
            [
                'governorate_id' => $damascus->id,
                'address_text' => $clinicAddress,
                'status' => 'active',
            ],
        );

        ClinicStaff::query()->firstOrCreate(
            ['clinic_id' => $clinic->id, 'phone' => $secretaryPhone],
            [
                'doctor_id' => $doctor->id,
                'role' => 'secretary',
                'full_name' => $secretaryName,
                'password' => $secretaryPassword,
                'status' => 'active',
            ],
        );
    }
}
