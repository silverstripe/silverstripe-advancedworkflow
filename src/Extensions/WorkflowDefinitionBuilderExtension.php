<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Extensions;

use JsonException;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\HiddenField;
use SilverStripe\Forms\LiteralField;
use Symbiote\AdvancedWorkflow\Admin\WorkflowUIRequirements;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\Services\WorkflowBuilderService;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;
use UnexpectedValueException;

/**
 * Adds the visual workflow builder to the workflow definition's edit form.
 *
 * The builder writes its steps into a hidden form field, so they are saved by
 * the form's own Save button together with the rest of the definition, and
 * the CMS warns about unsaved builder changes like any other field.
 *
 * @extends Extension<WorkflowDefinition>
 */
class WorkflowDefinitionBuilderExtension extends Extension
{
    /**
     * Form field holding the builder's JSON state: the revision it loaded and its steps.
     */
    public const STATE_FIELD = 'VisualBuilderState';

    public function updateCMSFields(FieldList $fields): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        WorkflowUIRequirements::load();
        $html = sprintf(
            '<div id="workflow-builder-root" data-definition-id="%d" data-state-field="%s"></div>',
            (int)$this->getOwner()->ID,
            WorkflowDefinitionBuilderExtension::STATE_FIELD
        );

        $fields->findOrMakeTab(
            'Root.VisualBuilder',
            _t(__CLASS__ . '.TAB_TITLE', 'Visual builder')
        );
        $fields->addFieldsToTab('Root.VisualBuilder', [
            LiteralField::create('WorkflowBuilderPanel', $html),
            HiddenField::create(WorkflowDefinitionBuilderExtension::STATE_FIELD),
        ]);
    }

    /**
     * Refuse builder changes that cannot be read, that were made against steps
     * which have since been changed elsewhere, or that the builder service
     * won't save. Failing here fails the whole save, so nothing on the form is
     * written, including the definition's own fields.
     */
    public function updateValidate(ValidationResult $result): void
    {
        try {
            $state = $this->getBuilderState();
        } catch (UnexpectedValueException) {
            $result->addError(_t(
                __CLASS__ . '.INVALID_STATE',
                'The visual builder\'s changes could not be read, so they were not saved. '
                    . 'Reload the page and try again.'
            ));
            return;
        }

        if ($state === null) {
            return;
        }

        if (!$this->isCurrentRevision($state['revision'])) {
            $result->addError(_t(
                __CLASS__ . '.STALE_STEPS',
                'The workflow\'s steps were changed elsewhere after the visual builder loaded them, '
                    . 'so the builder\'s changes were not saved. Reload the page to see the current steps.'
            ));
            return;
        }

        foreach ($this->getBuilderService()->validateSteps($this->getOwner(), $state['steps']) as $error) {
            $result->addError($error);
        }
    }

    /**
     * The builder state is not a database field, so a save that changes only
     * the steps would otherwise skip the write, and onAfterWrite() with it.
     */
    public function onBeforeWrite(): void
    {
        if ($this->getBuilderState() !== null) {
            $this->getOwner()->forceChange();
        }
    }

    public function onAfterWrite(): void
    {
        $state = $this->getBuilderState();

        if ($state === null) {
            return;
        }

        $owner = $this->getOwner();
        // Cleared first, so a later write of the same object does not apply the steps twice.
        $owner->setField(WorkflowDefinitionBuilderExtension::STATE_FIELD, null);
        $this->getBuilderService()->saveSteps($owner, $state['steps']);
    }

    private function isCurrentRevision(string $revision): bool
    {
        $owner = $this->getOwner();

        if (!$owner->exists()) {
            return $revision === '';
        }

        return $this->getBuilderService()->isCurrentRevision($owner, $revision);
    }

    /**
     * The builder state posted with the form, or null when the builder was
     * not changed or is turned off.
     *
     * @return array{revision: string, steps: array<int, mixed>}|null
     * @throws UnexpectedValueException When the state is not valid builder JSON.
     */
    private function getBuilderState(): ?array
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $raw = $this->getOwner()->getField(WorkflowDefinitionBuilderExtension::STATE_FIELD);

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            $state = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('Visual builder state is not valid JSON', 0, $exception);
        }

        if (!is_array($state) || !is_array($state['steps'] ?? null)) {
            throw new UnexpectedValueException('Visual builder state has no steps');
        }

        return [
            'revision' => (string)($state['revision'] ?? ''),
            'steps' => array_values($state['steps']),
        ];
    }

    private function isEnabled(): bool
    {
        return Injector::inst()->get(WorkflowService::class)->isVisualBuilderEnabled();
    }

    private function getBuilderService(): WorkflowBuilderService
    {
        return Injector::inst()->get(WorkflowBuilderService::class);
    }
}
