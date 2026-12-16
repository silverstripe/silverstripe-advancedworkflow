<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Services;

use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowStepType;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;

/**
 * The steps and transitions of one workflow definition, loaded once, and the
 * single place that decides what a transition means for the content.
 *
 * A step that has more than one transition is a decision point: the engine
 * waits there for someone to choose. A transition's decision is its stored
 * WorkflowTransition.Decision; an Automatic one is worked out from where it
 * leads:
 *  - Reject when it reaches a Cancel step, directly or through steps that each
 *    have a single transition (such as "notify the author, then cancel");
 *  - Approve when it is the only other way out of a decision point that can
 *    reject;
 *  - Neither otherwise, for example a second forward route such as "Escalate".
 */
class WorkflowGraph
{
    /**
     * @var array<int, WorkflowAction>
     */
    private array $actions = [];

    /**
     * @var array<int, array<int, WorkflowTransition>> Transitions keyed by their action ID.
     */
    private array $transitionsByAction = [];

    /**
     * @var array<int, WorkflowTransition>
     */
    private array $transitions = [];

    /**
     * @var array<int, WorkflowTransitionDecision>
     */
    private array $decisions = [];

    /**
     * @param iterable<WorkflowAction> $actions In Sort order.
     * @param iterable<WorkflowTransition> $transitions
     */
    public function __construct(iterable $actions, iterable $transitions)
    {
        foreach ($actions as $action) {
            $this->actions[(int)$action->ID] = $action;
            $this->transitionsByAction[(int)$action->ID] = [];
        }

        foreach ($transitions as $transition) {
            $actionId = (int)$transition->ActionID;

            if (!isset($this->actions[$actionId])) {
                continue;
            }

            $this->transitions[(int)$transition->ID] = $transition;
            $this->transitionsByAction[$actionId][] = $transition;
        }
    }

    public static function fromDefinition(WorkflowDefinition $definition): WorkflowGraph
    {
        $actions = $definition->Actions()->sort('Sort')->toArray();
        $actionIds = array_map(static fn (WorkflowAction $action): int => (int)$action->ID, $actions);
        $transitions = $actionIds === []
            ? []
            : WorkflowTransition::get()->filter('ActionID', $actionIds)->sort(['Sort' => 'ASC', 'ID' => 'ASC']);

        return new WorkflowGraph($actions, $transitions);
    }

    /**
     * @return array<int, WorkflowAction> In Sort order, keyed by ID.
     */
    public function getActions(): array
    {
        return $this->actions;
    }

    public function getAction(int $actionId): ?WorkflowAction
    {
        return $this->actions[$actionId] ?? null;
    }

    public function getTransition(int $transitionId): ?WorkflowTransition
    {
        return $this->transitions[$transitionId] ?? null;
    }

    /**
     * @return array<int, WorkflowTransition>
     */
    public function getTransitionsOf(int $actionId): array
    {
        return $this->transitionsByAction[$actionId] ?? [];
    }

    /**
     * The step type of an action, or null for a project-specific action class
     * that extends none of the known ones.
     */
    public function getStepType(int $actionId): ?WorkflowStepType
    {
        $action = $this->getAction($actionId);

        return $action instanceof WorkflowAction ? WorkflowStepType::tryFromActionClass($action->ClassName) : null;
    }

    public function isDecisionPoint(int $actionId): bool
    {
        return count($this->getTransitionsOf($actionId)) > 1;
    }

    /**
     * What following the transition means for the content. Never Automatic.
     */
    public function decisionFor(WorkflowTransition $transition): WorkflowTransitionDecision
    {
        $id = (int)$transition->ID;

        if (!isset($this->decisions[$id])) {
            $this->decisions[$id] = $this->resolveDecision($transition);
        }

        return $this->decisions[$id];
    }

    private function resolveDecision(WorkflowTransition $transition): WorkflowTransitionDecision
    {
        $stored = WorkflowTransitionDecision::fromStored($transition->Decision);

        if ($stored !== WorkflowTransitionDecision::Automatic) {
            return $stored;
        }

        if ($this->isRejectLike($transition)) {
            return WorkflowTransitionDecision::Reject;
        }

        $siblings = $this->getTransitionsOf((int)$transition->ActionID);
        $rejecting = array_filter($siblings, fn (WorkflowTransition $sibling): bool => $this->isRejectLike($sibling));
        $others = array_filter($siblings, fn (WorkflowTransition $sibling): bool => !$this->isRejectLike($sibling));

        if ($rejecting !== [] && count($others) === 1) {
            return WorkflowTransitionDecision::Approve;
        }

        return WorkflowTransitionDecision::Neither;
    }

    private function isRejectLike(WorkflowTransition $transition): bool
    {
        $stored = WorkflowTransitionDecision::fromStored($transition->Decision);

        if ($stored !== WorkflowTransitionDecision::Automatic) {
            return $stored === WorkflowTransitionDecision::Reject;
        }

        return $this->leadsToCancel((int)$transition->NextActionID, []);
    }

    /**
     * @param array<int, true> $visited
     */
    private function leadsToCancel(int $actionId, array $visited): bool
    {
        if (isset($visited[$actionId]) || !isset($this->actions[$actionId])) {
            return false;
        }

        if ($this->getStepType($actionId) === WorkflowStepType::Cancel) {
            return true;
        }

        $transitions = $this->getTransitionsOf($actionId);

        if (count($transitions) !== 1) {
            return false;
        }

        $visited[$actionId] = true;

        return $this->leadsToCancel((int)$transitions[0]->NextActionID, $visited);
    }
}
