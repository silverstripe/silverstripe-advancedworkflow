<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests;

use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowDefinition;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowTransition;
use Symbiote\AdvancedWorkflow\Services\WorkflowBuilderService;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;

/**
 * Builds workflows the way the visual builder saves them, and runs them
 * through the engine.
 */
trait BuildsWorkflows
{
    /**
     * Review stages sharing one rejection path, the last approving to an end step.
     *
     * @param array<int, string> $stageTitles One review stage per title.
     */
    protected function createStagedDefinition(array $stageTitles, string $title = 'Staged review'): WorkflowDefinition
    {
        $definition = WorkflowDefinition::create(['Title' => $title]);
        $definition->write();

        Injector::inst()->get(WorkflowBuilderService::class)->saveSteps(
            $definition,
            $this->stagedSteps($stageTitles)
        );

        return $definition;
    }

    /**
     * The builder's steps for review stages that share one rejection path.
     *
     * @param array<int, string> $stageTitles
     * @return array<int, array<string, mixed>>
     */
    protected function stagedSteps(array $stageTitles): array
    {
        $steps = [];
        $count = count($stageTitles);

        foreach (array_values($stageTitles) as $index => $stageTitle) {
            $next = $index + 1 < $count ? 'new-review-' . ($index + 1) : 'new-end';
            $steps[] = $this->reviewStep('new-review-' . $index, $stageTitle, $next, 'new-cancel');
        }

        $steps[] = $this->builderStep('new-end', 'Approved', 'end');
        $steps[] = $this->builderStep('new-cancel', 'Reject changes', 'cancel');

        return $steps;
    }

    /**
     * @return array<string, mixed>
     */
    protected function reviewStep(string $id, string $title, string $approveTo, string $rejectTo): array
    {
        return $this->builderStep($id, $title, 'approval', [
            $this->builderTransition($approveTo, 'approve', 'Approve'),
            $this->builderTransition($rejectTo, 'reject', 'Reject'),
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $transitions
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function builderStep(
        string $id,
        string $title,
        string $type,
        array $transitions = [],
        array $config = []
    ): array {
        return [
            'id' => $id,
            'title' => $title,
            'type' => $type,
            'config' => $config,
            'transitions' => $transitions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function builderTransition(
        string $nextStepId,
        string $decision = 'none',
        string $title = 'Next',
        ?string $id = null
    ): array {
        return [
            'id' => $id,
            'title' => $title,
            'nextStepId' => $nextStepId,
            'decision' => $decision,
            'transitionType' => 'Active',
        ];
    }

    protected function startWorkflow(DataObject $target, WorkflowDefinition $definition): WorkflowInstance
    {
        $target = DataObject::get($target->ClassName)->byID($target->ID);
        Injector::inst()->get(WorkflowService::class)->startWorkflow($target, $definition->ID);

        return WorkflowInstance::get()
            ->filter('TargetID', $target->ID)
            ->sort('ID', 'DESC')
            ->first();
    }

    /**
     * Take the named transition out of the workflow's current step, as a
     * reviewer does from the panel.
     */
    protected function decide(
        WorkflowInstance $instance,
        string $transitionTitle,
        string $comment = ''
    ): WorkflowInstance {
        $instance = WorkflowInstance::get()->byID($instance->ID);
        $current = $instance->CurrentAction();
        $current->Comment = $comment;
        $current->write();

        $transition = WorkflowTransition::get()->filter([
            'ActionID' => $current->BaseActionID,
            'Title' => $transitionTitle,
        ])->first();
        $instance->performTransition($transition);

        return WorkflowInstance::get()->byID($instance->ID);
    }
}
