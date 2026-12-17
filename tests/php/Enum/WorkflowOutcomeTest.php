<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Enum;

use SilverStripe\Dev\SapphireTest;
use Symbiote\AdvancedWorkflow\Enum\WorkflowOutcome;

class WorkflowOutcomeTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testStoredValuesRoundTrip(): void
    {
        foreach (WorkflowOutcome::cases() as $outcome) {
            $this->assertSame($outcome, WorkflowOutcome::fromStored((string)$outcome->value));
        }
    }

    public function testMissingOrUnknownValuesArePending(): void
    {
        $this->assertSame(WorkflowOutcome::Pending, WorkflowOutcome::fromStored(null));
        $this->assertSame(WorkflowOutcome::Pending, WorkflowOutcome::fromStored(99));
    }
}
