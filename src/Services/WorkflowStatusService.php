<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Services;

use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;
use Symbiote\AdvancedWorkflow\Actions\CancelWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\Enum\WorkflowOutcome;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;

/**
 * Builds the workflow status payload shown in the CMS edit form's workflow
 * panel. Workflow actions themselves are submitted through the edit form
 * (see AdvancedWorkflowExtension) so the record is saved before they run.
 */
class WorkflowStatusService
{
    use Injectable;

    private const HISTORY_LIMIT = 10;

    private const PHASE_COMPLETED = 'completed';

    private const PHASE_ACTIVE = 'active';

    private const PHASE_PENDING = 'pending';

    private const PHASE_REJECTED = 'rejected';

    private const DECISION_APPROVED = 'approved';

    private const DECISION_REJECTED = 'rejected';

    /**
     * Retrieve the full workflow status payload for a given target record.
     *
     * @return array<string, mixed>|null Null if no active workflow exists.
     */
    public function getStatusForTarget(int $targetId, string $targetClass): ?array
    {
        $instance = $this->getActiveInstance($targetId, $targetClass);

        if (!$instance instanceof WorkflowInstance || !$instance->exists()) {
            return null;
        }

        $definition = $instance->Definition();

        if (!$definition instanceof WorkflowDefinition || !$definition->exists()) {
            return null;
        }

        $currentAction = $instance->CurrentAction();
        $state = $this->resolveState($instance, $targetId, $targetClass);
        $decisions = $this->getDecisions($instance, $definition);
        $phases = $this->buildPhases(
            $definition->Actions()->sort('Sort'),
            $currentAction,
            $decisions,
            $state
        );

        // Only show transitions if the current user has access to act on this workflow
        $transitions = ['next' => [], 'back' => []];

        if (!$state['isFinished'] && $instance->canEdit()) {
            $transitions = $this->classifyTransitions($currentAction, $instance);
        }

        // History, comments and assignees belong to the workflow, not the
        // record, so viewing the record alone does not reveal them.
        $canViewDetails = $this->canViewDetails($instance);
        $history = $canViewDetails ? $this->getHistory($instance, $decisions) : [];
        $target = $state['isFinished'] ? $this->findDraftRecord($targetId, $targetClass) : null;

        return [
            'instanceId' => $instance->ID,
            'workflowStatus' => $instance->WorkflowStatus,
            'isRejected' => $state['isRejected'],
            'isPublished' => $state['isPublished'],
            'isChangedSinceApproval' => $state['isChangedSinceApproval'],
            'current' => $this->getCurrentTitle($state, $currentAction),
            'canViewDetails' => $canViewDetails,
            'assignedTo' => $canViewDetails && !$state['isFinished'] ? $this->getAssignedUserName($instance) : null,
            'steps' => $phases['items'],
            'currentIndex' => $phases['currentIndex'],
            'nextTransitions' => $transitions['next'],
            'backTransitions' => $transitions['back'],
            'allowCommenting' => $this->allowsCommenting($currentAction, $transitions, $state['isFinished']),
            'latestComment' => $this->findLatestComment($history),
            'history' => $history,
            'availableWorkflows' => $target instanceof DataObject ? $this->getStartableWorkflows($target) : [],
        ];
    }

    /**
     * How the workflow stands for the editor. A finished workflow that
     * approved content which has since been edited no longer covers it, so it
     * is reported as changed rather than ready to publish or published.
     *
     * @return array{isFinished: bool, isRejected: bool, isPublished: bool, isChangedSinceApproval: bool}
     */
    private function resolveState(WorkflowInstance $instance, int $targetId, string $targetClass): array
    {
        $isFinished = in_array(
            $instance->WorkflowStatus,
            [WorkflowInstance::STATUS_COMPLETE, WorkflowInstance::STATUS_CANCELLED],
            true
        );
        $approvalService = Injector::inst()->get(WorkflowApprovalService::class);
        $isRejected = $isFinished && $approvalService->getOutcome($instance) === WorkflowOutcome::Rejected;
        $isApproved = $isFinished && !$isRejected;
        $record = $isApproved ? $this->findDraftRecord($targetId, $targetClass) : null;
        $isChangedSinceApproval = $record instanceof DataObject && !$approvalService->isCurrentContentApproved($record);

        return [
            'isFinished' => $isFinished,
            'isRejected' => $isRejected,
            'isChangedSinceApproval' => $isChangedSinceApproval,
            'isPublished' => $isApproved
                && !$isChangedSinceApproval
                && $this->wasPublishedAfterWorkflow($targetId, $targetClass, $instance),
        ];
    }

    /**
     * @param array{isFinished: bool, isRejected: bool, isPublished: bool, isChangedSinceApproval: bool} $state
     */
    private function getCurrentTitle(array $state, ?WorkflowActionInstance $currentAction): ?string
    {
        if ($state['isRejected']) {
            return _t(__CLASS__ . '.REJECTED', 'Rejected');
        }

        if ($state['isChangedSinceApproval']) {
            return _t(__CLASS__ . '.CHANGED_SINCE_APPROVAL', 'Changed since approval');
        }

        if ($state['isPublished']) {
            return _t(__CLASS__ . '.PUBLISHED', 'Published');
        }

        if ($state['isFinished']) {
            return _t(__CLASS__ . '.READY_TO_PUBLISH', 'Approved — Ready to publish');
        }

        if ($currentAction instanceof WorkflowActionInstance && $currentAction->exists()) {
            return $this->getPhaseLabel($currentAction);
        }

        return null;
    }

    /**
     * Commenting is offered only on a running step that allows it, to a user
     * who can act on it.
     *
     * @param array{next: array<int, mixed>, back: array<int, mixed>} $transitions
     */
    private function allowsCommenting(
        ?WorkflowActionInstance $currentAction,
        array $transitions,
        bool $isFinished
    ): bool {
        if ($isFinished || ($transitions['next'] === [] && $transitions['back'] === [])) {
            return false;
        }

        if (!$currentAction instanceof WorkflowActionInstance || !$currentAction->exists()) {
            return false;
        }

        $baseAction = $currentAction->BaseAction();

        return $baseAction instanceof WorkflowAction && $baseAction->exists() && (bool)$baseAction->AllowCommenting;
    }

    /**
     * Whoever may view the workflow sees its details, and so does the person
     * who started it: an author needs to read why their content was rejected
     * even though they are not one of its reviewers.
     */
    private function canViewDetails(WorkflowInstance $instance): bool
    {
        if ($instance->canView()) {
            return true;
        }

        $member = Security::getCurrentUser();

        return $member instanceof Member
            && $member->exists()
            && (int)$instance->InitiatorID === (int)$member->ID;
    }

    /**
     * Retrieve available groups and members for workflow assignment.
     *
     * @return array{groups: array<int, string>, users: array<int, string>}
     */
    private const USER_SEARCH_LIMIT = 30;

    /**
     * Assignment metadata for the builder. Groups are returned in full (small,
     * bounded list); users are intentionally NOT returned here — they are
     * searched on demand via searchUsers() so a site with many accounts does
     * not bloat the page payload.
     *
     * @return array<string, mixed>
     */
    public function getAssignmentMeta(): array
    {
        return [
            'groups' => Group::get()->map('ID', 'Title')->toArray(),
            'users' => [],
        ];
    }

    /**
     * Search members by name/email for the assignment picker.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function searchUsers(string $term): array
    {
        $members = Member::get();
        $term = trim($term);

        if ($term !== '') {
            $members = $members->filterAny([
                'FirstName:PartialMatch' => $term,
                'Surname:PartialMatch' => $term,
                'Email:PartialMatch' => $term,
            ]);
        }

        $members = $members->sort('FirstName')->limit(WorkflowStatusService::USER_SEARCH_LIMIT);
        $results = [];

        foreach ($members as $member) {
            $results[] = ['id' => (int)$member->ID, 'name' => $this->memberLabel($member)];
        }

        return $results;
    }

    /**
     * Resolve display labels for a set of member IDs (used to render chips for
     * already-selected users without loading the full member list).
     *
     * @param array<int, mixed> $ids
     * @return array<int, string> Map of member ID to label.
     */
    public function getUserLabels(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0));

        if ($ids === []) {
            return [];
        }

        $labels = [];

        foreach (Member::get()->byIDs($ids) as $member) {
            $labels[(int)$member->ID] = $this->memberLabel($member);
        }

        return $labels;
    }

    private function memberLabel(Member $member): string
    {
        $name = trim(($member->FirstName ?? '') . ' ' . ($member->Surname ?? ''));

        if ($name === '') {
            return (string)($member->Email ?: ('Member #' . $member->ID));
        }

        return $member->Email ? sprintf('%s (%s)', $name, $member->Email) : $name;
    }

    private function getActiveInstance(int $targetId, string $targetClass): ?WorkflowInstance
    {
        $classesToCheck = array_values(ClassInfo::ancestry($targetClass));

        return WorkflowInstance::get()
            ->filter([
                'TargetID' => $targetId,
                'TargetClass' => $classesToCheck,
            ])
            ->sort('Created', 'DESC')
            ->first();
    }

    /**
     * Panel payload for a record: the active workflow's status, or, when there
     * is none, the workflows the current user may start on it.
     *
     * @return array<string, mixed>
     */
    public function getPanelData(DataObject $record): array
    {
        $status = $this->getStatusForTarget((int)$record->ID, $record->ClassName);

        if ($status !== null) {
            return $status;
        }

        return [
            'workflow' => null,
            'availableWorkflows' => $this->getStartableWorkflows($record),
        ];
    }

    /**
     * Workflow definitions the current user can start on a record. Starting a
     * workflow saves the record first, so nothing is offered without edit
     * rights, and nothing while a workflow is already active or paused.
     *
     * @return array<int, array{id: int, title: string}>
     */
    private function getStartableWorkflows(DataObject $record): array
    {
        if (!$record->canEdit()) {
            return [];
        }

        $workflowService = Injector::inst()->get(WorkflowService::class);

        if ($workflowService->getWorkflowFor($record, false)) {
            return [];
        }

        $definitions = array_filter(
            $workflowService->getDefinitionsFor($record) ?: [],
            static fn (WorkflowDefinition $definition): bool => (bool)$definition->getInitialAction()
        );
        $available = [];

        foreach ($definitions as $definition) {
            $available[] = [
                'id' => (int)$definition->ID,
                'title' => $this->getStartLabel($definition, count($definitions) > 1),
            ];
        }

        return $available;
    }

    /**
     * The definition's own start button text, or a plain "Submit for review".
     * The first step's title is not used: it names what the workflow does
     * first (often "Assign reviewers"), not what the author is asking for.
     */
    private function getStartLabel(WorkflowDefinition $definition, bool $needsDefinitionName): string
    {
        $buttonText = trim((string)$definition->InitialActionButtonText);

        if ($buttonText !== '') {
            return $buttonText;
        }

        if ($needsDefinitionName) {
            return _t(
                __CLASS__ . '.SUBMIT_FOR_REVIEW_WITH',
                'Submit for review: {title}',
                ['title' => $definition->Title]
            );
        }

        return _t(__CLASS__ . '.SUBMIT_FOR_REVIEW', 'Submit for review');
    }

    /**
     * Load a record from the draft stage, falling back through the class
     * ancestry when the stored class is a parent of the record's real class.
     */
    private function findDraftRecord(int $targetId, string $targetClass): ?DataObject
    {
        foreach (array_reverse(array_values(ClassInfo::ancestry($targetClass))) as $class) {
            $record = Versioned::get_by_stage($class, Versioned::DRAFT)->byID($targetId);

            if ($record instanceof DataObject && $record->exists()) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Check if the target page was published after the workflow completed.
     * Compares the live record's LastEdited against the workflow's completion time.
     */
    private function wasPublishedAfterWorkflow(int $targetId, string $targetClass, WorkflowInstance $instance): bool
    {
        $record = DataObject::get_by_id($targetClass, $targetId);

        if (!$record instanceof DataObject) {
            return false;
        }

        if (!$record->hasMethod('isPublished') || !$record->isPublished()) {
            return false;
        }

        $workflowCompleted = strtotime($instance->LastEdited ?? '');

        if ($workflowCompleted === false) {
            return false;
        }

        $liveRecord = Versioned::get_by_stage($targetClass, Versioned::LIVE)->byID($targetId);

        if (!$liveRecord) {
            return false;
        }

        $liveLastEdited = strtotime($liveRecord->LastEdited ?? '');

        return $liveLastEdited >= $workflowCompleted;
    }

    /**
     * Build editor-facing phases from the raw workflow actions.
     * Filters out internal automation steps and shows only meaningful phases:
     * Submitted → [Approval steps] → Approved/Rejected
     *
     * An approval step counts as done only once the workflow has moved past
     * it; one that is still waiting, or was never reached, is not.
     *
     * @param iterable<WorkflowAction> $actions
     * @param array{byInstance: array<int, string>, byAction: array<int, string>} $decisions
     * @param array{isFinished: bool, isRejected: bool, isPublished: bool, isChangedSinceApproval: bool} $state
     * @return array{items: array<int, array<string, mixed>>, currentIndex: int}
     */
    private function buildPhases(
        iterable $actions,
        ?WorkflowActionInstance $currentAction,
        array $decisions,
        array $state
    ): array {
        $currentBaseActionId = null;
        $currentSort = null;

        if ($currentAction instanceof WorkflowActionInstance && $currentAction->exists()) {
            $currentBaseActionId = (int)$currentAction->BaseActionID;
            $baseAction = $currentAction->BaseAction();
            if ($baseAction instanceof WorkflowAction && $baseAction->exists()) {
                $currentSort = (int)$baseAction->Sort;
            }
        }

        $phases = [[
            'id' => 'submitted',
            'title' => _t(__CLASS__ . '.SUBMITTED', 'Submitted'),
            'status' => WorkflowStatusService::PHASE_COMPLETED,
        ]];

        $foundActive = false;
        foreach ($this->getApprovalActions($actions) as $action) {
            $status = WorkflowStatusService::PHASE_PENDING;
            $decision = $decisions['byAction'][(int)$action->ID] ?? null;

            if ($currentBaseActionId === (int)$action->ID) {
                $status = WorkflowStatusService::PHASE_ACTIVE;
                $foundActive = true;
            } elseif ($decision !== null) {
                $status = $decision === WorkflowStatusService::DECISION_REJECTED
                    ? WorkflowStatusService::PHASE_REJECTED
                    : WorkflowStatusService::PHASE_COMPLETED;
            } elseif (!$foundActive && $currentSort !== null && $currentSort < (int)$action->Sort) {
                $status = WorkflowStatusService::PHASE_ACTIVE;
                $foundActive = true;
            }

            $phases[] = [
                'id' => $action->ID,
                'title' => $action->Title,
                'status' => $status,
            ];
        }

        $phases[] = $this->buildOutcomePhase($state);

        return [
            'items' => $this->withDistinctTitles($phases),
            'currentIndex' => $this->findCurrentIndex($phases, $state['isFinished']),
        ];
    }

    /**
     * @param iterable<WorkflowAction> $actions
     * @return array<int, WorkflowAction>
     */
    private function getApprovalActions(iterable $actions): array
    {
        $approvalActions = [];

        foreach ($actions as $action) {
            if ($this->isApprovalAction($action->ClassName)) {
                $approvalActions[] = $action;
            }
        }

        return $approvalActions;
    }

    /**
     * @param array{isFinished: bool, isRejected: bool, isPublished: bool, isChangedSinceApproval: bool} $state
     * @return array<string, mixed>
     */
    private function buildOutcomePhase(array $state): array
    {
        if ($state['isRejected']) {
            return [
                'id' => 'outcome',
                'title' => _t(__CLASS__ . '.REJECTED', 'Rejected'),
                'status' => WorkflowStatusService::PHASE_REJECTED,
            ];
        }

        return [
            'id' => 'outcome',
            'title' => _t(__CLASS__ . '.APPROVED', 'Approved'),
            'status' => $state['isFinished']
                ? WorkflowStatusService::PHASE_COMPLETED
                : WorkflowStatusService::PHASE_PENDING,
        ];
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
            if ($phase['status'] === WorkflowStatusService::PHASE_ACTIVE) {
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

    /**
     * What happened at each step the workflow has moved past: approved when
     * it moved on, rejected when it moved to a step that rejects the content.
     * A step the workflow is still on has no decision yet.
     *
     * @return array{byInstance: array<int, string>, byAction: array<int, string>}
     *   Decisions keyed by action instance ID, and by the definition's action
     *   ID (latest run).
     */
    private function getDecisions(WorkflowInstance $instance, WorkflowDefinition $definition): array
    {
        $rejectingActionIds = array_map(
            'intval',
            CancelWorkflowAction::get()->filter('WorkflowDefID', $definition->ID)->column('ID')
        );
        $runs = WorkflowActionInstance::get()
            ->filter('WorkflowID', $instance->ID)
            ->sort('ID')
            ->map('ID', 'BaseActionID')
            ->toArray();
        $instanceIds = array_keys($runs);
        $decisions = ['byInstance' => [], 'byAction' => []];

        foreach ($instanceIds as $position => $instanceId) {
            $nextInstanceId = $instanceIds[$position + 1] ?? null;

            if ($nextInstanceId === null) {
                continue;
            }

            $decision = in_array((int)$runs[$nextInstanceId], $rejectingActionIds, true)
                ? WorkflowStatusService::DECISION_REJECTED
                : WorkflowStatusService::DECISION_APPROVED;
            $decisions['byInstance'][(int)$instanceId] = $decision;
            $decisions['byAction'][(int)$runs[$instanceId]] = $decision;
        }

        return $decisions;
    }

    /**
     * Check if an action class is a user-facing approval action.
     */
    private function isApprovalAction(string $className): bool
    {
        $shortName = strtolower(basename(str_replace('\\', '/', $className)));

        return str_contains($shortName, 'approval') || str_contains($shortName, 'simpleapproval');
    }

    /**
     * Get a user-friendly phase label for the current action.
     */
    private function getPhaseLabel(WorkflowActionInstance $currentAction): string
    {
        $baseAction = $currentAction->BaseAction();

        if (!$baseAction instanceof WorkflowAction || !$baseAction->exists()) {
            return $currentAction->getTitle();
        }

        if ($this->isApprovalAction($baseAction->ClassName)) {
            return $baseAction->Title;
        }

        // Assign and notify steps run straight away, so there is nothing to name.
        return _t(__CLASS__ . '.PROCESSING', 'Processing');
    }

    /**
     * Classify transitions into forward/back groups, filtered by canExecute permission.
     *
     * @return array{next: array<int, array<string, mixed>>, back: array<int, array<string, mixed>>}
     */
    private function classifyTransitions(
        ?WorkflowActionInstance $currentAction,
        ?WorkflowInstance $instance = null
    ): array {
        $next = [];
        $back = [];

        if (!$currentAction instanceof WorkflowActionInstance || !$currentAction->exists()) {
            return ['next' => $next, 'back' => $back];
        }

        $baseAction = $currentAction->BaseAction();

        if (!$baseAction instanceof WorkflowAction || !$baseAction->exists()) {
            return ['next' => $next, 'back' => $back];
        }

        $transitions = $baseAction->Transitions();
        $currentSort = (int)$baseAction->Sort;

        foreach ($transitions as $transition) {
            // Only show transitions this user is allowed to execute
            if ($instance instanceof WorkflowInstance && !$transition->canExecute($instance)) {
                continue;
            }

            $targetAction = $transition->NextAction();

            if (!$targetAction instanceof WorkflowAction || !$targetAction->exists()) {
                continue;
            }

            $entry = [
                'id' => $transition->ID,
                'title' => $transition->Title,
                // Rejections are styled as destructive actions wherever they sit in the flow.
                'isRejection' => $targetAction instanceof CancelWorkflowAction,
            ];

            if ((int)$targetAction->Sort > $currentSort) {
                $next[] = $entry;
            } else {
                $back[] = $entry;
            }
        }

        return ['next' => $next, 'back' => $back];
    }

    private function getAssignedUserName(WorkflowInstance $instance): ?string
    {
        $users = $instance->Users();

        if ($users->count() > 0) {
            $first = $users->first();
            return $first instanceof Member ? $first->getName() : null;
        }

        $groups = $instance->Groups();

        if ($groups->count() > 0) {
            $first = $groups->first();
            return $first instanceof Group ? $first->Title : null;
        }

        return null;
    }

    /**
     * Steps the workflow has finished, newest first. The step it is waiting
     * on is left out until someone acts on it.
     *
     * @param array{byInstance: array<int, string>, byAction: array<int, string>} $decisions
     * @return array<int, array<string, mixed>>
     */
    private function getHistory(WorkflowInstance $instance, array $decisions): array
    {
        $actionInstances = WorkflowActionInstance::get()
            ->filter([
                'WorkflowID' => $instance->ID,
                'Finished' => 1,
            ])
            ->exclude('ID', (int)$instance->CurrentActionID)
            // Automatic steps run within the same second as the decision before them.
            ->sort(['Created' => 'DESC', 'ID' => 'DESC'])
            ->limit(WorkflowStatusService::HISTORY_LIMIT);

        $history = [];

        foreach ($actionInstances as $actionInstance) {
            $member = $actionInstance->Member();
            $comment = trim((string)$actionInstance->Comment);

            $history[] = [
                'id' => (int)$actionInstance->ID,
                'title' => $actionInstance->getTitle(),
                'comment' => $comment !== '' ? $comment : null,
                'date' => $actionInstance->Created,
                'actionType' => $this->getHistoryType($actionInstance, $decisions),
                'author' => $member instanceof Member && $member->exists()
                    ? $member->getName()
                    : null,
            ];
        }

        return $history;
    }

    /**
     * @param array{byInstance: array<int, string>, byAction: array<int, string>} $decisions
     */
    private function getHistoryType(WorkflowActionInstance $actionInstance, array $decisions): string
    {
        $baseAction = $actionInstance->BaseAction();

        if (!$baseAction instanceof WorkflowAction || !$baseAction->exists()) {
            return 'action';
        }

        if ($this->isApprovalAction($baseAction->ClassName)) {
            $decision = $decisions['byInstance'][(int)$actionInstance->ID] ?? null;

            return $decision === WorkflowStatusService::DECISION_REJECTED ? 'rejection' : 'approval';
        }

        return $this->resolveActionType($baseAction->ClassName);
    }

    /**
     * Find the most recent comment from history entries.
     * Returns a standalone object for display, or null if no comments exist.
     *
     * @param array<int, array<string, mixed>> $history Sorted newest-first.
     * @return array{comment: string, author: string|null, step: string}|null
     */
    private function findLatestComment(array $history): ?array
    {
        foreach ($history as $entry) {
            if ($entry['comment'] !== null && trim((string)$entry['comment']) !== '') {
                return [
                    'comment' => $entry['comment'],
                    'author' => $entry['author'],
                    'step' => $entry['title'],
                ];
            }
        }

        return null;
    }

    /**
     * Resolve a WorkflowAction class name to a human-readable type.
     */
    private function resolveActionType(string $className): string
    {
        $shortName = strtolower(basename(str_replace('\\', '/', $className)));

        if (str_contains($shortName, 'assign')) {
            return 'assignment';
        }

        if (str_contains($shortName, 'notify') || str_contains($shortName, 'email')) {
            return 'notification';
        }

        if (str_contains($shortName, 'publish')) {
            return 'publish';
        }

        if (str_contains($shortName, 'approve') || str_contains($shortName, 'approval')) {
            return 'approval';
        }

        if (str_contains($shortName, 'reject') || str_contains($shortName, 'cancel')) {
            return 'rejection';
        }

        return 'action';
    }
}
