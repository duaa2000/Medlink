<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Specialization;
use App\Models\User;
use App\Services\Deletion\SpecializationDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SpecializationDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function service(): SpecializationDeletionService
    {
        return app(SpecializationDeletionService::class);
    }

    public function test_its_doctors_are_kept_and_lose_the_specialization(): void
    {
        $specialization = Specialization::factory()->create();
        $other = Specialization::factory()->create();
        $doctor = Doctor::factory()->create(['specialization_id' => $specialization->id]);
        $trashedDoctor = Doctor::factory()->create(['specialization_id' => $specialization->id]);
        $trashedDoctor->delete();
        $unrelated = Doctor::factory()->create(['specialization_id' => $other->id]);

        $this->service()->delete($specialization, DeletionMode::Soft, User::factory()->create());

        $this->assertSoftDeleted($specialization);
        $this->assertNull($doctor->fresh()->specialization_id);
        $this->assertNull(Doctor::withTrashed()->find($trashedDoctor->id)->specialization_id);
        $this->assertSame($other->id, $unrelated->fresh()->specialization_id);
        $this->assertNotNull($doctor->fresh());
    }

    public function test_permanent_deletion_removes_the_row_and_still_keeps_the_doctors(): void
    {
        $specialization = Specialization::factory()->create();
        $doctor = Doctor::factory()->create(['specialization_id' => $specialization->id]);

        $this->service()->delete($specialization, DeletionMode::Permanent, User::factory()->create());

        $this->assertDatabaseMissing('specializations', ['id' => $specialization->id]);
        $this->assertNull($doctor->fresh()->specialization_id);
    }

    public function test_a_second_call_is_a_no_op_and_keeps_the_first_timestamp(): void
    {
        $specialization = Specialization::factory()->create();
        $admin = User::factory()->create();

        $this->service()->delete($specialization, DeletionMode::Soft, $admin);
        $firstStamp = Specialization::withTrashed()->find($specialization->id)->deleted_at;

        $this->travel(10)->minutes();
        $this->service()->delete($specialization, DeletionMode::Soft, $admin);

        $this->assertTrue($firstStamp->equalTo(Specialization::withTrashed()->find($specialization->id)->deleted_at));
    }

    public function test_it_disappears_from_the_public_list_and_a_detached_doctor_still_renders(): void
    {
        $specialization = Specialization::factory()->create(['name' => 'أطفال']);
        $doctor = Doctor::factory()->create(['specialization_id' => $specialization->id]);
        Clinic::factory()->create(['doctor_id' => $doctor->id]);

        $this->service()->delete($specialization, DeletionMode::Soft, User::factory()->create());

        $this->getJson('/api/v1/specializations')
            ->assertOk()
            ->assertJsonMissing(['name' => 'أطفال']);

        $this->getJson('/api/v1/doctors/'.$doctor->id)->assertOk();
    }

    public function test_the_impact_counts_only_live_doctors(): void
    {
        $specialization = Specialization::factory()->create();
        Doctor::factory()->count(2)->create(['specialization_id' => $specialization->id]);
        Doctor::factory()->create(['specialization_id' => $specialization->id])->delete();

        $impact = $this->service()->impactOf($specialization);

        $this->assertSame(['Doctors who will have no specialization' => 2], $impact->counts);
    }

    public function test_a_log_line_is_written_with_ids_and_counts_only(): void
    {
        Log::spy();
        $specialization = Specialization::factory()->create(['name' => 'اسم سري']);
        Doctor::factory()->create(['specialization_id' => $specialization->id]);
        $admin = User::factory()->create();

        $this->service()->delete($specialization, DeletionMode::Soft, $admin);

        Log::shouldHaveReceived('info')->once()->withArgs(function (string $message, array $context) use ($specialization, $admin): bool {
            return $message === 'admin.deletion'
                && $context === [
                    'entity' => 'specialization',
                    'id' => $specialization->id,
                    'mode' => 'soft',
                    'actor_id' => $admin->id,
                    'counts' => ['doctors_detached' => 1],
                ];
        });
    }
}
