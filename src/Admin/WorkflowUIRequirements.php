<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Admin;

use SilverStripe\View\Requirements;

/**
 * The scripts, styles and translations of the workflow status panel and the
 * visual builder. They are required by the forms that show them, so other
 * CMS screens don't load them; the CMS fetches them with the form when it
 * loads the form by AJAX.
 */
final class WorkflowUIRequirements
{
    private const MODULE = 'symbiote/silverstripe-advancedworkflow';

    public static function load(): void
    {
        Requirements::add_i18n_javascript(WorkflowUIRequirements::MODULE . ':client/lang');
        Requirements::javascript(WorkflowUIRequirements::MODULE . ':client/dist/js/workflow-ui.js');
        Requirements::css(WorkflowUIRequirements::MODULE . ':client/dist/styles/workflow-ui.css');
    }
}
