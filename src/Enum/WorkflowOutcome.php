<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Enum;

/**
 * How a finished workflow ended, stored on WorkflowInstance.Outcome.
 *
 * Running instances are Pending. A workflow that completes without anyone
 * approving or rejecting the content (for example one that only notifies
 * people) is Undecided, which never counts as an approval.
 */
enum WorkflowOutcome: int
{
    case Pending = 0;
    case Approved = 1;
    case Rejected = 2;
    case Undecided = 3;

    public static function fromStored(mixed $value): WorkflowOutcome
    {
        return WorkflowOutcome::tryFrom((int)$value) ?? WorkflowOutcome::Pending;
    }
}
