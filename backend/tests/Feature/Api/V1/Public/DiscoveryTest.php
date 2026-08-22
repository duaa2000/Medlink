<?php

namespace Tests\Feature\Api\V1\Public;

use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\ScheduleTemplate;
use App\Models\Specialization;
use Database\Factories\GovernorateFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function doctorWithClinic(array $clinic = [], array $doctor = []): Doctor
    {
        $record = Doctor::factory()->create($doctor);
        Clinic::factory()->create([...$clinic, 'doctor_id' => $record->id]);

        return $record;
    }

    public function test_governorates_returns_the_seeded_reference_data(): void
    {
        $response = $this->getJson('/api/v1/governorates');

        $response->assertOk()->assertJsonPath('success', true);

        $this->assertCount(14, $response->json('data.items'));
        $this->assertContains('Damascus', array_column($response->json('data.items'), 'code'));
    }

    public function test_specializations_excludes_inactive_ones(): void
    {
        Specialization::factory()->create(['name' => 'أطفال']);
        Specialization::factory()->inactive()->create(['name' => 'عيون']);

        $names = array_column($this->getJson('/api/v1/specializations')->json('data.items'), 'name');

        $this->assertContains('أطفال', $names);
        $this->assertNotContains('عيون', $names);
    }

    public function test_doctor_search_is_paginated_and_enveloped(): void
    {
        $this->doctorWithClinic();

        $this->getJson('/api/v1/doctors')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success', 'message', 'errors',
                'data' => [
                    'items' => [['id', 'full_name', 'photo_url', 'specialization', 'clinic_count', 'governorates', 'nearest_distance_km']],
                    'pagination' => ['current_page', 'per_page', 'total', 'last_page', 'has_more'],
                ],
            ]);
    }

    public function test_doctor_search_never_exposes_administrative_fields(): void
    {
        $this->doctorWithClinic(doctor: ['phone' => '+963900000111', 'email' => 'dr@example.test']);

        $response = $this->getJson('/api/v1/doctors')->assertOk();

        $response->assertJsonMissingPath('data.items.0.phone');
        $response->assertJsonMissingPath('data.items.0.email');
        $response->assertJsonMissingPath('data.items.0.status');
        $this->assertStringNotContainsString('dr@example.test', $response->getContent());
    }

    public function test_inactive_and_clinicless_doctors_are_not_discoverable(): void
    {
        $this->doctorWithClinic(doctor: ['full_name' => 'Dr Visible']);
        $this->doctorWithClinic(clinic: ['status' => 'inactive'], doctor: ['full_name' => 'Dr Unsubscribed']);
        Doctor::factory()->create(['full_name' => 'Dr NoClinic']);
        $this->doctorWithClinic(doctor: ['full_name' => 'Dr Inactive', 'status' => 'inactive']);

        $names = array_column($this->getJson('/api/v1/doctors')->json('data.items'), 'full_name');

        $this->assertContains('Dr Visible', $names);
        $this->assertNotContains('Dr Unsubscribed', $names);
        $this->assertNotContains('Dr NoClinic', $names);
        $this->assertNotContains('Dr Inactive', $names);
    }

    public function test_governorate_filter_matches_through_the_clinic(): void
    {
        $damascus = GovernorateFactory::ensure('Damascus');
        $aleppo = GovernorateFactory::ensure('Aleppo');

        $this->doctorWithClinic(['governorate_id' => $damascus->id], ['full_name' => 'Dr Damascus']);
        $this->doctorWithClinic(['governorate_id' => $aleppo->id], ['full_name' => 'Dr Aleppo']);

        $names = array_column(
            $this->getJson('/api/v1/doctors?governorate_id='.$damascus->id)->json('data.items'),
            'full_name'
        );

        $this->assertSame(['Dr Damascus'], $names);
    }

    public function test_a_doctor_practising_in_two_governorates_matches_either(): void
    {
        $damascus = GovernorateFactory::ensure('Damascus');
        $aleppo = GovernorateFactory::ensure('Aleppo');

        $doctor = Doctor::factory()->create(['full_name' => 'Dr Both']);
        Clinic::factory()->create(['doctor_id' => $doctor->id, 'governorate_id' => $damascus->id]);
        Clinic::factory()->create(['doctor_id' => $doctor->id, 'governorate_id' => $aleppo->id]);

        foreach ([$damascus, $aleppo] as $governorate) {
            $names = array_column(
                $this->getJson('/api/v1/doctors?governorate_id='.$governorate->id)->json('data.items'),
                'full_name'
            );

            $this->assertSame(['Dr Both'], $names);
        }
    }

    public function test_sort_is_allowlisted_and_per_page_is_bounded(): void
    {
        $this->getJson('/api/v1/doctors?sort=created_at')->assertStatus(422)
            ->assertJsonPath('errors.code', 'VALIDATION_FAILED');

        $this->getJson('/api/v1/doctors?per_page=51')->assertStatus(422);

        // 'nearest' is meaningless without coordinates.
        $this->getJson('/api/v1/doctors?sort=nearest')->assertStatus(422);

        // One coordinate without the other.
        $this->getJson('/api/v1/doctors?latitude=33.5')->assertStatus(422);
    }

    public function test_a_sql_injection_payload_in_the_search_term_is_harmless(): void
    {
        $this->doctorWithClinic(doctor: ['full_name' => 'Dr Safe']);

        $response = $this->getJson('/api/v1/doctors?q='.urlencode("' OR 1=1 --"));

        $response->assertOk();
        $this->assertSame([], $response->json('data.items'));
        $this->assertDatabaseHas('doctors', ['full_name' => 'Dr Safe']);
    }

    public function test_a_like_wildcard_in_the_search_term_does_not_widen_the_search(): void
    {
        $this->doctorWithClinic(doctor: ['full_name' => 'Dr Safe']);

        $response = $this->getJson('/api/v1/doctors?q=%25');

        $this->assertSame([], $response->json('data.items'));
    }

    public function test_html_in_a_stored_name_is_returned_as_json_data_not_markup(): void
    {
        $this->doctorWithClinic(doctor: ['full_name' => '<script>alert(1)</script>']);

        $response = $this->getJson('/api/v1/doctors')->assertOk();

        // The payload is JSON, so the browser never parses it as markup. The
        // value must round-trip byte-for-byte rather than being mangled by
        // server-side escaping — escaping belongs at the render layer, and the
        // Flutter client renders it as text.
        $response->assertHeader('content-type', 'application/json');
        $this->assertSame('<script>alert(1)</script>', $response->json('data.items.0.full_name'));

        // json_encode escapes the forward slash, so no closing tag can terminate
        // an enclosing <script> block if the payload were ever inlined.
        $this->assertStringNotContainsString('</script>', $response->getContent());
    }

    public function test_nearest_sort_returns_a_distance_and_orders_by_it(): void
    {
        $near = $this->doctorWithClinic(
            ['latitude' => 33.5102, 'longitude' => 36.2913],
            ['full_name' => 'Dr Near']
        );
        $far = $this->doctorWithClinic(
            ['latitude' => 36.2021, 'longitude' => 37.1343],
            ['full_name' => 'Dr Far']
        );

        $items = $this->getJson('/api/v1/doctors?sort=nearest&latitude=33.5138&longitude=36.2765')
            ->assertOk()
            ->json('data.items');

        $this->assertSame(['Dr Near', 'Dr Far'], array_column($items, 'full_name'));
        $this->assertNotNull($items[0]['nearest_distance_km']);
        $this->assertLessThan($items[1]['nearest_distance_km'], $items[0]['nearest_distance_km']);
    }

    public function test_distance_is_null_when_no_coordinates_are_supplied(): void
    {
        $this->doctorWithClinic(['latitude' => 33.5102, 'longitude' => 36.2913]);

        $this->getJson('/api/v1/doctors')
            ->assertOk()
            ->assertJsonPath('data.items.0.nearest_distance_km', null);
    }

    public function test_unknown_doctor_is_a_clean_404(): void
    {
        $response = $this->getJson('/api/v1/doctors/999999');

        $response->assertNotFound()->assertJsonPath('errors.code', 'NOT_FOUND');
        $this->assertStringNotContainsString('App\\', $response->getContent());
    }

    public function test_an_inactive_doctor_profile_is_a_404(): void
    {
        $doctor = $this->doctorWithClinic(doctor: ['status' => 'inactive']);

        $this->getJson('/api/v1/doctors/'.$doctor->id)->assertNotFound();
    }

    public function test_the_clinic_index_endpoints_no_longer_exist(): void
    {
        // Consolidated into GET /api/v1/doctors/{doctor}.
        $this->getJson('/api/v1/clinics')->assertNotFound();
        $this->getJson('/api/v1/clinics/1')->assertNotFound();
    }

    // ------------------------------------------------- clinics embedded in list

    public function test_the_list_embeds_each_doctors_clinics_in_full(): void
    {
        // The mobile app has no doctor-detail screen, so the patient chooses a
        // clinic straight from these results.
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create(['doctor_id' => $doctor->id]);
        ScheduleTemplate::factory()->forClinic($clinic)->create();

        $this->getJson('/api/v1/doctors')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'items' => [[
                        'id', 'full_name', 'photo_url', 'specialization',
                        'clinic_count', 'governorates', 'nearest_distance_km',
                        'clinics' => [[
                            'clinic_id',
                            'address' => ['governorate', 'text', 'latitude', 'longitude'],
                            'phone_number',
                            'working_hours' => [['day_of_week', 'start_time', 'end_time', 'daily_booking_opening_time']],
                            'is_available', 'notes', 'examination_fee', 'timezone',
                        ]],
                    ]],
                ],
            ]);
    }

    public function test_list_and_profile_serialise_a_clinic_identically(): void
    {
        // Both paths share PublicClinicResource, so the shapes must not drift.
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create(['doctor_id' => $doctor->id]);
        ScheduleTemplate::factory()->forClinic($clinic)->create();

        $fromList = $this->getJson('/api/v1/doctors')->json('data.items.0.clinics.0');
        $fromProfile = $this->getJson('/api/v1/doctors/'.$doctor->id)->json('data.clinics.0');

        $this->assertSame($fromProfile, $fromList);
    }

    public function test_working_hours_and_opening_time_appear_in_the_list(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create([
            'doctor_id' => $doctor->id,
            'daily_booking_enabled' => true,
            'daily_booking_opens_minutes_before' => 90,
        ]);

        ScheduleTemplate::factory()->forClinic($clinic)->onDay('tuesday')
            ->between('16:00:00', '20:00:00')->create();
        ScheduleTemplate::factory()->forClinic($clinic)->onDay('sunday')
            ->between('09:00:00', '13:00:00')->create();

        $hours = $this->getJson('/api/v1/doctors')->json('data.items.0.clinics.0.working_hours');

        $this->assertSame(['sunday', 'tuesday'], array_column($hours, 'day_of_week'));
        $this->assertSame('07:30', $hours[0]['daily_booking_opening_time']);
        $this->assertSame('14:30', $hours[1]['daily_booking_opening_time']);
    }

    public function test_a_hidden_phone_stays_hidden_in_the_list(): void
    {
        // The visibility rule has to hold on this path too — the list is a second
        // way a withheld number could leak.
        $doctor = Doctor::factory()->create();
        Clinic::factory()->create([
            'doctor_id' => $doctor->id,
            'show_phone_to_patients' => false,
            'contact_phone' => '+963112345678',
        ]);

        $clinic = $this->getJson('/api/v1/doctors')->json('data.items.0.clinics.0');

        $this->assertArrayHasKey('phone_number', $clinic);
        $this->assertNull($clinic['phone_number']);
        $this->assertArrayNotHasKey('show_phone_to_patients', $clinic);
    }

    public function test_the_list_leaks_no_internal_booking_configuration(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create([
            'doctor_id' => $doctor->id,
            'standard_appointment_duration_minutes' => 20,
            'advance_booking_window_days' => 10,
            'allow_patient_time_selection' => true,
        ]);
        ScheduleTemplate::factory()->forClinic($clinic)->withCapacity(20, 12)->create();

        $payload = $this->getJson('/api/v1/doctors')->json('data.items.0.clinics.0');

        foreach ([
            'standard_appointment_duration_minutes',
            'advance_booking_window_days',
            'daily_booking_enabled',
            'daily_booking_opens_minutes_before',
            'daily_booking_closes_minutes_before',
            'allow_patient_time_selection',
            'show_phone_to_patients',
            'status',
        ] as $field) {
            $this->assertArrayNotHasKey($field, $payload, "[{$field}] must not be public.");
        }

        $this->assertArrayNotHasKey('max_patients', $payload['working_hours'][0]);
        $this->assertArrayNotHasKey('advance_booking_quota', $payload['working_hours'][0]);
    }

    public function test_a_governorate_filter_does_not_narrow_the_returned_clinics(): void
    {
        // The filter selects doctors, not clinics: a doctor always serialises
        // with their full active footprint.
        $damascus = GovernorateFactory::ensure('Damascus');
        $aleppo = GovernorateFactory::ensure('Aleppo');

        $doctor = Doctor::factory()->create();
        Clinic::factory()->create(['doctor_id' => $doctor->id, 'governorate_id' => $damascus->id]);
        Clinic::factory()->create(['doctor_id' => $doctor->id, 'governorate_id' => $aleppo->id]);

        $clinics = $this->getJson('/api/v1/doctors?governorate_id='.$damascus->id)
            ->assertOk()
            ->json('data.items.0.clinics');

        $this->assertCount(2, $clinics);
        $this->assertSame(
            ['Damascus', 'Aleppo'],
            array_map(fn ($c) => $c['address']['governorate']['code'], $clinics)
        );
    }

    public function test_only_active_clinics_are_embedded(): void
    {
        $doctor = Doctor::factory()->create();
        Clinic::factory()->create(['doctor_id' => $doctor->id, 'status' => 'active']);
        Clinic::factory()->create(['doctor_id' => $doctor->id, 'status' => 'inactive']);

        $item = $this->getJson('/api/v1/doctors')->json('data.items.0');

        $this->assertCount(1, $item['clinics']);
        $this->assertSame(1, $item['clinic_count']);
        $this->assertTrue($item['clinics'][0]['is_available']);
    }

    public function test_clinic_order_is_stable_across_identical_requests(): void
    {
        $doctor = Doctor::factory()->create();

        foreach (range(1, 4) as $ignored) {
            Clinic::factory()->create(['doctor_id' => $doctor->id]);
        }

        $first = array_column($this->getJson('/api/v1/doctors')->json('data.items.0.clinics'), 'clinic_id');
        $second = array_column($this->getJson('/api/v1/doctors')->json('data.items.0.clinics'), 'clinic_id');

        $this->assertSame($first, $second);
        $sorted = $first;
        sort($sorted);
        $this->assertSame($sorted, $first);
    }

    public function test_pagination_defaults_to_ten_and_caps_at_twenty_five(): void
    {
        foreach (range(1, 12) as $ignored) {
            $this->doctorWithClinic();
        }

        $response = $this->getJson('/api/v1/doctors')->assertOk();

        $this->assertCount(10, $response->json('data.items'));
        $this->assertSame(10, $response->json('data.pagination.per_page'));
        $this->assertTrue($response->json('data.pagination.has_more'));

        $this->getJson('/api/v1/doctors?per_page=26')->assertStatus(422);
        $this->getJson('/api/v1/doctors?per_page=25')->assertOk();
    }

    public function test_embedding_clinics_introduces_no_n_plus_one(): void
    {
        // The main risk of embedding: a per-row query. The query count must be
        // flat as the page grows, not proportional to doctors or clinics.
        //
        // The closure also asserts the nested data is actually present. Without
        // that, this test could pass vacuously: the resources guard every
        // relation with relationLoaded(), so a dropped eager-load degrades to an
        // empty array rather than lazy-loading — flat query count, no data.
        // Flat count AND full payload together is what proves the eager-loading
        // is doing its job.
        $governorate = GovernorateFactory::ensure('Damascus');

        $countQueriesFor = function (int $doctors, int $clinicsEach) use ($governorate): int {
            Doctor::query()->forceDelete();

            for ($d = 0; $d < $doctors; $d++) {
                $doctor = Doctor::factory()->create();

                for ($c = 0; $c < $clinicsEach; $c++) {
                    $clinic = Clinic::factory()->create([
                        'doctor_id' => $doctor->id,
                        'governorate_id' => $governorate->id,
                    ]);
                    ScheduleTemplate::factory()->forClinic($clinic)->create();
                }
            }

            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });

            $response = $this->getJson('/api/v1/doctors')->assertOk();

            $items = $response->json('data.items');
            $this->assertCount($doctors, $items);

            foreach ($items as $item) {
                $this->assertCount($clinicsEach, $item['clinics']);

                foreach ($item['clinics'] as $clinic) {
                    $this->assertNotEmpty($clinic['working_hours']);
                    $this->assertNotNull($clinic['address']['governorate']);
                }
            }

            return $queries;
        };

        $small = $countQueriesFor(1, 1);
        $large = $countQueriesFor(3, 2);

        $this->assertSame(
            $small,
            $large,
            "Query count grew from {$small} to {$large} as the page grew — the clinic, "
            .'governorate, or schedule-template relation is being lazy-loaded per row.'
        );
    }

    public function test_working_hours_are_ordered_sunday_first(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create(['doctor_id' => $doctor->id]);

        foreach (['tuesday', 'sunday', 'monday'] as $day) {
            ScheduleTemplate::factory()->forClinic($clinic)->onDay($day)->create();
        }

        $hours = $this->getJson('/api/v1/doctors/'.$doctor->id)
            ->assertOk()
            ->json('data.clinics.0.working_hours');

        $this->assertSame(['sunday', 'monday', 'tuesday'], array_column($hours, 'day_of_week'));
    }
}
