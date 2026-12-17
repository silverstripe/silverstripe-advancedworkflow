<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Services;

use SilverStripe\Core\Injector\Injectable;
use Symbiote\AdvancedWorkflow\Enum\WorkflowStepType;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;

/**
 * Decides whether a list of steps is one the visual builder can show and
 * edit as stages, and explains why not when it isn't.
 *
 * The builder models a workflow as a single approval path of stages, each a
 * Review & approve step with one Approve and one Reject transition, plus one
 * shared rejection path. Any other shape (extra branches, a rejection that
 * leads back into the approval path, a workflow that never asks anyone to
 * decide) is refused, so the builder never rewires a workflow it has
 * misread. Such workflows are edited on the Main tab instead.
 *
 * Steps are given in the builder's own shape: in run order, each with an `id`,
 * a `type` (a WorkflowStepType value), a `title` and `transitions`, each with a
 * `nextStepId` and a `decision` (a WorkflowTransitionDecision client value).
 */
class WorkflowStageInspector
{
    use Injectable;

    /**
     * @param array<int, array<string, mixed>> $steps
     * @return array<int, string> Problems, worded for editors. Empty when the builder can model the steps.
     */
    public function getProblems(array $steps): array
    {
        $steps = array_values($steps);
        $byId = [];

        foreach ($steps as $step) {
            $byId[(string)$step['id']] = $step;
        }

        $problems = $this->getStepProblems($steps, $byId);

        if ($problems !== []) {
            return $problems;
        }

        return $this->getPathProblems($steps, $byId);
    }

    /**
     * @param array<int, array<string, mixed>> $steps
     * @param array<string, array<string, mixed>> $byId
     * @return array<int, string>
     */
    private function getStepProblems(array $steps, array $byId): array
    {
        $problems = [];
        $hasReview = false;

        foreach ($steps as $step) {
            $title = (string)($step['title'] ?? '');
            $isReview = $step['type'] === WorkflowStepType::Approval->value;
            $hasReview = $hasReview || $isReview;

            foreach ($step['transitions'] as $transition) {
                if (!isset($byId[(string)$transition['nextStepId']])) {
                    $problems[] = _t(
                        __CLASS__ . '.UNKNOWN_TARGET',
                        'A transition from "{step}" leads to a step that doesn\'t exist.',
                        ['step' => $title]
                    );
                }
            }

            if ($isReview && !$this->hasApproveAndReject($step['transitions'])) {
                $problems[] = _t(
                    __CLASS__ . '.REVIEW_SHAPE',
                    '"{step}" needs exactly one Approve and one Reject transition.',
                    ['step' => $title]
                );
            }

            if (!$isReview && !$this->isSingleForwardStep($step['transitions'])) {
                $problems[] = _t(
                    __CLASS__ . '.BRANCHING_STEP',
                    '"{step}" offers a choice, but only Review & approve steps can.',
                    ['step' => $title]
                );
            }
        }

        if (!$hasReview) {
            $problems[] = _t(__CLASS__ . '.NO_REVIEW', 'The workflow needs at least one review stage.');
        }

        $first = $steps[0] ?? null;
        $endsAtStart = $first !== null && (
            $first['type'] === WorkflowStepType::Cancel->value
            || ($first['type'] === WorkflowStepType::End->value && $first['transitions'] === [])
        );

        if ($endsAtStart) {
            $problems[] = _t(
                __CLASS__ . '.ENDS_AT_START',
                'The workflow\'s first step ends it, so nobody would review the content.'
            );
        }

        return $problems;
    }

    /**
     * @param array<int, array<string, mixed>> $steps
     * @param array<string, array<string, mixed>> $byId
     * @return array<int, string>
     */
    private function getPathProblems(array $steps, array $byId): array
    {
        $approvalPath = $this->followApprovalPath($steps, $byId);

        if ($approvalPath === null) {
            return [_t(
                __CLASS__ . '.APPROVAL_LOOP',
                'The approval path goes round in a loop, so the workflow would never finish.'
            )];
        }

        $rejectionPath = $this->collectRejectionPath($steps, $byId);

        foreach ($rejectionPath as $id => $_) {
            $step = $byId[$id];

            if (isset($approvalPath[$id]) || $step['type'] === WorkflowStepType::Approval->value) {
                return [_t(
                    __CLASS__ . '.REJECTION_REJOINS',
                    'Rejecting leads back into the approval path at "{step}".',
                    ['step' => (string)($step['title'] ?? '')]
                )];
            }
        }

        return [];
    }

    /**
     * The steps the workflow passes through when every review approves, or
     * null when that path loops.
     *
     * @param array<int, array<string, mixed>> $steps
     * @param array<string, array<string, mixed>> $byId
     * @return array<string, true>|null
     */
    private function followApprovalPath(array $steps, array $byId): ?array
    {
        $visited = [];
        $step = $steps[0] ?? null;

        while ($step !== null) {
            $id = (string)$step['id'];

            if (isset($visited[$id])) {
                return null;
            }

            $visited[$id] = true;
            $forward = $this->forwardTransition($step['transitions']);
            $step = $forward !== null ? ($byId[(string)$forward['nextStepId']] ?? null) : null;
        }

        return $visited;
    }

    /**
     * @param array<int, array<string, mixed>> $steps
     * @param array<string, array<string, mixed>> $byId
     * @return array<string, true>
     */
    private function collectRejectionPath(array $steps, array $byId): array
    {
        $reached = [];
        $queue = [];

        foreach ($steps as $step) {
            foreach ($step['transitions'] as $transition) {
                if ($transition['decision'] === WorkflowTransitionDecision::Reject->clientValue()) {
                    $queue[] = (string)$transition['nextStepId'];
                }
            }
        }

        while ($queue !== []) {
            $id = array_shift($queue);

            if (isset($reached[$id]) || !isset($byId[$id])) {
                continue;
            }

            $reached[$id] = true;

            foreach ($byId[$id]['transitions'] as $transition) {
                $queue[] = (string)$transition['nextStepId'];
            }
        }

        return $reached;
    }

    /**
     * @param array<int, array<string, mixed>> $transitions
     */
    private function hasApproveAndReject(array $transitions): bool
    {
        $decisions = array_map(static fn (array $transition): string => (string)$transition['decision'], $transitions);
        sort($decisions);

        return $decisions === [
            WorkflowTransitionDecision::Approve->clientValue(),
            WorkflowTransitionDecision::Reject->clientValue(),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $transitions
     */
    private function isSingleForwardStep(array $transitions): bool
    {
        return count($transitions) <= 1
            && ($transitions[0]['decision'] ?? null) !== WorkflowTransitionDecision::Reject->clientValue();
    }

    /**
     * @param array<int, array<string, mixed>> $transitions
     * @return array<string, mixed>|null
     */
    private function forwardTransition(array $transitions): ?array
    {
        foreach ($transitions as $transition) {
            if ($transition['decision'] !== WorkflowTransitionDecision::Reject->clientValue()) {
                return $transition;
            }
        }

        return null;
    }
}
