<?php

declare(strict_types=1);

namespace Symbiote\AdvancedWorkflow\Services;

use SilverStripe\Admin\LeftAndMain;
use SilverStripe\CMS\Controllers\CMSMain;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataList;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * The people and groups the visual builder may assign to steps or let through
 * transitions: CMS users only, the same set as Member::mapInCMSGroups().
 * Front-end members are never offered, so draft content is never emailed to
 * them through a step the builder set up.
 */
class WorkflowAssigneeService
{
    use Injectable;

    private const SEARCH_LIMIT = 30;

    /**
     * Groups whose members can use the CMS, for the builder's group picker.
     *
     * @return array<int, string> Group ID => title.
     */
    public function getGroupOptions(): array
    {
        $ids = $this->getCmsGroupIds();

        return $ids === [] ? [] : Group::get()->byIDs($ids)->sort('Title')->map('ID', 'Title')->toArray();
    }

    /**
     * CMS users whose name or email contains the term.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function searchMembers(string $term): array
    {
        $members = $this->getCmsMembers();
        $term = trim($term);

        if ($term !== '') {
            $members = $members->filterAny([
                'FirstName:PartialMatch' => $term,
                'Surname:PartialMatch' => $term,
                'Email:PartialMatch' => $term,
            ]);
        }

        $results = [];

        $members = $members
            ->sort(['FirstName' => 'ASC', 'Surname' => 'ASC'])
            ->limit(WorkflowAssigneeService::SEARCH_LIMIT);

        foreach ($members as $member) {
            $results[] = ['id' => (int)$member->ID, 'name' => $this->memberLabel($member)];
        }

        return $results;
    }

    /**
     * Labels for members that are already selected, so the picker can show
     * them without loading every member.
     *
     * @param array<int, mixed> $ids
     * @return array<int, string> Member ID => label.
     */
    public function getMemberLabels(array $ids): array
    {
        $ids = $this->toIdList($ids);

        if ($ids === []) {
            return [];
        }

        $labels = [];

        foreach (Member::get()->byIDs($ids) as $member) {
            $labels[(int)$member->ID] = $this->memberLabel($member);
        }

        return $labels;
    }

    /**
     * The submitted member IDs the builder may assign: CMS users, plus anyone
     * already assigned, so saving the builder never drops an existing
     * assignment made on the Main tab.
     *
     * @param array<int, mixed> $submitted
     * @param array<int, mixed> $alreadyAssigned
     * @return array<int, int>
     */
    public function filterMemberIds(array $submitted, array $alreadyAssigned = []): array
    {
        $submitted = $this->toIdList($submitted);

        if ($submitted === []) {
            return [];
        }

        $allowed = array_merge(
            $this->toIdList($this->getCmsMembers()->filter('ID', $submitted)->column('ID')),
            $this->toIdList($alreadyAssigned)
        );

        return array_values(array_intersect($submitted, $allowed));
    }

    /**
     * The submitted group IDs the builder may assign: CMS groups, plus any
     * already assigned.
     *
     * @param array<int, mixed> $submitted
     * @param array<int, mixed> $alreadyAssigned
     * @return array<int, int>
     */
    public function filterGroupIds(array $submitted, array $alreadyAssigned = []): array
    {
        $allowed = array_merge($this->getCmsGroupIds(), $this->toIdList($alreadyAssigned));

        return array_values(array_intersect($this->toIdList($submitted), $allowed));
    }

    /**
     * The email address is personal information, so it is shown only to
     * users who may view the member.
     */
    private function memberLabel(Member $member): string
    {
        $name = trim(($member->FirstName ?? '') . ' ' . ($member->Surname ?? ''));
        $email = $member->canView() ? (string)$member->Email : '';

        if ($name === '') {
            return $email !== ''
                ? $email
                : _t(__CLASS__ . '.MEMBER_NUMBER', 'Member #{id}', ['id' => $member->ID]);
        }

        return $email !== '' ? sprintf('%s (%s)', $name, $email) : $name;
    }

    /**
     * @return DataList<Member>
     */
    private function getCmsMembers(): DataList
    {
        $groupIds = $this->getCmsGroupIds();

        // An impossible ID keeps the list empty when no group can use the CMS.
        return Member::get()->filter('Groups.ID', $groupIds === [] ? [0] : $groupIds);
    }

    /**
     * @return array<int, int>
     */
    private function getCmsGroupIds(): array
    {
        $codes = array_unique(array_merge(
            ['ADMIN', 'CMS_ACCESS_AssetAdmin'],
            array_keys(CMSMain::singleton()->providePermissions() ?: LeftAndMain::singleton()->providePermissions())
        ));

        return $this->toIdList(Permission::get_groups_by_permission($codes)->column('ID'));
    }

    /**
     * @param array<int, mixed> $ids
     * @return array<int, int>
     */
    private function toIdList(array $ids): array
    {
        $ids = array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0);

        return array_values(array_unique($ids));
    }
}
