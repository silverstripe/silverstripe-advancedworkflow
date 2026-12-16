<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Enum;

/**
 * What following a transition means for the content under review, stored on
 * WorkflowTransition.Decision.
 *
 * Automatic transitions are classified from where they lead (see
 * WorkflowGraph::decisionFor()); the other cases are set explicitly by the
 * visual builder or by an editor on the transition's own edit form.
 */
enum WorkflowTransitionDecision: int
{
    case Automatic = 0;
    case Approve = 1;
    case Reject = 2;
    case Neither = 3;

    public static function fromStored(mixed $value): WorkflowTransitionDecision
    {
        return WorkflowTransitionDecision::tryFrom((int)$value) ?? WorkflowTransitionDecision::Automatic;
    }

    /**
     * The value the builder sends for an explicit decision; Automatic is never
     * sent, because the builder always decides.
     */
    public static function fromClientValue(mixed $value): ?WorkflowTransitionDecision
    {
        return match ($value) {
            'approve' => WorkflowTransitionDecision::Approve,
            'reject' => WorkflowTransitionDecision::Reject,
            'none' => WorkflowTransitionDecision::Neither,
            default => null,
        };
    }

    public function clientValue(): string
    {
        return match ($this) {
            WorkflowTransitionDecision::Approve => 'approve',
            WorkflowTransitionDecision::Reject => 'reject',
            WorkflowTransitionDecision::Neither, WorkflowTransitionDecision::Automatic => 'none',
        };
    }

    public function label(): string
    {
        return match ($this) {
            WorkflowTransitionDecision::Automatic => _t(
                __CLASS__ . '.AUTOMATIC',
                'Work it out from where the transition leads'
            ),
            WorkflowTransitionDecision::Approve => _t(__CLASS__ . '.APPROVE', 'Approves the content'),
            WorkflowTransitionDecision::Reject => _t(__CLASS__ . '.REJECT', 'Rejects the content'),
            WorkflowTransitionDecision::Neither => _t(__CLASS__ . '.NEITHER', 'Neither approves nor rejects'),
        };
    }

    /**
     * @return array<int, string> Stored value => label, for a dropdown.
     */
    public static function options(): array
    {
        $options = [];

        foreach (WorkflowTransitionDecision::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
