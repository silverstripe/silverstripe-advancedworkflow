<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Enum;

use SilverStripe\Dev\SapphireTest;
use Symbiote\AdvancedWorkflow\Actions\AssignUsersToWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\CancelWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\NotifyUsersWorkflowAction;
use Symbiote\AdvancedWorkflow\Actions\SimpleApprovalWorkflowAction;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowAction;
use Symbiote\AdvancedWorkflow\Enum\WorkflowStepType;
use Symbiote\AdvancedWorkflow\Tests\Services\WorkflowBuilderServiceTest\CustomNotifyAction;

class WorkflowStepTypeTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testEveryTypeMapsToItsActionClassAndBack(): void
    {
        foreach (WorkflowStepType::cases() as $type) {
            $this->assertTrue(is_a($type->actionClass(), WorkflowAction::class, true), $type->value);
            $this->assertSame($type, WorkflowStepType::fromActionClass($type->actionClass()), $type->value);
        }
    }

    public function testPlainActionIsAnEndStep(): void
    {
        $this->assertSame(WorkflowStepType::End, WorkflowStepType::tryFromActionClass(WorkflowAction::class));
    }

    public function testSubclassMapsToItsNearestKnownType(): void
    {
        $this->assertSame(WorkflowStepType::Notification, WorkflowStepType::fromActionClass(CustomNotifyAction::class));
    }

    public function testUnknownSubclassHasNoStrictTypeButIsShownAsAnApproval(): void
    {
        $unknown = get_class(new class extends WorkflowAction {
        });

        $this->assertNull(WorkflowStepType::tryFromActionClass($unknown));
        $this->assertSame(WorkflowStepType::Approval, WorkflowStepType::fromActionClass($unknown));
    }

    public function testFromValueDefaultsToApproval(): void
    {
        $this->assertSame(WorkflowStepType::Cancel, WorkflowStepType::fromValue('cancel'));
        $this->assertSame(WorkflowStepType::Approval, WorkflowStepType::fromValue('unknown'));
        $this->assertSame(WorkflowStepType::Approval, WorkflowStepType::fromValue(null));
    }

    public function testOnlyAssignStepsAssignUsers(): void
    {
        $assigning = array_filter(
            WorkflowStepType::cases(),
            static fn (WorkflowStepType $type): bool => $type->assignsUsers()
        );

        $this->assertSame([WorkflowStepType::Assign], array_values($assigning));
        $this->assertSame(AssignUsersToWorkflowAction::class, WorkflowStepType::Assign->actionClass());
        $this->assertSame(SimpleApprovalWorkflowAction::class, WorkflowStepType::Approval->actionClass());
        $this->assertSame(NotifyUsersWorkflowAction::class, WorkflowStepType::Notification->actionClass());
        $this->assertSame(CancelWorkflowAction::class, WorkflowStepType::Cancel->actionClass());
    }
}
