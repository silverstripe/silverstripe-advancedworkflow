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
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowOutcome;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;

/**
 * Builds the workflow status payload shown in the CMS edit form's workflow
 * panel. Workflow actions themselves are submitted through the edit form
 * (see AdvancedWorkflowExtension) so the record is saved before they run.
 */
class WorkflowStatusService
{
    use Injectable;

    /**
     * Panel payload for a record: the latest workflow's status, or, when there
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
     * The status of the record's most recent workflow.
     *
     * @return array<string, mixed>|null Null if the record has never had a workflow.
     */
    public function getStatusForTarget(int $targetId, string $targetClass): ?array
    {
        $instance = $this->getLatestInstance($targetId, $targetClass);
        $definition = $instance?->Definition();

        if (!$instance instanceof WorkflowInstance || !$definition instanceof WorkflowDefinition
            || !$definition->exists()
        ) {
            return null;
        }

        $graph = WorkflowGraph::fromDefinition($definition);
        $decisions = Injector::inst()->get(WorkflowDecisionService::class)->getDecisions($instance, $graph);
        $currentAction = $instance->CurrentAction();
        $state = $this->resolveState($instance, $targetId, $targetClass);
        $activity = Injector::inst()->get(WorkflowActivityService::class);
        $phases = $activity->buildPhases(
            $graph,
            $currentAction,
            $decisions,
            $this->buildOutcomePhase($state),
            $state['isFinished']
        );

        $transitions = !$state['isFinished'] && $instance->canEdit()
            ? $this->classifyTransitions($currentAction, $instance, $graph)
            : ['next' => [], 'back' => []];

        // History, comments and assignees belong to the workflow, not the
        // record, so viewing the record alone does not reveal them.
        $canViewDetails = $this->canViewDetails($instance);
        $history = $canViewDetails ? $activity->getHistory($instance, $graph, $decisions) : [];
        $target = $state['isFinished'] ? $this->findDraftRecord($targetId, $targetClass) : null;

        return [
            'instanceId' => $instance->ID,
            'workflowStatus' => $instance->WorkflowStatus,
            'isRejected' => $state['isRejected'],
            'isCancelled' => $state['isCancelled'],
            'isUndecided' => $state['isUndecided'],
            'isPublished' => $state['isPublished'],
            'isChangedSinceApproval' => $state['isChangedSinceApproval'],
            'current' => $this->getCurrentTitle($state, $currentAction, $graph),
            'canViewDetails' => $canViewDetails,
            'assignedTo' => $canViewDetails && !$state['isFinished'] ? $this->getAssignedName($instance) : null,
            'steps' => $phases['items'],
            'currentIndex' => $phases['currentIndex'],
            'nextTransitions' => $transitions['next'],
            'backTransitions' => $transitions['back'],
            'allowCommenting' => $this->allowsCommenting($currentAction, $transitions, $state['isFinished']),
            'latestComment' => $activity->findLatestComment($history),
            'history' => $history,
            'availableWorkflows' => $target instanceof DataObject ? $this->getStartableWorkflows($target) : [],
        ];
    }

    /**
     * How the workflow stands for the editor. Only an Approved outcome counts
     * as an approval; an approval whose content has since been edited no
     * longer covers it, so it is reported as changed.
     *
     * @return array{isFinished: bool, isRejected: bool, isCancelled: bool, isUndecided: bool,
     *   isPublished: bool, isChangedSinceApproval: bool}
     */
    private function resolveState(WorkflowInstance $instance, int $targetId, string $targetClass): array
    {
        $approvalService = Injector::inst()->get(WorkflowApprovalService::class);
        $isComplete = $instance->WorkflowStatus === WorkflowInstance::STATUS_COMPLETE;
        $isCancelled = $instance->WorkflowStatus === WorkflowInstance::STATUS_CANCELLED;
        $outcome = $approvalService->getOutcome($instance);
        $isApproved = $isComplete && $outcome === WorkflowOutcome::Approved;
        $record = $isApproved ? $this->findDraftRecord($targetId, $targetClass) : null;
        $isChanged = $record instanceof DataObject && !$approvalService->isCurrentContentApproved($record);

        return [
            'isFinished' => $isComplete || $isCancelled,
            'isRejected' => $isComplete && $outcome === WorkflowOutcome::Rejected,
            'isCancelled' => $isCancelled,
            'isUndecided' => $isComplete && !$isApproved && $outcome !== WorkflowOutcome::Rejected,
            'isChangedSinceApproval' => $isChanged,
            'isPublished' => $record instanceof DataObject
                && !$isChanged
                && $approvalService->isApprovedContentPublished($record),
        ];
    }

    /**
     * @param array<string, bool> $state From resolveState().
     */
    private function getCurrentTitle(
        array $state,
        ?WorkflowActionInstance $currentAction,
        WorkflowGraph $graph
    ): ?string {
        $title = match (true) {
            $state['isCancelled'] => _t(__CLASS__ . '.CANCELLED', 'Cancelled'),
            $state['isRejected'] => _t(__CLASS__ . '.REJECTED', 'Rejected'),
            $state['isUndecided'] => _t(__CLASS__ . '.FINISHED_WITHOUT_APPROVAL', 'Finished without approval'),
            $state['isChangedSinceApproval'] => _t(__CLASS__ . '.CHANGED_SINCE_APPROVAL', 'Changed since approval'),
            $state['isPublished'] => _t(__CLASS__ . '.PUBLISHED', 'Published'),
            $state['isFinished'] => _t(__CLASS__ . '.READY_TO_PUBLISH', 'Approved — Ready to publish'),
            default => null,
        };

        if ($title !== null || !$currentAction instanceof WorkflowActionInstance || !$currentAction->exists()) {
            return $title;
        }

        $actionId = (int)$currentAction->BaseActionID;

        // Assign and notify steps run straight away, so there is nothing to name.
        return $graph->isDecisionPoint($actionId)
            ? (string)$graph->getAction($actionId)?->Title
            : _t(__CLASS__ . '.PROCESSING', 'Processing');
    }

    /**
     * @param array<string, bool> $state From resolveState().
     * @return array<string, mixed>
     */
    private function buildOutcomePhase(array $state): array
    {
        [$title, $status] = match (true) {
            $state['isCancelled'] => [
                _t(__CLASS__ . '.CANCELLED', 'Cancelled'),
                WorkflowActivityService::PHASE_REJECTED,
            ],
            $state['isRejected'] => [
                _t(__CLASS__ . '.REJECTED', 'Rejected'),
                WorkflowActivityService::PHASE_REJECTED,
            ],
            $state['isUndecided'] => [
                _t(__CLASS__ . '.FINISHED', 'Finished'),
                WorkflowActivityService::PHASE_COMPLETED,
            ],
            default => [
                _t(__CLASS__ . '.APPROVED', 'Approved'),
                $state['isFinished']
                    ? WorkflowActivityService::PHASE_COMPLETED
                    : WorkflowActivityService::PHASE_PENDING,
            ],
        };

        return ['id' => 'outcome', 'title' => $title, 'status' => $status];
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

        $baseAction = $currentAction?->BaseAction();

        return $baseAction !== null && $baseAction->exists() && (bool)$baseAction->AllowCommenting;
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

    private function getLatestInstance(int $targetId, string $targetClass): ?WorkflowInstance
    {
        return WorkflowInstance::get()
            ->filter([
                'TargetID' => $targetId,
                'TargetClass' => array_values(ClassInfo::ancestry($targetClass)),
            ])
            ->sort(['Created' => 'DESC', 'ID' => 'DESC'])
            ->first();
    }

    /**
     * Workflow definitions the current user can start on a record. Starting a
     * workflow saves the record first, so nothing is offered without edit
     * rights, on archived records, or while a workflow is already running.
     *
     * @return array<int, array{id: int, title: string}>
     */
    private function getStartableWorkflows(DataObject $record): array
    {
        if (!$record->canEdit() || ($record->hasMethod('isArchived') && $record->isArchived())) {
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
     * The transitions the current user can take from the current step, split
     * into forward and back. getValidTransitions() applies each transition's
     * own isValid() check and the updateValidTransitions extension hook, as
     * the action bar does.
     *
     * @return array{next: array<int, array<string, mixed>>, back: array<int, array<string, mixed>>}
     */
    private function classifyTransitions(
        ?WorkflowActionInstance $currentAction,
        WorkflowInstance $instance,
        WorkflowGraph $graph
    ): array {
        $classified = ['next' => [], 'back' => []];
        $baseAction = $currentAction?->BaseAction();

        if ($baseAction === null || !$baseAction->exists()) {
            return $classified;
        }

        foreach ($currentAction->getValidTransitions() as $transition) {
            $target = $graph->getAction((int)$transition->NextActionID);

            if (!$transition instanceof WorkflowTransition || $target === null || !$transition->canExecute($instance)) {
                continue;
            }

            $direction = (int)$target->Sort > (int)$baseAction->Sort ? 'next' : 'back';
            $classified[$direction][] = [
                'id' => $transition->ID,
                'title' => $transition->Title,
                // Rejections are styled as destructive actions wherever they sit in the flow.
                'isRejection' => $graph->decisionFor($transition) === WorkflowTransitionDecision::Reject,
            ];
        }

        return $classified;
    }

    private function getAssignedName(WorkflowInstance $instance): ?string
    {
        $member = $instance->Users()->first();

        if ($member instanceof Member) {
            return $member->getName();
        }

        $group = $instance->Groups()->first();

        return $group instanceof Group ? $group->Title : null;
    }
}
