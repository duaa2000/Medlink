<?php

namespace App\Exceptions;

use App\Enums\ApiErrorCode;
use App\Http\Responses\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Renders any exception thrown under /api/v1/* into the standard error envelope.
 *
 * Scoped to the versioned prefix on purpose (see bootstrap/app.php): the eight
 * pre-existing auth endpoints must keep their stock Laravel error payloads
 * byte-identical, and existing Flutter code depends on that.
 */
final class ApiExceptionRenderer
{
    public function render(Throwable $e, Request $request): JsonResponse
    {
        $response = match (true) {
            // Checked first: a domain rule carries its own code, status, and details.
            $e instanceof DomainRuleException => ApiResponse::error(
                $e->errorCode(),
                $e->getMessage(),
                $e->details(),
            ),

            $e instanceof ValidationException => ApiResponse::error(
                ApiErrorCode::VALIDATION_FAILED,
                $e->getMessage(),
                $e->errors(),
            ),

            $e instanceof AuthenticationException => ApiResponse::error(
                ApiErrorCode::UNAUTHENTICATED,
                'Unauthenticated.',
            ),

            $e instanceof AuthorizationException,
            $e instanceof AccessDeniedHttpException => ApiResponse::error(
                ApiErrorCode::FORBIDDEN,
                'This action is unauthorized.',
            ),

            // Generic message on purpose: ModelNotFoundException's own message
            // names the Eloquent class, which is internal structure.
            $e instanceof ModelNotFoundException,
            $e instanceof NotFoundHttpException => ApiResponse::error(
                ApiErrorCode::NOT_FOUND,
                'Resource not found.',
            ),

            $e instanceof MethodNotAllowedHttpException => ApiResponse::error(
                ApiErrorCode::METHOD_NOT_ALLOWED,
                'Method not allowed.',
            ),

            $e instanceof ThrottleRequestsException => ApiResponse::error(
                ApiErrorCode::RATE_LIMITED,
                'Too many requests.',
            ),

            $e instanceof HttpExceptionInterface => $this->fromHttpStatus($e),

            default => $this->serverError($e),
        };

        // Preserve transport headers the exception carries — Retry-After on a 429
        // is the one clients actually act on.
        if ($e instanceof HttpExceptionInterface) {
            foreach ($e->getHeaders() as $name => $value) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    /**
     * Anything else implementing HttpExceptionInterface: honour its status rather
     * than flattening a deliberate 4xx into a 500.
     */
    private function fromHttpStatus(HttpExceptionInterface $e): JsonResponse
    {
        $status = $e->getStatusCode();

        $code = match (true) {
            $status === 401 => ApiErrorCode::UNAUTHENTICATED,
            $status === 403 => ApiErrorCode::FORBIDDEN,
            $status === 404 => ApiErrorCode::NOT_FOUND,
            $status === 405 => ApiErrorCode::METHOD_NOT_ALLOWED,
            $status === 429 => ApiErrorCode::RATE_LIMITED,
            $status >= 500 => ApiErrorCode::SERVER_ERROR,
            default => ApiErrorCode::CONFLICT,
        };

        return ApiResponse::error($code, 'Request could not be completed.', [], $status);
    }

    private function serverError(Throwable $e): JsonResponse
    {
        // Never leak exception class, message, file, or line outside local debug.
        $details = config('app.debug')
            ? [
                'exception' => $e::class,
                'debug_message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]
            : [];

        return ApiResponse::error(ApiErrorCode::SERVER_ERROR, 'Server error.', $details);
    }
}
