<?php

namespace App\Exceptions\Realtime;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * The SSE stream ticket in the query string is missing, unknown, expired, or
 * was already used (PATIENT_SSE_DOCS.md / STAFF_SSE_DOCS.md §5.2).
 *
 * One code and one message for all four cases: the client's only correct
 * response is to mint a new ticket, never to branch on which case it was.
 */
final class InvalidTicketException extends DomainRuleException
{
    public static function make(): self
    {
        return new self('تذكرة الاتصال غير صالحة أو منتهية الصلاحية أو تم استخدامها من قبل.');
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::INVALID_TICKET;
    }
}
