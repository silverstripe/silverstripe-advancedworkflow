<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Enum;

use Symbiote\AdvancedWorkflow\Actions\AssignUsersToWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\CancelWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\PublishItemWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\SetPropertyWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\SimpleApprovalWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\UnpublishItemWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;

/**
 * Maps a visual-builder step type to its concrete WorkflowAction subclass and
 * back. This is the single source of truth that lets the builder persist real,
 * executable action subclasses (rather than bare WorkflowAction records) and
 * reload them without losing their identity.
 */
enum WorkflowStepType: string
{
    case Approval = 'approval';
    case Notification = 'notification';
    case Publish = 'publish';
    case Unpublish = 'unpublish';
    case Assign = 'assign';
    case SetProperty = 'setproperty';
    case Cancel = 'cancel';
    // A plain WorkflowAction. With no outgoing transitions it ends the
    // workflow, which gives an approval's "approve" branch somewhere to go
    // when nothing else follows it.
    case End = 'end';

    /**
     * The concrete WorkflowAction subclass this step type persists as.
     *
     * @return class-string<WorkflowAction>
     */
    public function actionClass(): string
    {
        return match ($this) {
            WorkflowStepType::Approval => SimpleApprovalWorkflowAction::class,
            WorkflowStepType::Notification => NotifyUsersWorkflowAction::class,
            WorkflowStepType::Publish => PublishItemWorkflowAction::class,
            WorkflowStepType::Unpublish => UnpublishItemWorkflowAction::class,
            WorkflowStepType::Assign => AssignUsersToWorkflowAction::class,
            WorkflowStepType::SetProperty => SetPropertyWorkflowAction::class,
            WorkflowStepType::Cancel => CancelWorkflowAction::class,
            WorkflowStepType::End => WorkflowAction::class,
        };
    }

    /**
     * Whether this step assigns users/groups (has the many_many relations).
     */
    public function assignsUsers(): bool
    {
        return $this === WorkflowStepType::Assign;
    }

    /**
     * Resolve the builder step type for a stored WorkflowAction class. A plain
     * WorkflowAction is an End step. Other unknown subclasses fall back to
     * Approval so an unrecognised action is still represented (and never
     * silently dropped); saving keeps their class unless the type is changed.
     *
     * @param class-string<WorkflowAction>|string $className
     */
    public static function fromActionClass(string $className): WorkflowStepType
    {
        return WorkflowStepType::tryFromActionClass($className) ?? WorkflowStepType::Approval;
    }

    /**
     * The step type of a WorkflowAction class, or null for a project-specific
     * class that extends none of the known action classes.
     *
     * @param class-string<WorkflowAction>|string $className
     */
    public static function tryFromActionClass(string $className): ?WorkflowStepType
    {
        foreach (WorkflowStepType::cases() as $case) {
            if ($case->actionClass() === $className) {
                return $case;
            }
        }

        // Most specific base classes first, so project subclasses map to
        // their nearest known type.
        $bySpecificity = [
            WorkflowStepType::Assign,
            WorkflowStepType::Notification,
            WorkflowStepType::Publish,
            WorkflowStepType::Unpublish,
            WorkflowStepType::SetProperty,
            WorkflowStepType::Cancel,
            WorkflowStepType::Approval,
        ];

        foreach ($bySpecificity as $case) {
            if (is_a($className, $case->actionClass(), true)) {
                return $case;
            }
        }

        return null;
    }

    /**
     * Resolve a builder step type from its string value, defaulting to Approval
     * for empty or unknown values.
     */
    public static function fromValue(?string $type): WorkflowStepType
    {
        return WorkflowStepType::tryFrom((string)$type) ?? WorkflowStepType::Approval;
    }
}
