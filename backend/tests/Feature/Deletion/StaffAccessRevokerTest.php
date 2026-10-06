<?php

namespace Tests\Feature\Deletion;

use App\Enums\DeletionMode;
use App\Models\ClinicStaff;
use App\Models\DeviceToken;
use App\Models\RefreshToken;
use App\Services\Deletion\StaffAccessRevoker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class StaffAccessRevokerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Mirrors what ApiTokenService::issueFor() writes: a Sanctum token under the
     * morph alias and a refresh token under the class name.
     */
    private function signedIn(ClinicStaff $staff): void
    {
        $token = $staff->createToken('api-access');

        RefreshToken::query()->create([
            'tokenable_type' => ClinicStaff::class,
            'tokenable_id' => $staff->id,
            'token_hash' => hash('sha256', 'refresh-'.$staff->id),
            'last_access_token_id' => $token->accessToken->id,
            'expires_at' => now()->addDays(30),
        ]);

        DeviceToken::factory()->ownedBy($staff)->create();
    }

    public function test_sanctum_tokens_are_stored_under_the_alias_and_refresh_tokens_under_the_class_name(): void
    {
        $staff = ClinicStaff::factory()->create();
        $this->signedIn($staff);

        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_type' => 'clinic_staff', 'tokenable_id' => $staff->id]);
        $this->assertDatabaseHas('refresh_tokens', ['tokenable_type' => ClinicStaff::class, 'tokenable_id' => $staff->id]);
        $this->assertDatabaseHas('device_tokens', ['owner_type' => 'clinic_staff', 'owner_id' => $staff->id]);
    }

    public function test_a_recoverable_revocation_signs_the_member_out_everywhere_and_keeps_the_refresh_record(): void
    {
        $staff = ClinicStaff::factory()->create();
        $bystander = ClinicStaff::factory()->create();
        $this->signedIn($staff);
        $this->signedIn($bystander);

        app(StaffAccessRevoker::class)->revokeAllFor([$staff->id], DeletionMode::Soft);

        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', $staff->id)->count());
        $this->assertSame(0, DeviceToken::query()->where('owner_id', $staff->id)->count());
        $this->assertNotNull(RefreshToken::query()->where('tokenable_id', $staff->id)->value('revoked_at'));

        $this->assertSame(1, PersonalAccessToken::query()->where('tokenable_id', $bystander->id)->count());
        $this->assertSame(1, DeviceToken::query()->where('owner_id', $bystander->id)->count());
        $this->assertNull(RefreshToken::query()->where('tokenable_id', $bystander->id)->value('revoked_at'));
    }

    public function test_a_permanent_revocation_also_erases_the_refresh_records(): void
    {
        $staff = ClinicStaff::factory()->create();
        $this->signedIn($staff);

        app(StaffAccessRevoker::class)->revokeAllFor([$staff->id], DeletionMode::Permanent);

        $this->assertSame(0, RefreshToken::query()->where('tokenable_id', $staff->id)->count());
        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', $staff->id)->count());
    }

    public function test_either_spelling_of_the_owner_is_matched(): void
    {
        $staff = ClinicStaff::factory()->create();

        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => ClinicStaff::class,
            'tokenable_id' => $staff->id,
            'name' => 'legacy',
            'token' => hash('sha256', 'legacy'),
            'abilities' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(StaffAccessRevoker::class)->revokeAllFor([$staff->id], DeletionMode::Soft);

        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', $staff->id)->count());
    }

    public function test_an_empty_list_touches_nothing(): void
    {
        $staff = ClinicStaff::factory()->create();
        $this->signedIn($staff);

        app(StaffAccessRevoker::class)->revokeAllFor([], DeletionMode::Permanent);

        $this->assertSame(1, PersonalAccessToken::query()->where('tokenable_id', $staff->id)->count());
    }
}
