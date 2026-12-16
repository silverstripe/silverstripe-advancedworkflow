<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Services;

use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Resettable;
use SilverStripe\ORM\DataObject;
use SilverStripe\Versioned\Versioned;
use Symbiote\AdvancedWorkflow\DataObjects\WorkflowInstance;
use Symbiote\AdvancedWorkflow\Enum\WorkflowOutcome;

/**
 * Records how a workflow ended and which content it approved, and answers
 * whether a record's current content is covered by an approval.
 *
 * Approval covers the record and everything it owns (for example elemental
 * blocks and linked files). When a workflow approves content, a signature of
 * that content's field values is stored. Publishing copies content without
 * changing it, so the signature still matches afterwards; any edit, addition
 * or removal of owned content changes it and so needs a new approval.
 */
class WorkflowApprovalService implements Resettable
{
    use Configurable;
    use Injectable;

    private const SIGNATURE_ALGORITHM = 'sha256';

    private const BACKFILL_BATCH_SIZE = 100;

    /**
     * Fields left out of the content signature: bookkeeping that changes when
     * content is written or published without the content itself changing.
     *
     * @var array<int, string>
     */
    private static array $signature_ignored_fields = [
        'ID',
        'Version',
        'LastEdited',
        'Created',
        'PublishOnDate',
        'UnPublishOnDate',
        'DesiredPublishDate',
        'DesiredUnPublishDate',
        'PublishJobID',
        'UnPublishJobID',
        'AllowEmbargoedEditing',
    ];

    /**
     * Fields left out for the approved record itself but not for what it owns:
     * a page's Sort is its place in the site tree, which publishing can set,
     * while a block's Sort is the order of the page's content.
     *
     * @var array<int, string>
     */
    private static array $record_signature_ignored_fields = [
        'Sort',
    ];

    /**
     * Most recent completed workflow of each record, keyed by base class and ID.
     * Building an edit form checks canPublish() several times, and each check
     * would otherwise look the workflow up again. Writing or deleting any
     * workflow instance clears it.
     *
     * @var array<string, WorkflowInstance|null>
     */
    protected static array $latestCompletedWorkflows = [];

    /**
     * Content signatures worked out so far, keyed by base class, ID and stage.
     * Each one reads the record and everything it owns, and an edit form asks
     * for it several times. Writing or deleting any record clears it
     * (WorkflowApprovalCacheExtension), since the record may be owned content.
     *
     * @var array<string, string>
     */
    protected static array $signatures = [];

    /**
     * Forget the completed workflows and signatures looked up so far.
     */
    public static function reset(): void
    {
        WorkflowApprovalService::$latestCompletedWorkflows = [];
        WorkflowApprovalService::$signatures = [];
    }

    /**
     * Store the outcome and, for an approval, the content signature on a
     * workflow that has just completed. The caller writes the instance.
     */
    public function recordOutcome(WorkflowInstance $instance): void
    {
        $outcome = $this->getDecisionService()->getOutcome($instance);
        $instance->Outcome = $outcome->value;
        $instance->ContentSignature = '';

        if ($outcome !== WorkflowOutcome::Approved) {
            return;
        }

        $target = $instance->getTarget();

        if ($target instanceof DataObject && $target->exists()) {
            $instance->ContentSignature = $this->contentSignature($target);
        }
    }

    public function getOutcome(WorkflowInstance $instance): WorkflowOutcome
    {
        return WorkflowOutcome::fromStored($instance->Outcome);
    }

    /**
     * Record outcomes for completed workflows that finished before outcomes
     * were stored. Their content is not signed, because it may have changed
     * since, so a past approval never opens publishing.
     *
     * @return int The number of workflows updated.
     */
    public function backfillOutcomes(): int
    {
        $updated = 0;
        // Old workflows share a handful of definitions, so each is read once.
        $graphs = [];

        do {
            $instances = WorkflowInstance::get()
                ->filter([
                    'WorkflowStatus' => WorkflowInstance::STATUS_COMPLETE,
                    'Outcome' => WorkflowOutcome::Pending->value,
                ])
                ->limit(WorkflowApprovalService::BACKFILL_BATCH_SIZE)
                ->toArray();

            foreach ($instances as $instance) {
                $definitionId = (int)$instance->DefinitionID;
                if (!array_key_exists($definitionId, $graphs)) {
                    $graphs[$definitionId] = $this->getDecisionService()->graphFor($instance);
                }

                $outcome = $graphs[$definitionId] instanceof WorkflowGraph
                    ? $this->getDecisionService()->getOutcome($instance, $graphs[$definitionId])
                    : WorkflowOutcome::Undecided;
                $instance->Outcome = $outcome->value;
                $instance->ContentSignature = '';
                $instance->write();
                $updated++;
            }
        } while (count($instances) === WorkflowApprovalService::BACKFILL_BATCH_SIZE);

        return $updated;
    }

    /**
     * True when the record's most recent completed workflow approved it and
     * neither the record nor anything it owns has changed since.
     */
    public function isCurrentContentApproved(DataObject $record): bool
    {
        return $this->matchesApprovedSignature($record, Versioned::DRAFT);
    }

    /**
     * True when the published record and everything it owns is exactly the
     * content its most recent completed workflow approved.
     */
    public function isApprovedContentPublished(DataObject $record): bool
    {
        if (!$record->hasExtension(Versioned::class)) {
            return false;
        }

        return $this->matchesApprovedSignature($record, Versioned::LIVE);
    }

    /**
     * A hash of the field values of the record and everything it owns,
     * recursively, as they are on the given stage.
     */
    public function contentSignature(DataObject $record, string $stage = Versioned::DRAFT): string
    {
        $key = $record->baseClass() . '#' . $record->ID . '#' . $stage;

        if (!$record->isInDB()) {
            return $this->buildContentSignature($record, $stage);
        }

        if (!array_key_exists($key, WorkflowApprovalService::$signatures)) {
            WorkflowApprovalService::$signatures[$key] = $this->buildContentSignature($record, $stage);
        }

        return WorkflowApprovalService::$signatures[$key];
    }

    private function buildContentSignature(DataObject $record, string $stage): string
    {
        $parts = Versioned::withVersionedMode(function () use ($record, $stage): array {
            Versioned::set_stage($stage);
            $staged = $this->stagedRecord($record, $stage);

            if (!$staged instanceof DataObject) {
                return [];
            }

            $parts = [$this->signaturePart($staged, static::config()->get('record_signature_ignored_fields') ?: [])];

            if ($staged->hasMethod('findOwned')) {
                foreach ($staged->findOwned(true) as $owned) {
                    $parts[] = $this->signaturePart($owned);
                }
            }

            return $parts;
        });

        $parts = array_values(array_unique($parts));
        sort($parts);

        return hash(WorkflowApprovalService::SIGNATURE_ALGORITHM, implode('|', $parts));
    }

    private function matchesApprovedSignature(DataObject $record, string $stage): bool
    {
        if (!$record->exists()) {
            return false;
        }

        $latest = $this->getLatestCompletedWorkflow($record);

        if (!$latest instanceof WorkflowInstance || $this->getOutcome($latest) !== WorkflowOutcome::Approved) {
            return false;
        }

        $signature = (string)$latest->ContentSignature;

        return $signature !== '' && hash_equals($signature, $this->contentSignature($record, $stage));
    }

    private function getLatestCompletedWorkflow(DataObject $record): ?WorkflowInstance
    {
        $key = $record->baseClass() . '#' . $record->ID;

        if (!array_key_exists($key, WorkflowApprovalService::$latestCompletedWorkflows)) {
            WorkflowApprovalService::$latestCompletedWorkflows[$key] = WorkflowInstance::get()
                ->filter([
                    'TargetClass' => array_values(ClassInfo::ancestry($record->ClassName)),
                    'TargetID' => $record->ID,
                    'WorkflowStatus' => WorkflowInstance::STATUS_COMPLETE,
                ])
                ->sort('ID', 'DESC')
                ->first();
        }

        return WorkflowApprovalService::$latestCompletedWorkflows[$key];
    }

    private function stagedRecord(DataObject $record, string $stage): ?DataObject
    {
        // Always read back from the database, so in-memory values (an int where
        // the database returns a string) never change the signature.
        $staged = $record->hasExtension(Versioned::class)
            ? Versioned::get_by_stage($record->ClassName, $stage)->byID($record->ID)
            : DataObject::get($record->ClassName)->byID($record->ID);

        return $staged instanceof DataObject ? $staged : null;
    }

    /**
     * @param array<int, string> $alsoIgnored
     */
    private function signaturePart(DataObject $object, array $alsoIgnored = []): string
    {
        $ignored = array_flip(array_merge(static::config()->get('signature_ignored_fields') ?: [], $alsoIgnored));
        $values = [];

        foreach (array_keys(DataObject::getSchema()->databaseFields($object->ClassName)) as $field) {
            if (!isset($ignored[$field])) {
                $values[$field] = $object->getField($field);
            }
        }

        ksort($values);

        return sprintf(
            '%s#%d#%s',
            $object->baseClass(),
            $object->ID,
            hash(WorkflowApprovalService::SIGNATURE_ALGORITHM, serialize($values))
        );
    }

    private function getDecisionService(): WorkflowDecisionService
    {
        return Injector::inst()->get(WorkflowDecisionService::class);
    }
}
