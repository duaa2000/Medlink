<?php

namespace App\Exceptions\Scheduling;

use App\Enums\ApiErrorCode;
use App\Exceptions\DomainRuleException;

/**
 * The operation depends on a scheduling rule that has not been specified yet.
 *
 * MedLink_Booking_Policy.docx v1.1 §20: "No development of any endpoint that uses
 * this logic may begin before the separate Scheduling Algorithm document is
 * approved." That document does not exist, so any code path that would have to
 * invent the rule throws this instead of guessing.
 *
 * Two rules about this exception:
 *
 *  - It must NEVER be caught and defaulted. Swallowing it and substituting a
 *    plausible value is exactly the failure mode §20 exists to prevent.
 *  - It renders as 501, never 500. A 500 reads as a bug; this is a known,
 *    documented gap with a named owner and a required decision.
 */
final class SchedulingRuleNotSpecifiedException extends DomainRuleException
{
    public function __construct(
        private readonly string $rule,
        private readonly string $policyReference,
        private readonly string $requiredDecision,
    ) {
        parent::__construct(
            'This operation depends on a scheduling rule that has not been specified yet.',
            [
                'rule' => $rule,
                'policy_reference' => $policyReference,
                'required_decision' => $requiredDecision,
            ],
        );
    }

    public function rule(): string
    {
        return $this->rule;
    }

    public function policyReference(): string
    {
        return $this->policyReference;
    }

    public function requiredDecision(): string
    {
        return $this->requiredDecision;
    }

    public function errorCode(): ApiErrorCode
    {
        return ApiErrorCode::SCHEDULING_RULE_NOT_SPECIFIED;
    }
}
