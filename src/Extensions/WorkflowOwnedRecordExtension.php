<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Extensions;

use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use Symbiote\AdvancedWorkflow\Services\WorkflowService;

/**
 * Records owned by a page that shows the workflow status panel, such as
 * elemental blocks, can be published on their own. Their own permissions
 * would let anyone who can edit them publish edits that no workflow
 * approved, so publishing them also needs permission to publish the page.
 *
 * @extends Extension<DataObject>
 */
class WorkflowOwnedRecordExtension extends Extension
{
    /**
     * @return bool|null false when an owning page may not be published by the
     *     member; null to leave the decision to the record's own rules.
     */
    protected function extendCanPublish(?Member $member = null): ?bool
    {
        $service = Injector::inst()->get(WorkflowService::class);
        $owner = $this->getOwner();

        if (!$service->isWorkflowPanelEnabled() || !$owner->isInDB() || !$owner->hasMethod('findOwners')) {
            return null;
        }

        foreach ($owner->findOwners() as $record) {
            if ($service->rendersWorkflowPanelFor($record) && !$record->canPublish($member)) {
                return false;
            }
        }

        return null;
    }
}
