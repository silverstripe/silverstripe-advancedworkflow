<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Services;

use LogicException;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DB;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Enum\WorkflowStepType;
use Symbiote\AdvancedWorkflow\Enum\WorkflowTransitionDecision;

/**
 * Loads and saves WorkflowDefinitions for the visual workflow builder UI.
 *
 * Saving is NON-DESTRUCTIVE and SUBCLASS-AWARE: existing actions and
 * transitions are reconciled in place (matched by ID, updated, created, or
 * deleted) so that configuration the builder does not itself edit — email
 * templates, publish delays, user/group assignments, transition restrictions —
 * is preserved across saves, and each step persists as its real executable
 * WorkflowAction subclass rather than a bare base action.
 *
 * The builder only edits definitions WorkflowStageInspector can model, and
 * validateSteps() refuses anything else before a save changes a step.
 */
class WorkflowBuilderService
{
    use Injectable;

    /**
     * Per-type config keys exposed to the builder, mapped to their DB field.
     * Base keys apply to every action; type keys are merged on top.
     *
     * @var array<string, string>
     */
    private const BASE_CONFIG_FIELDS = [
        'allowEditing' => 'AllowEditing',
        'allowCommenting' => 'AllowCommenting',
        'comment' => 'Comment',
    ];

    /**
     * @var array<string, array<string, string>>
     */
    private const TYPE_CONFIG_FIELDS = [
        'notification' => [
            'emailSubject' => 'EmailSubject',
            'emailFrom' => 'EmailFrom',
            'emailTemplate' => 'EmailTemplate',
        ],
        'publish' => [
            'publishDelay' => 'PublishDelay',
            'allowEmbargoedEditing' => 'AllowEmbargoedEditing',
        ],
        'unpublish' => [
            'unpublishDelay' => 'UnpublishDelay',
        ],
        'assign' => [
            'assignInitiator' => 'AssignInitiator',
        ],
        'setproperty' => [
            'property' => 'Property',
            'value' => 'Value',
        ],
    ];

    /**
     * Boolean config keys, so values round-trip as real booleans in the JSON.
     *
     * @var array<int, string>
     */
    private const BOOLEAN_CONFIG_KEYS = ['allowCommenting', 'allowEmbargoedEditing', 'assignInitiator'];

    /**
     * Integer config keys.
     *
     * @var array<int, string>
     */
    private const INTEGER_CONFIG_KEYS = ['publishDelay', 'unpublishDelay'];

    /**
     * Values of WorkflowTransition.Type.
     *
     * @var array<int, string>
     */
    private const TRANSITION_TYPES = ['Active', 'Passive'];

    private const REVISION_ALGORITHM = 'sha256';

    /**
     * Load a workflow definition and its actions/transitions for the builder UI.
     *
     * @return array<string, mixed>|null
     */
    public function loadDefinition(int $definitionId): ?array
    {
        $definition = WorkflowDefinition::get()->byID($definitionId);

        if (!$definition instanceof WorkflowDefinition || !$definition->exists()) {
            return null;
        }

        $steps = $this->getStoredSteps($definition);
        $runningCounts = $this->getRunningCounts($definition);

        foreach ($steps as $index => $step) {
            $steps[$index]['runningCount'] = $runningCounts[(int)$step['id']] ?? 0;
        }

        $problems = $steps === [] ? [] : $this->getInspector()->getProblems($steps);
        $definitionUserIds = $this->toIntList($definition->Users()->column('ID'));

        return [
            'id' => (int)$definition->ID,
            'title' => $definition->Title,
            'revision' => $this->getRevision($definition),
            'editable' => $problems === [],
            'problems' => $problems,
            'canDeleteSteps' => WorkflowAction::create(['WorkflowDefID' => $definition->ID])->canDelete(),
            'steps' => $steps,
            // Labels for the already-selected users only, so the picker can show
            // their chips without loading the full member list.
            'userLabels' => $this->getAssigneeService()->getMemberLabels(
                array_merge($definitionUserIds, ...array_map(
                    static fn (array $step): array => $step['config']['userIds'] ?? [],
                    $steps
                ))
            ),
        ];
    }

    /**
     * Settings the builder needs that do not depend on one definition.
     *
     * @return array<string, mixed>
     */
    public function getBuilderMeta(): array
    {
        return [
            'groups' => $this->getAssigneeService()->getGroupOptions(),
            // Users are searched on demand (searchUsers), so a site with many
            // accounts does not bloat this payload.
            'users' => [],
            // Without a site-wide sender, a notify step with no From address
            // can't send, and the workflow stops on it.
            'requiresSender' => !$this->hasDefaultSender(),
        ];
    }

    /**
     * A fingerprint of the definition's steps exactly as the builder loads
     * them: titles, types, config, transitions, decisions and assignees. The
     * builder sends back the revision it loaded, so steps changed elsewhere in
     * the meantime (for example on the Main tab) are never overwritten by a
     * stale copy.
     */
    public function getRevision(WorkflowDefinition $definition): string
    {
        $steps = $this->getStoredSteps($definition);

        return $steps === []
            ? ''
            : hash(WorkflowBuilderService::REVISION_ALGORITHM, json_encode($steps, JSON_THROW_ON_ERROR));
    }

    /**
     * Whether a revision sent back by the builder still describes the stored steps.
     */
    public function isCurrentRevision(WorkflowDefinition $definition, string $revision): bool
    {
        return hash_equals($this->getRevision($definition), $revision);
    }

    /**
     * Why the builder's steps can't be saved onto the definition: badly formed
     * steps, a shape the builder can't model, missing permissions, or a notify
     * step that has nobody to send from.
     *
     * @param array<int, mixed> $steps
     * @return array<int, string> Problems, worded for editors. Empty when the steps can be saved.
     */
    public function validateSteps(WorkflowDefinition $definition, array $steps): array
    {
        $errors = $this->getPayloadErrors($steps);

        if ($errors !== []) {
            return $errors;
        }

        $stored = $definition->exists() ? $this->getStoredSteps($definition) : [];

        if ($stored !== [] && $this->getInspector()->getProblems($stored) !== []) {
            return [_t(
                __CLASS__ . '.NOT_EDITABLE',
                'This workflow has steps the visual builder can\'t show, so it can only be changed on the Main tab.'
            )];
        }

        return array_merge(
            $this->getInspector()->getProblems($steps),
            $this->getPermissionErrors($definition, $steps),
            $this->getSenderErrors($steps, $stored)
        );
    }

    /**
     * Save the builder's steps onto a definition. Existing actions and
     * transitions are reconciled in place; the definition's own fields are
     * left to the CMS form.
     *
     * @param array<int, array<string, mixed>> $steps
     * @throws LogicException When the steps fail validateSteps().
     */
    public function saveSteps(WorkflowDefinition $definition, array $steps): void
    {
        $errors = $this->validateSteps($definition, $steps);

        if ($errors !== []) {
            throw new LogicException(implode(' ', $errors));
        }

        DB::get_conn()->withTransaction(function () use ($definition, $steps): void {
            $actionMap = $this->reconcileActions($definition, $steps);

            foreach ($steps as $step) {
                $this->reconcileActionTransitions($actionMap[(string)$step['id']], $step['transitions'], $actionMap);
            }
        });
    }

    /**
     * The definition's stored steps in the builder's shape, in run order.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getStoredSteps(WorkflowDefinition $definition): array
    {
        $graph = WorkflowGraph::fromDefinition($definition);
        $steps = [];

        foreach ($graph->getActions() as $actionId => $action) {
            $type = WorkflowStepType::fromActionClass($action->ClassName);
            $transitions = [];

            foreach ($graph->getTransitionsOf($actionId) as $transition) {
                $transitions[] = [
                    'id' => (string)$transition->ID,
                    'title' => $transition->Title,
                    'nextStepId' => (string)$transition->NextActionID,
                    'decision' => $graph->decisionFor($transition)->clientValue(),
                    'transitionType' => $transition->Type,
                    'userIds' => $this->toIntList($transition->Users()->column('ID')),
                    'groupIds' => $this->toIntList($transition->Groups()->column('ID')),
                ];
            }

            $steps[] = [
                'id' => (string)$actionId,
                'title' => $action->Title,
                'type' => $type->value,
                'config' => $this->extractConfig($action, $type),
                'transitions' => $transitions,
            ];
        }

        return $steps;
    }

    /**
     * How many running workflows are waiting at each step, so the builder can
     * warn before a save removes one.
     *
     * @return array<int, int> Action ID => count.
     */
    private function getRunningCounts(WorkflowDefinition $definition): array
    {
        $currentRunIds = WorkflowInstance::get()
            ->filter([
                'DefinitionID' => $definition->ID,
                'WorkflowStatus' => ['Active', 'Paused'],
            ])
            ->column('CurrentActionID');
        $currentRunIds = $this->toIntList($currentRunIds);

        if ($currentRunIds === []) {
            return [];
        }

        return array_count_values(
            $this->toIntList(WorkflowActionInstance::get()->byIDs($currentRunIds)->column('BaseActionID'))
        );
    }

    /**
     * Read the builder-editable config for an action, keyed by JSON config key.
     *
     * @return array<string, mixed>
     */
    private function extractConfig(WorkflowAction $action, WorkflowStepType $type): array
    {
        $config = [];

        foreach ($this->configFieldMap($type) as $key => $dbField) {
            $config[$key] = $this->normaliseConfigValue($key, $action->getField($dbField));
        }

        if ($type->assignsUsers()) {
            $config['userIds'] = $this->toIntList($action->Users()->column('ID'));
            $config['groupIds'] = $this->toIntList($action->Groups()->column('ID'));
        }

        return $config;
    }

    /**
     * Problems with the shape of the posted steps, before they are compared
     * with anything stored. Anyone can post any JSON, so nothing is assumed.
     *
     * @param array<int, mixed> $steps
     * @return array<int, string>
     */
    private function getPayloadErrors(array $steps): array
    {
        $invalid = [_t(
            __CLASS__ . '.INVALID_STEPS',
            'The visual builder\'s changes could not be read, so they were not saved. Reload the page and try again.'
        )];
        $ids = [];

        foreach ($steps as $step) {
            if (!is_array($step) || !$this->isValidStep($step) || isset($ids[(string)$step['id']])) {
                return $invalid;
            }

            $ids[(string)$step['id']] = true;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $step
     */
    private function isValidStep(array $step): bool
    {
        if (!is_string($step['id'] ?? null) || $step['id'] === ''
            || !is_string($step['title'] ?? null)
            || WorkflowStepType::tryFrom((string)($step['type'] ?? '')) === null
            || !is_array($step['config'] ?? null)
            || !is_array($step['transitions'] ?? null)
        ) {
            return false;
        }

        foreach ($step['transitions'] as $transition) {
            if (!is_array($transition)
                || !is_string($transition['nextStepId'] ?? null)
                || !is_string($transition['title'] ?? null)
                || WorkflowTransitionDecision::fromClientValue($transition['decision'] ?? null) === null
                || !in_array($transition['transitionType'] ?? 'Active', WorkflowBuilderService::TRANSITION_TYPES, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Saving the builder creates, changes and deletes steps and transitions,
     * so each of those needs its own permission, as it does on the Main tab.
     *
     * @param array<int, array<string, mixed>> $steps
     * @return array<int, string>
     */
    private function getPermissionErrors(WorkflowDefinition $definition, array $steps): array
    {
        $kept = [];
        $errors = [];

        foreach ($steps as $step) {
            $kept[(int)$step['id']] = true;
        }

        $existing = $definition->exists() ? $definition->Actions()->toArray() : [];

        foreach ($existing as $action) {
            $isKept = isset($kept[(int)$action->ID]);
            unset($kept[(int)$action->ID]);

            if (!$this->canChangeTransitionsOf($action)) {
                $errors[] = $this->cannotChangeMessage($action);
            } elseif ($isKept && !$action->canEdit()) {
                $errors[] = $this->cannotChangeMessage($action);
            } elseif (!$isKept && !$action->canDelete()) {
                $errors[] = _t(
                    __CLASS__ . '.CANNOT_DELETE',
                    'You don\'t have permission to remove "{step}".',
                    ['step' => $action->Title]
                );
            }
        }

        // Whatever is left in $kept matched no stored step, so it is new.
        if ($kept !== [] && !WorkflowAction::create(['WorkflowDefID' => $definition->ID])->canCreate()) {
            $errors[] = _t(__CLASS__ . '.CANNOT_CREATE', 'You don\'t have permission to add steps to this workflow.');
        }

        return $errors;
    }

    private function cannotChangeMessage(WorkflowAction $action): string
    {
        return _t(
            __CLASS__ . '.CANNOT_EDIT',
            'You don\'t have permission to change "{step}".',
            ['step' => $action->Title]
        );
    }

    private function canChangeTransitionsOf(WorkflowAction $action): bool
    {
        foreach ($action->Transitions() as $transition) {
            if (!$transition->canEdit() || !$transition->canDelete()) {
                return false;
            }
        }

        return WorkflowTransition::create(['ActionID' => $action->ID])->canCreate();
    }

    /**
     * Notify steps the save creates or changes need a From address when the
     * site has no default one. Steps saved as they were stored are left
     * alone, so a definition set up before the site lost its default sender
     * can still be edited elsewhere in the builder.
     *
     * @param array<int, array<string, mixed>> $steps
     * @param array<int, array<string, mixed>> $stored The stored steps, in the builder's shape.
     * @return array<int, string>
     */
    private function getSenderErrors(array $steps, array $stored): array
    {
        if ($this->hasDefaultSender()) {
            return [];
        }

        $storedById = array_column($stored, null, 'id');
        $errors = [];

        foreach ($steps as $step) {
            $storedStep = $storedById[(string)$step['id']] ?? null;

            if ($step['type'] !== WorkflowStepType::Notification->value
                || !$this->isNewOrChanged($step, $storedStep)
            ) {
                continue;
            }

            // A step posted without the field keeps its stored sender.
            $sender = array_key_exists('emailFrom', $step['config'])
                ? $step['config']['emailFrom']
                : ($storedStep['config']['emailFrom'] ?? '');

            if (trim((string)$sender) === '') {
                $errors[] = _t(
                    __CLASS__ . '.MISSING_SENDER',
                    'Enter a From address for "{step}". The site has no default address to send its emails from.',
                    ['step' => $step['title']]
                );
            }
        }

        return $errors;
    }

    /**
     * Whether a posted step is new, or differs in title or settings from the
     * stored step it replaces. The stored config is compared as JSON would
     * carry it, since that is how the builder sends it back.
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed>|null $storedStep
     */
    private function isNewOrChanged(array $step, ?array $storedStep): bool
    {
        if ($storedStep === null) {
            return true;
        }

        $storedConfig = json_decode(json_encode($storedStep['config'], JSON_THROW_ON_ERROR), true);

        return $storedStep['title'] !== $step['title'] || $storedConfig !== $step['config'];
    }

    private function hasDefaultSender(): bool
    {
        return !empty(Email::config()->get('admin_email'));
    }

    /**
     * Reconcile the definition's actions against the incoming steps in place.
     *
     * @param array<int, array<string, mixed>> $steps
     * @return array<string, WorkflowAction> Map of incoming step id to its action.
     */
    private function reconcileActions(WorkflowDefinition $definition, array $steps): array
    {
        $existing = [];
        foreach ($definition->Actions() as $action) {
            $existing[(int)$action->ID] = $action;
        }

        $map = [];
        $keptIds = [];

        foreach (array_values($steps) as $index => $step) {
            $stepId = (string)$step['id'];

            // Sort is 1-based: WorkflowAction::onBeforeWrite() treats a falsy
            // Sort (0) as "unset" and reassigns MAX(Sort)+1 across the whole
            // table, which would scramble step order on every save.
            $action = $this->upsertAction($definition, $existing[(int)$stepId] ?? null, $step, $index + 1);

            $map[$stepId] = $action;
            $keptIds[(int)$action->ID] = true;
        }

        foreach ($existing as $id => $action) {
            if (!isset($keptIds[$id])) {
                $this->deleteAction($action);
            }
        }

        return $map;
    }

    /**
     * Delete an action and its own outgoing transition records (not merely
     * orphan them, which HasManyList::removeAll would do).
     */
    private function deleteAction(WorkflowAction $action): void
    {
        foreach ($action->Transitions() as $transition) {
            $transition->delete();
        }

        $action->delete();
    }

    /**
     * Create or update a single action, converting its class only when the
     * step type changed, and applying config without clobbering untouched fields.
     *
     * @param array<string, mixed> $step
     */
    private function upsertAction(
        WorkflowDefinition $definition,
        ?WorkflowAction $existing,
        array $step,
        int $sort
    ): WorkflowAction {
        $type = WorkflowStepType::from((string)$step['type']);
        $targetClass = $type->actionClass();

        if ($existing instanceof WorkflowAction) {
            // Plain and project-specific action classes keep their own class
            // and data unless the editor picked a different step type.
            $action = WorkflowStepType::fromActionClass(get_class($existing)) === $type
                ? $existing
                : $existing->newClassInstance($targetClass);
        } else {
            $action = $targetClass::create();
        }

        $title = trim((string)$step['title']);
        $action->Title = $title !== '' ? $title : _t(__CLASS__ . '.UNTITLED_STEP', 'Untitled step');
        $action->Sort = $sort;
        $action->WorkflowDefID = $definition->ID;
        $action->write();

        $this->applyActionConfig($action, $type, $step['config']);

        return $action;
    }

    /**
     * Apply builder config to an action. Only keys present in the payload are
     * written, preserving any config the builder did not send.
     *
     * @param array<string, mixed> $config
     */
    private function applyActionConfig(WorkflowAction $action, WorkflowStepType $type, array $config): void
    {
        $dirty = false;

        foreach ($this->configFieldMap($type) as $key => $dbField) {
            if (!array_key_exists($key, $config)) {
                continue;
            }

            $action->setField($dbField, $this->denormaliseConfigValue($key, $config[$key]));
            $dirty = true;
        }

        if ($dirty) {
            $action->write();
        }

        if (!$type->assignsUsers()) {
            return;
        }

        $assignees = $this->getAssigneeService();

        if (is_array($config['userIds'] ?? null)) {
            $action->Users()->setByIDList(
                $assignees->filterMemberIds($config['userIds'], $action->Users()->column('ID'))
            );
        }

        if (is_array($config['groupIds'] ?? null)) {
            $action->Groups()->setByIDList(
                $assignees->filterGroupIds($config['groupIds'], $action->Groups()->column('ID'))
            );
        }
    }

    /**
     * Reconcile one step's transitions in place. Transitions are matched by
     * ID only; any without a matching ID are created.
     *
     * @param array<int, array<string, mixed>> $specs
     * @param array<string, WorkflowAction> $actionMap
     * @throws LogicException When a transition leads to a step that is not being saved.
     */
    private function reconcileActionTransitions(WorkflowAction $action, array $specs, array $actionMap): void
    {
        $existing = [];
        foreach ($action->Transitions() as $transition) {
            $existing[(int)$transition->ID] = $transition;
        }

        $keptIds = [];

        foreach ($specs as $spec) {
            $target = $actionMap[(string)$spec['nextStepId']] ?? null;

            if (!$target instanceof WorkflowAction) {
                throw new LogicException(sprintf('Transition leads to unknown step "%s"', $spec['nextStepId']));
            }

            $id = (int)($spec['id'] ?? 0);
            $transition = isset($existing[$id]) && !isset($keptIds[$id])
                ? $existing[$id]
                : WorkflowTransition::create();
            $transition->Title = (string)$spec['title'];
            $transition->ActionID = $action->ID;
            $transition->NextActionID = $target->ID;
            $transition->Type = (string)($spec['transitionType'] ?? 'Active');
            $transition->Decision = WorkflowTransitionDecision::fromClientValue($spec['decision'])->value;
            $transition->write();
            $keptIds[(int)$transition->ID] = true;

            $this->applyTransitionRestrictions($transition, $spec);
        }

        foreach ($existing as $id => $transition) {
            if (!isset($keptIds[$id])) {
                $transition->delete();
            }
        }
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function applyTransitionRestrictions(WorkflowTransition $transition, array $spec): void
    {
        $assignees = $this->getAssigneeService();

        if (is_array($spec['userIds'] ?? null)) {
            $transition->Users()->setByIDList(
                $assignees->filterMemberIds($spec['userIds'], $transition->Users()->column('ID'))
            );
        }

        if (is_array($spec['groupIds'] ?? null)) {
            $transition->Groups()->setByIDList(
                $assignees->filterGroupIds($spec['groupIds'], $transition->Groups()->column('ID'))
            );
        }
    }

    /**
     * The config key => DB field map for a given step type.
     *
     * @return array<string, string>
     */
    private function configFieldMap(WorkflowStepType $type): array
    {
        return array_merge(
            WorkflowBuilderService::BASE_CONFIG_FIELDS,
            WorkflowBuilderService::TYPE_CONFIG_FIELDS[$type->value] ?? []
        );
    }

    private function normaliseConfigValue(string $key, mixed $value): mixed
    {
        if (in_array($key, WorkflowBuilderService::BOOLEAN_CONFIG_KEYS, true)) {
            return (bool)$value;
        }

        if (in_array($key, WorkflowBuilderService::INTEGER_CONFIG_KEYS, true)) {
            return (int)$value;
        }

        return $value === null ? '' : (string)$value;
    }

    private function denormaliseConfigValue(string $key, mixed $value): mixed
    {
        if (in_array($key, WorkflowBuilderService::BOOLEAN_CONFIG_KEYS, true)) {
            return (int)(bool)$value;
        }

        if (in_array($key, WorkflowBuilderService::INTEGER_CONFIG_KEYS, true)) {
            return (int)$value;
        }

        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * @param array<int, mixed> $ids
     * @return array<int, int>
     */
    private function toIntList(array $ids): array
    {
        return array_values(array_filter(array_map('intval', $ids), static fn (int $id) => $id > 0));
    }

    private function getInspector(): WorkflowStageInspector
    {
        return Injector::inst()->get(WorkflowStageInspector::class);
    }

    private function getAssigneeService(): WorkflowAssigneeService
    {
        return Injector::inst()->get(WorkflowAssigneeService::class);
    }
}
