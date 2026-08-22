<?php

namespace Tests\Feature\Api\V1;

use App\Enums\ApiErrorCode;
use App\Exceptions\Booking\SessionNotActiveException;
use App\Exceptions\Scheduling\SchedulingRuleNotSpecifiedException;
use App\Http\Responses\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Locks the /api/v1 response envelope and the exception renderer.
 *
 * Routes are registered here rather than in routes/api.php: this phase adds no
 * real endpoints, and the envelope contract is worth testing independently of
 * any particular resource. No database is touched, so this suite runs without
 * the compose stack.
 */
class ApiEnvelopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->prefix('api/v1')->group(function () {
            Route::get('/_test/success', fn () => ApiResponse::success(['id' => 1], 'ok'));
            Route::get('/_test/created', fn () => ApiResponse::created(['id' => 2], 'created'));
            Route::get('/_test/collection', fn () => ApiResponse::collection([['id' => 1], ['id' => 2]]));
            Route::get('/_test/null-data', fn () => ApiResponse::success());

            Route::post('/_test/validate', fn (Request $request) => $request->validate([
                'phone' => 'required|string',
                'code' => 'required|string|size:6',
            ]));

            Route::get('/_test/not-found', fn () => throw new NotFoundHttpException);
            Route::get('/_test/forbidden', fn () => throw new AuthorizationException);
            Route::get('/_test/unauthenticated', fn () => throw new AuthenticationException);
            Route::get('/_test/boom', fn () => throw new RuntimeException('internal detail that must not leak'));

            Route::get('/_test/domain-rule', fn () => throw SessionNotActiveException::forStatus('completed', 'resume'));

            Route::get('/_test/scheduling-gap', fn () => throw new SchedulingRuleNotSpecifiedException(
                rule: 'queue_number_assignment',
                policyReference: 'Booking Policy §11 / §20',
                requiredDecision: 'Approve the Scheduling Algorithm specification',
            ));

            Route::get('/_test/throttled', fn () => ApiResponse::success())->middleware('throttle:1,1');
        });
    }

    public function test_success_response_has_exactly_the_four_envelope_keys(): void
    {
        $response = $this->getJson('/api/v1/_test/success');

        $response->assertOk()
            ->assertExactJson([
                'success' => true,
                'message' => 'ok',
                'data' => ['id' => 1],
                'errors' => null,
            ]);

        $this->assertSame(
            ['success', 'message', 'data', 'errors'],
            array_keys($response->json()),
            'Envelope key set and order must be stable for typed clients.'
        );
    }

    public function test_created_returns_201(): void
    {
        $this->getJson('/api/v1/_test/created')
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', 2);
    }

    public function test_collection_is_wrapped_in_items(): void
    {
        $this->getJson('/api/v1/_test/collection')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', 1)
            ->assertJsonCount(2, 'data.items');
    }

    public function test_data_and_errors_keys_are_present_even_when_null(): void
    {
        $response = $this->getJson('/api/v1/_test/null-data');

        $response->assertOk();
        $this->assertArrayHasKey('data', $response->json());
        $this->assertArrayHasKey('errors', $response->json());
        $this->assertNull($response->json('data'));
        $this->assertNull($response->json('errors'));
    }

    public function test_validation_failure_is_enveloped_with_field_keyed_details(): void
    {
        $response = $this->postJson('/api/v1/_test/validate', ['code' => '123']);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code', ApiErrorCode::VALIDATION_FAILED->value)
            ->assertJsonPath('data', null);

        $this->assertArrayHasKey('phone', $response->json('errors.details'));
        $this->assertArrayHasKey('code', $response->json('errors.details'));
    }

    public function test_not_found_is_enveloped_and_leaks_no_internal_detail(): void
    {
        $response = $this->getJson('/api/v1/_test/not-found');

        $response->assertNotFound()
            ->assertJsonPath('errors.code', ApiErrorCode::NOT_FOUND->value);

        $this->assertStringNotContainsString('App\\', $response->getContent());
    }

    public function test_unmatched_v1_route_is_enveloped(): void
    {
        // Route-model-binding and unmatched-URL 404s are thrown before route
        // middleware runs, which is why the renderer keys off the URL prefix.
        $this->getJson('/api/v1/_test/does-not-exist')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.code', ApiErrorCode::NOT_FOUND->value);
    }

    public function test_authorization_and_authentication_failures_map_to_403_and_401(): void
    {
        $this->getJson('/api/v1/_test/forbidden')
            ->assertForbidden()
            ->assertJsonPath('errors.code', ApiErrorCode::FORBIDDEN->value);

        $this->getJson('/api/v1/_test/unauthenticated')
            ->assertUnauthorized()
            ->assertJsonPath('errors.code', ApiErrorCode::UNAUTHENTICATED->value);
    }

    public function test_domain_rule_exception_carries_its_own_code_status_and_details(): void
    {
        $this->getJson('/api/v1/_test/domain-rule')
            ->assertStatus(409)
            ->assertJsonPath('errors.code', ApiErrorCode::SESSION_NOT_ACTIVE->value)
            ->assertJsonPath('errors.details.current_status', 'completed')
            ->assertJsonPath('errors.details.attempted_action', 'resume');
    }

    public function test_scheduling_gap_renders_as_501_naming_the_missing_rule(): void
    {
        $this->getJson('/api/v1/_test/scheduling-gap')
            ->assertStatus(501)
            ->assertJsonPath('errors.code', ApiErrorCode::SCHEDULING_RULE_NOT_SPECIFIED->value)
            ->assertJsonPath('errors.details.rule', 'queue_number_assignment')
            ->assertJsonPath('errors.details.policy_reference', 'Booking Policy §11 / §20')
            ->assertJsonPath('errors.details.required_decision', 'Approve the Scheduling Algorithm specification');
    }

    public function test_server_error_leaks_nothing_when_debug_is_off(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/api/v1/_test/boom');

        $response->assertStatus(500)
            ->assertJsonPath('errors.code', ApiErrorCode::SERVER_ERROR->value)
            ->assertJsonPath('message', 'Server error.');

        $content = $response->getContent();
        $this->assertStringNotContainsString('internal detail that must not leak', $content);
        $this->assertStringNotContainsString('RuntimeException', $content);
        $this->assertStringNotContainsString('VisitFactory.php', $content);
        $this->assertSame([], (array) $response->json('errors.details'));
    }

    public function test_server_error_includes_debug_detail_when_debug_is_on(): void
    {
        config(['app.debug' => true]);

        $this->getJson('/api/v1/_test/boom')
            ->assertStatus(500)
            ->assertJsonPath('errors.details.debug_message', 'internal detail that must not leak');
    }

    public function test_throttled_request_is_enveloped_and_keeps_retry_after(): void
    {
        $this->getJson('/api/v1/_test/throttled')->assertOk();

        $response = $this->getJson('/api/v1/_test/throttled');

        $response->assertStatus(429)
            ->assertJsonPath('errors.code', ApiErrorCode::RATE_LIMITED->value);

        $this->assertNotNull(
            $response->headers->get('Retry-After'),
            'Clients back off using Retry-After; the renderer must preserve it.'
        );
    }

    public function test_empty_details_serialises_as_an_object_not_an_array(): void
    {
        config(['app.debug' => false]);

        $raw = $this->getJson('/api/v1/_test/boom')->getContent();

        // `[]` would break a client that types details as a map.
        $this->assertStringContainsString('"details":{}', $raw);
    }

    public function test_legacy_endpoints_are_not_enveloped(): void
    {
        // The backward-compatibility guarantee: /api/* outside v1 keeps stock
        // Laravel error payloads. Existing Flutter code reads `message` directly.
        $response = $this->getJson('/api/user');

        $response->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->assertArrayNotHasKey('success', $response->json());
        $this->assertArrayNotHasKey('errors', $response->json());
    }
}
