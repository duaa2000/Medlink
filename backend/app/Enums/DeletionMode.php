<?php

namespace App\Enums;

/**
 * How an admin deletion is applied.
 *
 * `Soft` keeps every row and only stamps `deleted_at`, which is also what frees
 * the unique slots the generated `is_active` columns guard (phone, session time,
 * queue number). `Permanent` physically removes the rows. The admin chooses
 * between them in the delete modal; the value is allow-listed on the server, so
 * the choice cannot be forged by editing the request.
 */
enum DeletionMode: string
{
    case Soft = 'soft';
    case Permanent = 'permanent';

    public function isPermanent(): bool
    {
        return $this === self::Permanent;
    }

    public function label(): string
    {
        return match ($this) {
            self::Soft => 'Delete (recoverable)',
            self::Permanent => 'Delete permanently',
        };
    }
}
