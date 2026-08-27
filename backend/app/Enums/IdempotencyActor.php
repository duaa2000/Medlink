<?php

namespace App\Enums;

use App\Models\ClinicStaff;
use App\Models\Patient;
use InvalidArgumentException;

/**
 * Scheduling Spec §17 — which kind of actor a stored key belongs to.
 *
 * A short, stable discriminator rather than the model's class name. Two reasons
 * that matters: the column is 20 characters because a discriminator is what it
 * was designed for, and a class name is internal structure — renaming or moving
 * a model would silently orphan every key stored under the old name, so retries
 * mid-deployment would double-book.
 *
 * The values match the auth guards, so a key's scope reads the same way as the
 * route that produced it.
 */
enum IdempotencyActor: string
{
    case Staff = 'staff';
    case Patient = 'patient';

    public static function fromUser(object $user): self
    {
        return match (true) {
            $user instanceof ClinicStaff => self::Staff,
            $user instanceof Patient => self::Patient,
            default => throw new InvalidArgumentException(
                'Idempotency has no actor type for '.$user::class.'. Spec §17 scopes a key to an '
                .'actor, so an unrecognised one must not silently share a key space.'
            ),
        };
    }
}
