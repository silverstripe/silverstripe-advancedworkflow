<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Services;

use SilverStripe\Core\Injector\Injectable;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowOutcome;
use Symbiote\AdvancedWorkflow\Enum\WorkflowStepType;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;

/**
 * Reads what was decided while a workflow ran: which transition each step left
 * through, what that meant for the content, and how the workflow ended.
 *
 * Only transitions taken out of a decision point count (see WorkflowGraph),
 * because the engine follows a step's only transition by itself. A workflow is
 * Approved only when its last decision approved the content and nothing
 * cancelled it afterwards: approval needs positive evidence.
 */
class WorkflowDecisionService
{
    use Injectable;

    /**
     * Decisions made in a workflow, keyed by the ID of the action instance
     * (step run) that was left. Steps the engine left by itself are omitted.
     *
     * @return array<int, array{actionId: int, decision: WorkflowTransitionDecision}>
     */
    public function getDecisions(WorkflowInstance $instance, ?WorkflowGraph $graph = null): array
    {
        $graph ??= $this->graphFor($instance);

        if (!$graph instanceof WorkflowGraph) {
            return [];
        }

        return $this->decisionsFor($this->getRuns($instance), $graph);
    }

    /**
     * @param array<int, WorkflowActionInstance> $runs
     * @return array<int, array{actionId: int, decision: WorkflowTransitionDecision}>
     */
    private function decisionsFor(array $runs, WorkflowGraph $graph): array
    {
        $decisions = [];

        $runsById = [];
        foreach ($runs as $run) {
            $runsById[(int)$run->ID] = $run;
        }

        foreach ($this->getTakenTransitions($runs, $graph) as $runId => $step) {
            if ($graph->isDecisionPoint($step['actionId']) && $this->wasChosen($runsById[$runId])) {
                $decisions[$runId] = [
                    'actionId' => $step['actionId'],
                    'decision' => $graph->decisionFor($step['transition']),
                ];
            }
        }

        return $decisions;
    }

    /**
     * A step run the engine left by itself, through its only valid transition,
     * records that, so every other transition was chosen by a person.
     */
    private function wasChosen(WorkflowActionInstance $run): bool
    {
        return !$run->FollowedAutomatically;
    }

    /**
     * @param WorkflowGraph|null $graph The instance's definition as a graph,
     *     when the caller already has it.
     */
    public function getOutcome(WorkflowInstance $instance, ?WorkflowGraph $graph = null): WorkflowOutcome
    {
        $graph ??= $this->graphFor($instance);

        if (!$graph instanceof WorkflowGraph) {
            return WorkflowOutcome::Undecided;
        }

        $runs = $this->getRuns($instance);
        $decisions = $this->decisionsFor($runs, $graph);
        $lastDecision = null;
        $cancelledAfterDecision = false;
        $unpublishedAfterDecision = false;

        foreach ($runs as $run) {
            $stepType = $graph->getStepType((int)$run->BaseActionID);
            $cancelledAfterDecision = $cancelledAfterDecision || $stepType === WorkflowStepType::Cancel;
            $unpublishedAfterDecision = $unpublishedAfterDecision || $stepType === WorkflowStepType::Unpublish;

            $decision = $decisions[(int)$run->ID]['decision'] ?? null;

            if ($decision !== null) {
                $lastDecision = $decision;
                $cancelledAfterDecision = false;
                $unpublishedAfterDecision = false;
            }
        }

        if ($cancelledAfterDecision || $lastDecision === WorkflowTransitionDecision::Reject) {
            return WorkflowOutcome::Rejected;
        }

        // Approving a request to take content down is not approval to publish it.
        return $lastDecision === WorkflowTransitionDecision::Approve && !$unpublishedAfterDecision
            ? WorkflowOutcome::Approved
            : WorkflowOutcome::Undecided;
    }

    public function graphFor(WorkflowInstance $instance): ?WorkflowGraph
    {
        $definition = $instance->Definition();

        return $definition instanceof WorkflowDefinition && $definition->exists()
            ? WorkflowGraph::fromDefinition($definition)
            : null;
    }

    /**
     * The transition each finished step run left through. Runs recorded
     * before transitions were stored on them fall back to the transition that
     * leads to the step that ran next.
     *
     * @param array<int, WorkflowActionInstance> $runs
     * @return array<int, array{actionId: int, transition: WorkflowTransition}> Keyed by run ID.
     */
    private function getTakenTransitions(array $runs, WorkflowGraph $graph): array
    {
        $runs = array_values($runs);
        $taken = [];

        foreach ($runs as $position => $run) {
            $actionId = (int)$run->BaseActionID;
            $next = $runs[$position + 1] ?? null;
            $transition = $graph->getTransition((int)$run->TransitionID)
                ?? $this->findTransitionTo($graph, $actionId, $next);

            if ($transition instanceof WorkflowTransition && (int)$transition->ActionID === $actionId) {
                $taken[(int)$run->ID] = ['actionId' => $actionId, 'transition' => $transition];
            }
        }

        return $taken;
    }

    private function findTransitionTo(
        WorkflowGraph $graph,
        int $actionId,
        ?WorkflowActionInstance $next
    ): ?WorkflowTransition {
        if (!$next instanceof WorkflowActionInstance) {
            return null;
        }

        foreach ($graph->getTransitionsOf($actionId) as $transition) {
            if ((int)$transition->NextActionID === (int)$next->BaseActionID) {
                return $transition;
            }
        }

        return null;
    }

    /**
     * @return array<int, WorkflowActionInstance> In the order they ran.
     */
    private function getRuns(WorkflowInstance $instance): array
    {
        return WorkflowActionInstance::get()
            ->filter('WorkflowID', $instance->ID)
            ->sort('ID')
            ->toArray();
    }
}
