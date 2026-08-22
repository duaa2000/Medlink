<?php

namespace App\Http\Responses;

use App\Enums\ApiErrorCode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use stdClass;

/**
 * Builds the standard /api/v1 response envelope.
 *
 * Every response carries exactly four top-level keys — success, message, data,
 * errors — all always present. Stable key sets matter more than compact ones
 * here: the Flutter client models these as typed classes, and a key that appears
 * and disappears turns into a parse failure in the field.
 *
 * Deliberately a static class rather than a trait or a base-controller method.
 * The legacy auth controllers extend the same base Controller and must keep their
 * flat payloads byte-identical; keeping the envelope out of the inheritance chain
 * makes it impossible to envelope one of them by accident.
 */
final class ApiResponse
{
    public static function success(mixed $data = null, ?string $message = null, int $status = 200): JsonResponse
    {
        return self::envelope(true, $message, $data, null, $status);
    }

    public static function created(mixed $data = null, ?string $message = null): JsonResponse
    {
        return self::success($data, $message, 201);
    }

    /**
     * A non-paginated list. Wrapped in `items` so a list response and a paginated
     * response have the same shape and one client parser handles both.
     */
    public static function collection(mixed $items, ?string $message = null): JsonResponse
    {
        return self::success(['items' => $items], $message);
    }

    /**
     * @param  class-string  $resourceClass  API Resource applied to each item.
     */
    public static function paginated(
        LengthAwarePaginator $paginator,
        string $resourceClass,
        ?string $message = null,
    ): JsonResponse {
        return self::success([
            'items' => $resourceClass::collection(collect($paginator->items())),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ], $message);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function error(
        ApiErrorCode $code,
        string $message,
        array $details = [],
        ?int $status = null,
    ): JsonResponse {
        return self::envelope(
            false,
            $message,
            null,
            [
                'code' => $code->value,
                // Cast to an object so `details` is always a JSON object, never
                // an empty array — PHP would encode [] as `[]` and break a client
                // that types this field as a map.
                'details' => $details === [] ? new stdClass : $details,
            ],
            $status ?? $code->httpStatus(),
        );
    }

    /**
     * @param  array<string, mixed>|null  $errors
     */
    private static function envelope(
        bool $success,
        ?string $message,
        mixed $data,
        ?array $errors,
        int $status,
    ): JsonResponse {
        return response()->json([
            'success' => $success,
            'message' => $message,
            'data' => $data,
            'errors' => $errors,
        ], $status);
    }
}
