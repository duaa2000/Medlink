<?php

namespace App\Enums;

/**
 * What it takes to bring a session that is not running to the running state.
 *
 * "Examine now" in a session that has not started, or whose intake is paused,
 * needs the employee to confirm exactly this first. The value is the contract
 * the clients read (`required_action`), so it is an enum rather than a string
 * each side spells for itself.
 */
enum SessionActivation: string
{
    /** The doctor has not been confirmed as present yet (Scheduling Spec §7.6). */
    case Start = 'start';

    /** Intake was paused (Scheduling Spec §14.2). */
    case Resume = 'resume';
}
