<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Extensions;

use SilverStripe\Core\Extension;
use SilverStripe\ORM\DataObject;
use Symbiote\AdvancedWorkflow\Services\WorkflowApprovalService;

/**
 * Any record may be content a page owns, so writing or deleting one, on any
 * stage, makes the content signatures worked out so far out of date.
 *
 * @extends Extension<DataObject>
 */
class WorkflowApprovalCacheExtension extends Extension
{
    protected function onAfterWrite(): void
    {
        WorkflowApprovalService::reset();
    }

    protected function onAfterDelete(): void
    {
        WorkflowApprovalService::reset();
    }
}
