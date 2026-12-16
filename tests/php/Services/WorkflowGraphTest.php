<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Services;

use SilverStripe\Dev\SapphireTest;
use Symbiote\AdvancedWorkflow\Actions\CancelWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\SimpleApprovalWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowStepType;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;
use Symbiote\AdvancedWorkflow\Services\WorkflowGraph;

/**
 * @phpcs:disable SlevomatCodingStandard.TypeHints.PropertyTypeHint
 */
class WorkflowGraphTest extends SapphireTest
{
    protected $usesDatabase = false;

    private const REVIEW = 1;

    private const DONE = 2;

    private const CANCEL = 3;

    private const NOTIFY = 4;

    private const ESCALATED = 5;

    public function testTransitionToACancelStepRejects(): void
    {
        $graph = $this->reviewGraph([
            $this->transition(10, WorkflowGraphTest::DONE),
            $this->transition(11, WorkflowGraphTest::CANCEL),
        ]);

        $this->assertSame(WorkflowTransitionDecision::Reject, $graph->decisionFor($graph->getTransition(11)));
        $this->assertSame(WorkflowTransitionDecision::Approve, $graph->decisionFor($graph->getTransition(10)));
    }

    public function testTransitionThatNotifiesBeforeCancellingRejects(): void
    {
        $graph = $this->reviewGraph(
            [$this->transition(10, WorkflowGraphTest::DONE), $this->transition(11, WorkflowGraphTest::NOTIFY)],
            [$this->transition(12, WorkflowGraphTest::CANCEL, WorkflowGraphTest::NOTIFY)]
        );

        $this->assertSame(WorkflowTransitionDecision::Reject, $graph->decisionFor($graph->getTransition(11)));
    }

    public function testASecondForwardRouteIsNeitherApprovalNorRejection(): void
    {
        $graph = $this->reviewGraph([
            $this->transition(10, WorkflowGraphTest::DONE),
            $this->transition(11, WorkflowGraphTest::CANCEL),
            $this->transition(12, WorkflowGraphTest::ESCALATED),
        ]);

        $this->assertSame(WorkflowTransitionDecision::Neither, $graph->decisionFor($graph->getTransition(10)));
        $this->assertSame(WorkflowTransitionDecision::Neither, $graph->decisionFor($graph->getTransition(12)));
        $this->assertSame(WorkflowTransitionDecision::Reject, $graph->decisionFor($graph->getTransition(11)));
    }

    public function testExplicitDecisionIsUsedAsIs(): void
    {
        $graph = $this->reviewGraph([
            $this->transition(10, WorkflowGraphTest::DONE),
            $this->transition(11, WorkflowGraphTest::CANCEL),
            $this->transition(
                12,
                WorkflowGraphTest::ESCALATED,
                WorkflowGraphTest::REVIEW,
                WorkflowTransitionDecision::Approve
            ),
        ]);

        $this->assertSame(WorkflowTransitionDecision::Approve, $graph->decisionFor($graph->getTransition(12)));
        $this->assertSame(WorkflowTransitionDecision::Neither, $graph->decisionFor($graph->getTransition(10)));
    }

    public function testTitlesDoNotDecide(): void
    {
        $graph = $this->reviewGraph([
            $this->transition(10, WorkflowGraphTest::DONE, WorkflowGraphTest::REVIEW, null, 'Approve changes'),
            $this->transition(11, WorkflowGraphTest::CANCEL, WorkflowGraphTest::REVIEW, null, 'Go back'),
        ]);

        $this->assertSame(WorkflowTransitionDecision::Approve, $graph->decisionFor($graph->getTransition(10)));
    }

    public function testOnlyStepsWithAChoiceAreDecisionPoints(): void
    {
        $graph = $this->reviewGraph(
            [$this->transition(10, WorkflowGraphTest::DONE), $this->transition(11, WorkflowGraphTest::CANCEL)],
            [$this->transition(12, WorkflowGraphTest::REVIEW, WorkflowGraphTest::NOTIFY)]
        );

        $this->assertTrue($graph->isDecisionPoint(WorkflowGraphTest::REVIEW));
        $this->assertFalse($graph->isDecisionPoint(WorkflowGraphTest::NOTIFY));
        $this->assertSame(WorkflowTransitionDecision::Neither, $graph->decisionFor($graph->getTransition(12)));
        $this->assertSame(WorkflowStepType::Cancel, $graph->getStepType(WorkflowGraphTest::CANCEL));
    }

    public function testTransitionsOfOtherDefinitionsAreIgnored(): void
    {
        $graph = $this->reviewGraph([$this->transition(10, WorkflowGraphTest::DONE, 999)]);

        $this->assertNull($graph->getTransition(10));
    }

    /**
     * @param array<int, WorkflowTransition> $reviewTransitions
     * @param array<int, WorkflowTransition> $otherTransitions
     */
    private function reviewGraph(array $reviewTransitions, array $otherTransitions = []): WorkflowGraph
    {
        $actions = [
            SimpleApprovalWorkflowAction::create(['ID' => WorkflowGraphTest::REVIEW, 'Title' => 'Review']),
            WorkflowAction::create(['ID' => WorkflowGraphTest::DONE, 'Title' => 'Done']),
            CancelWorkflowAction::create(['ID' => WorkflowGraphTest::CANCEL, 'Title' => 'Rejected']),
            NotifyUsersWorkflowAction::create(['ID' => WorkflowGraphTest::NOTIFY, 'Title' => 'Notify']),
            NotifyUsersWorkflowAction::create(['ID' => WorkflowGraphTest::ESCALATED, 'Title' => 'Escalated']),
        ];

        return new WorkflowGraph($actions, array_merge($reviewTransitions, $otherTransitions));
    }

    private function transition(
        int $id,
        int $to,
        int $from = WorkflowGraphTest::REVIEW,
        ?WorkflowTransitionDecision $decision = null,
        string $title = 'Transition'
    ): WorkflowTransition {
        return WorkflowTransition::create([
            'ID' => $id,
            'Title' => $title,
            'ActionID' => $from,
            'NextActionID' => $to,
            'Decision' => ($decision ?? WorkflowTransitionDecision::Automatic)->value,
        ]);
    }
}
