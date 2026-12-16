<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Tests\Services\WorkflowStatusServiceTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Model\List\ArrayList;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowActionInstance;

/**
 * Hides transitions titled "Hidden", as a site might through the
 * updateValidTransitions hook.
 *
 * @extends Extension<WorkflowActionInstance>
 */
class HideTransitionExtension extends Extension implements TestOnly
{
    public const HIDDEN_TITLE = 'Hidden';

    protected function updateValidTransitions(ArrayList $transitions): void
    {
        foreach ($transitions->filter('Title', HideTransitionExtension::HIDDEN_TITLE) as $transition) {
            $transitions->remove($transition);
        }
    }
}
