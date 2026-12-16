<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Services;

use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Security\Member;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\Enum\WorkflowStepType;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;

/**
 * The step tracker and activity feed of the workflow status panel.
 *
 * The tracker shows "Submitted", one step per decision point (a step the
 * workflow waits at for someone to choose), then the outcome. Automatic steps
 * such as assigning or notifying people are not shown in it; they appear in
 * the activity feed once they have run.
 */
class WorkflowActivityService
{
    use Injectable;

    public const PHASE_COMPLETED = 'completed';

    public const PHASE_ACTIVE = 'active';

    public const PHASE_PENDING = 'pending';

    public const PHASE_REJECTED = 'rejected';

    /**
     * A step a finished workflow never reached, such as a later stage after a rejection.
     */
    public const PHASE_SKIPPED = 'skipped';

    private const HISTORY_LIMIT = 10;

    /**
     * Activity feed type of each kind of step that ran by itself.
     *
     * @var array<string, string>
     */
    private const HISTORY_TYPES = [
        WorkflowStepType::Assign->value => 'assignment',
        WorkflowStepType::Notification->value => 'notification',
        WorkflowStepType::Publish->value => 'publish',
        WorkflowStepType::Unpublish->value => 'publish',
        WorkflowStepType::Cancel->value => 'rejection',
    ];

    private const HISTORY_TYPE_DEFAULT = 'action';

    /**
     * @param array<int, array{actionId: int, decision: WorkflowTransitionDecision}> $decisions
     *   From WorkflowDecisionService::getDecisions().
     * @param array<string, mixed> $outcomePhase The tracker's final step.
     * @return array{items: array<int, array<string, mixed>>, currentIndex: int}
     */
    public function buildPhases(
        WorkflowGraph $graph,
        ?WorkflowActionInstance $currentAction,
        array $decisions,
        array $outcomePhase,
        bool $isFinished
    ): array {
        $latestDecisionByAction = [];

        foreach ($decisions as $decision) {
            $latestDecisionByAction[$decision['actionId']] = $decision['decision'];
        }

        $currentActionId = $currentAction instanceof WorkflowActionInstance && $currentAction->exists()
            ? (int)$currentAction->BaseActionID
            : null;
        $currentSort = $currentActionId !== null ? (int)$graph->getAction($currentActionId)?->Sort : null;

        $phases = [[
            'id' => 'submitted',
            'title' => _t(__CLASS__ . '.SUBMITTED', 'Submitted'),
            'status' => WorkflowActivityService::PHASE_COMPLETED,
        ]];
        $foundActive = false;

        foreach ($graph->getActions() as $actionId => $action) {
            if (!$graph->isDecisionPoint($actionId)) {
                continue;
            }

            $status = $this->phaseStatus($latestDecisionByAction[$actionId] ?? null);

            // A step still waiting, or the next decision after an automatic step that is running.
            if ($actionId === $currentActionId
                || (!$foundActive && $status === null && $currentSort !== null && $currentSort < (int)$action->Sort)
            ) {
                $status = WorkflowActivityService::PHASE_ACTIVE;
                $foundActive = true;
            }

            $phases[] = [
                'id' => $actionId,
                'title' => $action->Title,
                'status' => $status ?? ($isFinished
                    ? WorkflowActivityService::PHASE_SKIPPED
                    : WorkflowActivityService::PHASE_PENDING),
            ];
        }

        $phases[] = $outcomePhase;

        return [
            'items' => $this->withDistinctTitles($phases),
            'currentIndex' => $this->findCurrentIndex($phases, $isFinished),
        ];
    }

    /**
     * The most recent finished steps, newest first, including automatic ones,
     * each credited to whoever triggered it. The step the workflow is waiting
     * on is left out until someone acts on it.
     *
     * @param array<int, array{actionId: int, decision: WorkflowTransitionDecision}> $decisions
     * @return array<int, array<string, mixed>>
     */
    public function getHistory(WorkflowInstance $instance, WorkflowGraph $graph, array $decisions): array
    {
        $runs = WorkflowActionInstance::get()
            ->filter([
                'WorkflowID' => $instance->ID,
                'Finished' => 1,
            ])
            ->exclude('ID', (int)$instance->CurrentActionID)
            // Automatic steps run within the same second as the decision before them.
            ->sort(['Created' => 'DESC', 'ID' => 'DESC'])
            ->limit(WorkflowActivityService::HISTORY_LIMIT);

        $history = [];

        foreach ($runs as $run) {
            $member = $run->Member();
            $comment = trim((string)$run->Comment);

            $history[] = [
                'id' => (int)$run->ID,
                'title' => $run->getTitle(),
                'comment' => $comment !== '' ? $comment : null,
                // With its time zone, so browsers show it in the reader's own time.
                'date' => $run->dbObject('Created')->Rfc3339(),
                'actionType' => $this->historyType($run, $graph, $decisions[(int)$run->ID]['decision'] ?? null),
                'author' => $member instanceof Member && $member->exists() ? $member->getName() : null,
            ];
        }

        return $history;
    }

    /**
     * The most recent comment in the history.
     *
     * @param array<int, array<string, mixed>> $history Newest first.
     * @return array{comment: string, author: string|null, step: string}|null
     */
    public function findLatestComment(array $history): ?array
    {
        foreach ($history as $entry) {
            if ($entry['comment'] !== null) {
                return [
                    'comment' => $entry['comment'],
                    'author' => $entry['author'],
                    'step' => $entry['title'],
                ];
            }
        }

        return null;
    }

    private function phaseStatus(?WorkflowTransitionDecision $decision): ?string
    {
        return match ($decision) {
            null => null,
            WorkflowTransitionDecision::Reject => WorkflowActivityService::PHASE_REJECTED,
            default => WorkflowActivityService::PHASE_COMPLETED,
        };
    }

    private function historyType(
        WorkflowActionInstance $run,
        WorkflowGraph $graph,
        ?WorkflowTransitionDecision $decision
    ): string {
        if ($decision === WorkflowTransitionDecision::Approve) {
            return 'approval';
        }

        if ($decision === WorkflowTransitionDecision::Reject) {
            return 'rejection';
        }

        $type = $graph->getStepType((int)$run->BaseActionID);

        return $type instanceof WorkflowStepType
            ? WorkflowActivityService::HISTORY_TYPES[$type->value] ?? WorkflowActivityService::HISTORY_TYPE_DEFAULT
            : WorkflowActivityService::HISTORY_TYPE_DEFAULT;
    }

    /**
     * @param array<int, array<string, mixed>> $phases
     */
    private function findCurrentIndex(array $phases, bool $isFinished): int
    {
        if ($isFinished) {
            return count($phases) - 1;
        }

        foreach ($phases as $index => $phase) {
            if ($phase['status'] === WorkflowActivityService::PHASE_ACTIVE) {
                return $index;
            }
        }

        return 0;
    }

    /**
     * Stages often share step names ("Review & approve"), which reads as the
     * same step twice; repeated titles are numbered.
     *
     * @param array<int, array<string, mixed>> $phases
     * @return array<int, array<string, mixed>>
     */
    private function withDistinctTitles(array $phases): array
    {
        $counts = array_count_values(array_map(static fn (array $phase): string => (string)$phase['title'], $phases));
        $seen = [];

        foreach ($phases as $index => $phase) {
            $title = (string)$phase['title'];

            if ($counts[$title] < 2) {
                continue;
            }

            $seen[$title] = ($seen[$title] ?? 0) + 1;
            $phases[$index]['title'] = _t(
                __CLASS__ . '.NUMBERED_STEP',
                '{title} ({number})',
                ['title' => $title, 'number' => $seen[$title]]
            );
        }

        return $phases;
    }
}
