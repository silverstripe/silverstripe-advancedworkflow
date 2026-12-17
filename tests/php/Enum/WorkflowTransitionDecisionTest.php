<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Enum;

use SilverStripe\Dev\SapphireTest;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;

class WorkflowTransitionDecisionTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testExplicitDecisionsRoundTripThroughTheBuilder(): void
    {
        foreach ([
            WorkflowTransitionDecision::Approve,
            WorkflowTransitionDecision::Reject,
            WorkflowTransitionDecision::Neither,
        ] as $decision) {
            $this->assertSame($decision, WorkflowTransitionDecision::fromClientValue($decision->clientValue()));
        }
    }

    public function testBuilderCannotSendAutomaticOrUnknownValues(): void
    {
        $this->assertNull(WorkflowTransitionDecision::fromClientValue('auto'));
        $this->assertNull(WorkflowTransitionDecision::fromClientValue(1));
        $this->assertNull(WorkflowTransitionDecision::fromClientValue(null));
    }

    public function testMissingStoredValueIsAutomatic(): void
    {
        $this->assertSame(WorkflowTransitionDecision::Automatic, WorkflowTransitionDecision::fromStored(null));
        $this->assertSame(WorkflowTransitionDecision::Reject, WorkflowTransitionDecision::fromStored('2'));
    }

    public function testEveryDecisionIsOfferedOnTheTransitionForm(): void
    {
        $this->assertSame([0, 1, 2, 3], array_keys(WorkflowTransitionDecision::options()));
    }
}
