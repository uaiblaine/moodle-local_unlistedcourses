<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Course discoverability - Tests for the category discoverability preview
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_unlistedcourses\output;

use local_unlistedcourses\category_discoverability;
use local_unlistedcourses\discoverability;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for the "who sees this category" preview shown on the editing page.
 *
 * Every export goes through a fresh \moodle_page built for the category being
 * previewed, never the shared global $PAGE: moodle_page::set_context() emits a
 * debugging notice when a category context is replaced by a different one, and
 * several tests here export two or more categories in one run.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(category_preview::class)]
final class category_preview_test extends \advanced_testcase {
    /**
     * Reset the plugin's request caches between tests.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        category_discoverability::reset_caches();
    }

    /**
     * A manager at a category.
     *
     * @param \core_course_category $category The category.
     * @return \stdClass The user.
     */
    private function create_manager(\core_course_category $category): \stdClass {
        return $this->assign_role_user('manager', $category->id);
    }

    /**
     * A new user, assigned a role by shortname at a category's context.
     *
     * @param string $shortname The role's shortname.
     * @param int $categoryid The category id.
     * @return \stdClass The user.
     */
    private function assign_role_user(string $shortname, int $categoryid): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $this->assign_role($shortname, (int) $user->id, \core\context\coursecat::instance($categoryid));
        return $user;
    }

    /**
     * Assign a role, by shortname, to a user in a context.
     *
     * @param string $shortname The role's shortname.
     * @param int $userid The user id.
     * @param \context $context The context to assign the role in.
     * @return void
     */
    private function assign_role(string $shortname, int $userid, \context $context): void {
        global $DB;

        $roleid = $DB->get_field('role', 'id', ['shortname' => $shortname]);
        role_assign($roleid, $userid, $context->id);
    }

    /**
     * Create a cohort at the given context.
     *
     * @param \context $context The cohort's context.
     * @param string $name The cohort's name.
     * @return \stdClass The cohort record.
     */
    private function create_cohort_at(\context $context, string $name = 'Cohort'): \stdClass {
        return $this->getDataGenerator()->create_cohort([
            'contextid' => $context->id,
            'name' => $name,
        ]);
    }

    /**
     * Add a user to a cohort.
     *
     * @param int $cohortid The cohort id.
     * @param int $userid The user id.
     * @return void
     */
    private function add_to_cohort(int $cohortid, int $userid): void {
        global $CFG;

        require_once($CFG->dirroot . '/cohort/lib.php');
        cohort_add_member($cohortid, $userid);
    }

    /**
     * Export the preview for a category, against its own fresh page.
     *
     * @param \core_course_category $category The category.
     * @param \core\context\coursecat $context The category's context.
     * @return array The exported template context.
     */
    private function export(\core_course_category $category, \core\context\coursecat $context): array {
        $page = new \moodle_page();
        $page->set_url('/local/unlistedcourses/category.php', ['id' => $category->id]);
        $page->set_context($context);

        return (new category_preview($category, $context))->export_for_template($page->get_renderer('core'));
    }

    /**
     * 'state' and 'unlisted' follow the category's own row.
     *
     * @return void
     */
    public function test_state_and_unlisted_reflect_the_categorys_own_row(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $context = \core\context\coursecat::instance($category->id);

        $data = $this->export($category, $context);
        $this->assertSame(category_discoverability::STATE_DEFAULT, $data['state']);
        $this->assertFalse($data['unlisted']);

        category_discoverability::set_state((int) $category->id, category_discoverability::STATE_UNLISTED);
        $data = $this->export($category, $context);
        $this->assertSame(category_discoverability::STATE_UNLISTED, $data['state']);
        $this->assertTrue($data['unlisted']);
    }

    /**
     * 'ancestorunlisted' follows an unlisted ancestor, and excludes the category's own row.
     *
     * @return void
     */
    public function test_ancestorunlisted_follows_an_unlisted_ancestor_and_excludes_self(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $childcontext = \core\context\coursecat::instance($child->id);
        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_UNLISTED);

        $data = $this->export($child, $childcontext);
        $this->assertTrue($data['ancestorunlisted']);
        $this->assertFalse($data['unlisted'], 'The child itself must not read as unlisted through its own row.');

        // Control: the child's own row is unlisted, but it no longer has an unlisted ancestor.
        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_DEFAULT);
        category_discoverability::set_state((int) $child->id, category_discoverability::STATE_UNLISTED);
        $data = $this->export($child, $childcontext);
        $this->assertFalse($data['ancestorunlisted'], 'A category is not its own ancestor.');
        $this->assertTrue($data['unlisted']);
    }

    /**
     * Only cohorts whose context is the category's own are exported; a system cohort and a
     * parent-category cohort are both excluded.
     *
     * @return void
     */
    public function test_only_cohorts_at_this_categorys_own_context_are_exported(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $category = $generator->create_category(['parent' => $parent->id]);
        $context = \core\context\coursecat::instance($category->id);

        $this->create_cohort_at(\core\context\system::instance(), 'System cohort');
        $this->create_cohort_at(\core\context\coursecat::instance($parent->id), 'Parent cohort');
        $this->create_cohort_at($context, 'Own cohort');

        $data = $this->export($category, $context);

        $this->assertSame(['Own cohort'], array_column($data['cohorts'], 'name'));
        $this->assertTrue($data['hascohorts']);
        $this->assertSame(
            (new \moodle_url('/cohort/index.php', ['contextid' => $context->id]))->out(false),
            $data['cohortsurl']
        );
    }

    /**
     * With no cohort defined at the category, the preview says so plainly.
     *
     * @return void
     */
    public function test_hascohorts_is_false_with_no_cohort_defined(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $context = \core\context\coursecat::instance($category->id);

        $data = $this->export($category, $context);
        $this->assertFalse($data['hascohorts']);
        $this->assertSame([], $data['cohorts']);
    }

    /**
     * Each cohort's member count is right, an empty cohort included.
     *
     * @return void
     */
    public function test_member_counts_are_right(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $category = $generator->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $populated = $this->create_cohort_at($context, 'Members here');
        $this->add_to_cohort((int) $populated->id, (int) $generator->create_user()->id);
        $this->add_to_cohort((int) $populated->id, (int) $generator->create_user()->id);
        $this->create_cohort_at($context, 'Empty cohort');

        $data = $this->export($category, $context);
        $byname = array_combine(array_column($data['cohorts'], 'name'), array_column($data['cohorts'], 'members'));

        $this->assertSame(2, $byname['Members here']);
        $this->assertSame(0, $byname['Empty cohort']);
    }

    /**
     * More cohorts than fit on one page are truncated, and 'cohortsmore' says how many were left out.
     *
     * @return void
     */
    public function test_more_than_a_page_of_cohorts_yields_cohortsmore(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $context = \core\context\coursecat::instance($category->id);

        // One more cohort than fits on a page.
        for ($i = 1; $i <= category_preview::PERPAGE + 1; $i++) {
            $this->create_cohort_at($context, sprintf('Cohort %03d', $i));
        }

        $data = $this->export($category, $context);
        $this->assertCount(category_preview::PERPAGE, $data['cohorts'], 'The listing must stop at the page size.');
        $this->assertSame(1, $data['cohortsmore']);
    }

    /**
     * Without moodle/cohort:view, no cohort is named or listed.
     * A manager, who holds it by default, gets the same category's cohorts back.
     *
     * @return void
     */
    public function test_cohorts_are_hidden_without_the_cohort_view_capability(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $this->setAdminUser();
        $category = $generator->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $this->create_cohort_at($context, 'Hidden from the viewer');

        // A bespoke role holding the manage capability, but never moodle/cohort:view.
        $roleid = $generator->create_role();
        assign_capability(
            category_discoverability::CAPABILITY_MANAGE,
            CAP_ALLOW,
            $roleid,
            \core\context\system::instance()->id
        );
        $limited = $generator->create_user();
        role_assign($roleid, $limited->id, $context->id);
        $this->assertFalse(
            has_capability('moodle/cohort:view', $context, $limited),
            'Precondition: the bespoke role must not carry moodle/cohort:view.'
        );

        $this->setUser($limited);
        $data = $this->export($category, $context);
        $this->assertFalse($data['cohortsviewable']);
        $this->assertSame([], $data['cohorts'], 'No cohort may be named to a viewer without moodle/cohort:view.');

        // Control: a manager, who holds moodle/cohort:view by default, sees the same category's cohorts.
        $this->setUser($this->create_manager($category));
        $data = $this->export($category, $context);
        $this->assertTrue($data['cohortsviewable']);
        $this->assertNotEmpty($data['cohorts']);
    }

    /**
     * A cohort named with a bare ampersand exports the plain spelling: the template
     * double-stashes the name.
     *
     * @return void
     */
    public function test_a_cohort_named_with_an_ampersand_exports_the_plain_spelling(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $this->create_cohort_at($context, 'A & B');

        $data = $this->export($category, $context);
        $names = array_column($data['cohorts'], 'name');

        $this->assertContains('A & B', $names);
        $this->assertNotContains('A &amp; B', $names);
    }

    /**
     * 'roleholders' counts a role at the category itself and at an ancestor category, but
     * never a role at a course inside it.
     *
     * @return void
     */
    public function test_roleholders_counts_the_path_but_not_a_course_inside(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $category = $generator->create_category(['parent' => $parent->id]);
        $context = \core\context\coursecat::instance($category->id);
        $course = $generator->create_course(['category' => $category->id]);

        $this->assign_role_user('manager', (int) $parent->id);
        $this->assign_role('teacher', (int) $generator->create_user()->id, $context);
        $this->assign_role('editingteacher', (int) $generator->create_user()->id, \core\context\course::instance($course->id));

        $data = $this->export($category, $context);
        $this->assertSame(
            2,
            $data['roleholders'],
            'A role at an ancestor category and at the category itself must both count; a course role must not.'
        );
    }

    /**
     * 'visiblecount' is the distinct union of cohort members and role holders: a user who is
     * both counts once.
     *
     * @return void
     */
    public function test_visiblecount_is_the_distinct_union_of_members_and_role_holders(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $category = $generator->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $cohort = $this->create_cohort_at($context, 'Members');

        $both = $generator->create_user();
        $this->add_to_cohort((int) $cohort->id, (int) $both->id);
        $this->assign_role('manager', (int) $both->id, $context);

        $onlymember = $generator->create_user();
        $this->add_to_cohort((int) $cohort->id, (int) $onlymember->id);

        $onlyrole = $generator->create_user();
        $this->assign_role('editingteacher', (int) $onlyrole->id, $context);

        $data = $this->export($category, $context);

        /* Summing the two sources instead of taking their union would read 4 here (2
           members + 2 role holders): the assertion below is the one that tells them apart. */
        $this->assertSame(3, $data['visiblecount']);
    }

    /**
     * With a category above this one unlisted too, 'visiblecount' is the intersection of
     * the two eligible sets - the quantifier category_access applies - and the "visible
     * to nobody" warning follows that number rather than this category's own set.
     *
     * @return void
     */
    public function test_visiblecount_intersects_an_unlisted_ancestors_own_term(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $parentcontext = \core\context\coursecat::instance($parent->id);
        $childcontext = \core\context\coursecat::instance($child->id);

        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_UNLISTED);
        category_discoverability::set_state((int) $child->id, category_discoverability::STATE_UNLISTED);

        $parentcohort = $this->create_cohort_at($parentcontext, 'Above');
        $childcohort = $this->create_cohort_at($childcontext, 'Here');

        // In the child's cohort only: the parent still withholds the whole subtree from them.
        $onlyhere = $generator->create_user();
        $this->add_to_cohort((int) $childcohort->id, (int) $onlyhere->id);

        // In the parent's cohort only: the child names nothing to them either.
        $onlyabove = $generator->create_user();
        $this->add_to_cohort((int) $parentcohort->id, (int) $onlyabove->id);

        $data = $this->export($child, $childcontext);
        $this->assertTrue($data['ancestorunlisted'], 'Precondition: the compound arrangement, not a lone unlisted category.');
        $this->assertSame(
            0,
            $data['visiblecount'],
            'Satisfying one unlisted category on the path is not satisfying the path.'
        );
        $this->assertTrue($data['nobodywarning'], 'Nobody satisfies both categories, so the warning must fire.');

        // Control: one person in both cohorts is counted, and clears the warning.
        $both = $generator->create_user();
        $this->add_to_cohort((int) $parentcohort->id, (int) $both->id);
        $this->add_to_cohort((int) $childcohort->id, (int) $both->id);

        $data = $this->export($child, $childcontext);
        $this->assertSame(1, $data['visiblecount']);
        $this->assertFalse($data['nobodywarning'], 'A person eligible for both categories clears the warning.');

        /* Control: a role at the unlisted ancestor satisfies both terms at once - the
           parent's own, and the child's, whose path includes the parent - so this raises
           the count by one person rather than by none. */
        $this->assign_role('manager', (int) $generator->create_user()->id, $parentcontext);
        $this->assertSame(2, $this->export($child, $childcontext)['visiblecount']);
    }

    /**
     * A member of two cohorts at the category is one person, in the headline as in neither cohort's own count.
     *
     * @return void
     */
    public function test_a_member_of_two_cohorts_counts_once(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $category = $generator->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $first = $this->create_cohort_at($context, 'First');
        $second = $this->create_cohort_at($context, 'Second');
        $both = $generator->create_user();
        $this->add_to_cohort((int) $first->id, (int) $both->id);
        $this->add_to_cohort((int) $second->id, (int) $both->id);
        $this->add_to_cohort((int) $first->id, (int) $generator->create_user()->id);

        $data = $this->export($category, $context);
        $members = array_column($data['cohorts'], 'members', 'name');
        $this->assertSame(['First' => 2, 'Second' => 1], $members, 'Each cohort counts its own members.');
        $this->assertSame(2, $data['visiblecount'], 'Summing the cohorts would read 3.');
    }

    /**
     * Somebody holding roles at two categories on the path is one role holder.
     *
     * @return void
     */
    public function test_roles_at_two_categories_on_the_path_make_one_role_holder(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $category = $generator->create_category(['parent' => $parent->id]);
        $context = \core\context\coursecat::instance($category->id);
        $twice = $generator->create_user();
        $this->assign_role('manager', (int) $twice->id, \core\context\coursecat::instance($parent->id));
        $this->assign_role('editingteacher', (int) $twice->id, $context);
        $this->assign_role_user('teacher', (int) $category->id);

        $data = $this->export($category, $context);
        $this->assertSame(2, $data['roleholders'], 'Counting the assignments would read 3.');
        $this->assertSame(2, $data['visiblecount']);
    }

    /**
     * A role held below an unlisted ancestor does not open it, so it does not count towards this category.
     *
     * The child's own term admits a role at the child, but the parent's term reads the path only up to
     * the parent: that person is reached here and withheld above.
     *
     * @return void
     */
    public function test_a_role_below_an_unlisted_ancestor_is_not_counted(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $childcontext = \core\context\coursecat::instance($child->id);
        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_UNLISTED);
        category_discoverability::set_state((int) $child->id, category_discoverability::STATE_UNLISTED);

        $this->assign_role_user('teacher', (int) $child->id);
        $data = $this->export($child, $childcontext);
        $this->assertSame(1, $data['roleholders'], 'Precondition: the role at the child is on the child\'s path.');
        $this->assertSame(0, $data['visiblecount'], 'A role below the unlisted parent opens nothing there.');

        // Control: a role at the parent satisfies both terms.
        $this->assign_role_user('teacher', (int) $parent->id);
        $this->assertSame(1, $this->export($child, $childcontext)['visiblecount']);
    }

    /**
     * With no cohort and no role anywhere on the path, every figure is zero, unlisted ancestor or not.
     *
     * @return void
     */
    public function test_no_cohort_and_no_role_count_nobody(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $childcontext = \core\context\coursecat::instance($child->id);
        category_discoverability::set_state((int) $child->id, category_discoverability::STATE_UNLISTED);

        $data = $this->export($child, $childcontext);
        $this->assertSame([0, 0, []], [$data['roleholders'], $data['visiblecount'], $data['cohorts']]);
        $this->assertTrue($data['nobodywarning']);

        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_UNLISTED);
        $data = $this->export($child, $childcontext);
        $this->assertTrue($data['ancestorunlisted'], 'Precondition: the ancestor term is read too.');
        $this->assertSame([0, 0], [$data['roleholders'], $data['visiblecount']]);

        // Control: one member of both cohorts is counted through the same statements.
        $person = $generator->create_user();
        $this->add_to_cohort((int) $this->create_cohort_at($childcontext, 'Here')->id, (int) $person->id);
        $parentcohort = $this->create_cohort_at(\core\context\coursecat::instance($parent->id), 'Above');
        $this->add_to_cohort((int) $parentcohort->id, (int) $person->id);
        $this->assertSame(1, $this->export($child, $childcontext)['visiblecount']);
    }

    /**
     * The figures cost the same statements for two eligible people and for forty.
     *
     * Each export runs once to warm the context and string caches before the metered one, with the
     * plugin's request memos reset in between, so both meters read the same work.
     *
     * @return void
     */
    public function test_the_figures_cost_the_same_statements_for_two_people_and_for_forty(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $parentcontext = \core\context\coursecat::instance($parent->id);
        $childcontext = \core\context\coursecat::instance($child->id);
        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_UNLISTED);
        category_discoverability::set_state((int) $child->id, category_discoverability::STATE_UNLISTED);
        $above = $this->create_cohort_at($parentcontext, 'Above');
        $here = $this->create_cohort_at($childcontext, 'Here');
        $add = function (int $count) use ($generator, $above, $here, $childcontext): void {
            for ($i = 0; $i < $count; $i++) {
                $user = $generator->create_user();
                $this->add_to_cohort((int) $above->id, (int) $user->id);
                $this->add_to_cohort((int) $here->id, (int) $user->id);
                $this->assign_role('teacher', (int) $user->id, $childcontext);
            }
        };
        $metered = function () use ($child, $childcontext, $DB): array {
            $this->export($child, $childcontext);
            category_discoverability::reset_caches();
            $before = $DB->perf_get_reads();
            $data = $this->export($child, $childcontext);
            return [$data, $DB->perf_get_reads() - $before];
        };

        $add(2);
        [$small, $smallreads] = $metered();
        $add(38);
        [$large, $largereads] = $metered();

        $this->assertSame([2, 2], [$small['visiblecount'], $small['roleholders']], 'Precondition: the small set is counted.');
        $this->assertSame([40, 40], [$large['visiblecount'], $large['roleholders']], 'Precondition: the large set is counted.');
        $this->assertSame($smallreads, $largereads, 'The figures must not cost more statements for more people.');
    }

    /**
     * 'nobodywarning' is true only while the category is unlisted and nobody besides staff
     * would see it; a member clears it, and a listed category never shows it at all.
     *
     * @return void
     */
    public function test_nobodywarning_follows_unlisted_state_and_membership(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $category = $generator->create_category();
        $context = \core\context\coursecat::instance($category->id);

        // Listed, with nobody eligible: never a warning, whatever the membership would be.
        $this->assertFalse($this->export($category, $context)['nobodywarning'], 'A listed category never warns.');

        // Unlisted, with nobody eligible: warns.
        category_discoverability::set_state((int) $category->id, category_discoverability::STATE_UNLISTED);
        $this->assertTrue(
            $this->export($category, $context)['nobodywarning'],
            'Unlisted and visible to nobody besides staff must warn.'
        );

        // Control: a single cohort member is enough to clear the warning.
        $cohort = $this->create_cohort_at($context, 'One member');
        $this->add_to_cohort((int) $cohort->id, (int) $generator->create_user()->id);
        $this->assertFalse($this->export($category, $context)['nobodywarning'], 'A member must clear the warning.');
    }

    /**
     * 'themewarning' follows the site's allowcategorythemes setting.
     *
     * @return void
     */
    public function test_themewarning_follows_allowcategorythemes(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $context = \core\context\coursecat::instance($category->id);

        set_config('allowcategorythemes', 0);
        $this->assertFalse($this->export($category, $context)['themewarning']);

        set_config('allowcategorythemes', 1);
        $this->assertTrue($this->export($category, $context)['themewarning']);
    }

    /**
     * A public category exports the public branch, and none of the cohort or role accounting.
     *
     * The control is the same category before it is published: the cohort it
     * carries is counted then, so the empty accounting afterwards comes from the
     * public branch and not from an empty fixture.
     *
     * @return void
     */
    public function test_a_public_category_exports_the_public_branch_and_no_accounting(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $cohort = $this->create_cohort_at($context, 'Nursing 2026');
        $this->add_to_cohort((int) $cohort->id, (int) $this->getDataGenerator()->create_user()->id);

        // Control: while the category is not public, the accounting is exported and is not empty.
        $data = $this->export($category, $context);
        $this->assertFalse($data['public']);
        $this->assertTrue($data['hascohorts']);
        $this->assertSame(1, $data['visiblecount']);

        category_discoverability::set_state((int) $category->id, category_discoverability::STATE_PUBLIC);
        $data = $this->export($category, $context);

        $this->assertTrue($data['public']);
        $this->assertSame(category_discoverability::STATE_PUBLIC, $data['state']);
        $this->assertFalse($data['unlisted']);
        $this->assertFalse($data['hascohorts']);
        $this->assertSame([], $data['cohorts']);
        $this->assertSame(0, $data['roleholders']);
        $this->assertSame(0, $data['visiblecount']);
        $this->assertFalse($data['nobodywarning'], 'The "visible to nobody" warning belongs to the unlisted branch.');
    }

    /**
     * The public warnings name an unlisted ancestor and a hidden category on the path.
     *
     * @return void
     */
    public function test_the_public_warnings_name_an_unlisted_ancestor_and_a_hidden_path(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $childcontext = \core\context\coursecat::instance($child->id);
        category_discoverability::set_state((int) $child->id, category_discoverability::STATE_PUBLIC);

        $data = $this->export($child, $childcontext);
        $this->assertTrue($data['public'], 'Precondition: the category really is in the public state.');
        $this->assertFalse($data['publicancestorunlisted']);
        $this->assertFalse($data['publichidden']);

        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_UNLISTED);
        $data = $this->export($child, $childcontext);
        $this->assertTrue($data['publicancestorunlisted'], 'An unlisted ancestor makes the public state inert.');
        $this->assertFalse($data['publichidden']);
        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_DEFAULT);

        $DB->set_field('course_categories', 'visible', 0, ['id' => $parent->id]);
        $data = $this->export($child, $childcontext);
        $this->assertTrue($data['publichidden'], 'A hidden ancestor makes the public state inert.');
        $this->assertFalse($data['publicancestorunlisted']);
        $DB->set_field('course_categories', 'visible', 1, ['id' => $parent->id]);

        $DB->set_field('course_categories', 'visible', 0, ['id' => $child->id]);
        $data = $this->export($child, $childcontext);
        $this->assertTrue($data['publichidden'], 'A hidden category of its own is never public either.');

        // Control: visible again, and both warnings fall silent.
        $DB->set_field('course_categories', 'visible', 1, ['id' => $child->id]);
        $data = $this->export($child, $childcontext);
        $this->assertFalse($data['publichidden']);
        $this->assertFalse($data['publicancestorunlisted']);
    }

    /**
     * The public branch of the template renders well-formed markup, warnings and all.
     *
     * The mustache lint renders a template only against the "Example context (json)"
     * block in its docblock. The two branches are mutually exclusive and the block carries
     * the unlisted one, so the lint never parses the public branch's markup; this test
     * stands in for it there: an unclosed or misnested element in the public panel makes
     * the fragment unparseable and fails here.
     *
     * The unlisted branch, which the lint does validate, is rendered through the same
     * assertion as a positive control: the check accepts markup the lint accepts.
     *
     * @return void
     */
    public function test_the_public_branch_of_the_template_renders_well_formed_markup(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $parent = $generator->create_category();
        $child = $generator->create_category(['parent' => $parent->id]);
        $context = \core\context\coursecat::instance($child->id);
        category_discoverability::set_state((int) $child->id, category_discoverability::STATE_PUBLIC);
        category_discoverability::set_state((int) $parent->id, category_discoverability::STATE_UNLISTED);
        set_config('allowcategorythemes', 1);

        $data = $this->export($child, $context);
        $this->assertTrue($data['public'], 'Precondition: the public branch is the one being rendered.');
        $this->assertTrue($data['publicancestorunlisted'], 'Precondition: the first warning is switched on.');
        $this->assertFalse($data['publichidden'], 'The hidden warning is switched on separately below.');

        $html = $this->render($data);
        $this->assertStringContainsString(get_string('preview_publicheading', 'local_unlistedcourses'), $html);
        $this->assertStringContainsString(get_string('preview_publicancestor', 'local_unlistedcourses'), $html);
        $this->assert_well_formed($html, 'The public panel with its unlisted-ancestor warning.');

        // Both warnings at once, which is the arrangement with the most markup in it.
        $data['publichidden'] = true;
        $html = $this->render($data);
        $this->assertStringContainsString(get_string('preview_publichidden', 'local_unlistedcourses'), $html);
        $this->assertStringContainsString(get_string('preview_theme', 'local_unlistedcourses'), $html);
        $this->assert_well_formed($html, 'The public panel with both warnings and the theme warning.');

        // Positive control: the unlisted branch, which the lint validates, passes the same check.
        category_discoverability::set_state((int) $child->id, category_discoverability::STATE_UNLISTED);
        $this->assert_well_formed($this->render($this->export($child, $context)), 'The unlisted branch.');
    }

    /**
     * Every sentence of the panel that states a figure is the lang string built from the integers and printed
     * escaped once, with a cohort named with a quote, an ampersand and a bracket on the same page. The figures
     * are ints and the relist counts an object of two ints, so the control is that each sentence is the text
     * of its own element, and that the name beside them is escaped once.
     *
     * @return void
     */
    public function test_the_figure_sentences_are_built_by_the_export_and_printed_once(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $name = 'O\'Brien "A&B" <i>';
        $category = $generator->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $cohort = $this->create_cohort_at($context, $name);
        $this->add_to_cohort((int) $cohort->id, (int) $generator->create_user()->id);
        $this->add_to_cohort((int) $cohort->id, (int) $generator->create_user()->id);
        // One more cohort than fits on a page, so the "not shown" line is printed; the names sort after the
        // first one, which stays on the page.
        for ($i = 1; $i <= category_preview::PERPAGE; $i++) {
            $this->create_cohort_at($context, sprintf('Zeta %03d', $i));
        }
        $this->assign_role('editingteacher', (int) $generator->create_user()->id, $context);
        category_discoverability::set_state((int) $category->id, category_discoverability::STATE_UNLISTED);

        // Real rows: the preview asks the publish capability in each one's own context.
        $activations = [
            'courses' => array_map(
                fn() => (int) $generator->create_course(['category' => $category->id])->id,
                [1, 2, 3]
            ),
            'categories' => [(int) $generator->create_category(['parent' => $category->id])->id],
        ];
        $page = new \moodle_page();
        $page->set_url('/local/unlistedcourses/category.php', ['id' => $category->id]);
        $page->set_context($context);
        $data = (new category_preview($category, $context, $activations))->export_for_template($page->get_renderer('core'));
        $this->assertTrue($data['relistwarning'], 'Precondition: the relist sentence is printed.');
        $this->assertSame(1, $data['cohortsmore'], 'Precondition: the "not shown" sentence is printed.');
        $html = $this->render($data);

        $expected = [
            'members' => get_string('preview_cohortmembers', 'local_unlistedcourses', 2),
            'more' => get_string('preview_cohortsmore', 'local_unlistedcourses', 1),
            'roleholders' => get_string('preview_roleholders', 'local_unlistedcourses', $data['roleholders']),
            'visible' => get_string('preview_visible', 'local_unlistedcourses', $data['visiblecount']),
            'relist' => get_string('preview_relist', 'local_unlistedcourses', (object) ['courses' => 3, 'categories' => 1]),
        ];
        $found = [];
        preg_match_all('~<span class="badge bg-secondary text-dark">([^<]*)</span>~', $html, $found['members']);
        preg_match_all('~<li class="text-muted">([^<]*)</li>~', $html, $found['more']);
        preg_match_all('~<p class="mb-1">([^<]*)</p>~', $html, $found['roleholders']);
        preg_match_all('~<p class="mb-2">([^<]*)</p>~', $html, $found['visible']);
        preg_match_all('~<p class="mb-0">([^<]*)</p>~', $html, $found['relist']);
        foreach ($expected as $key => $sentence) {
            $this->assertContains(s($sentence), $found[$key][1], "The $key sentence is printed once, as the text of its element.");
        }
        // The cohort name in its plain spelling (format_string() strips the tag), escaped once by the double stash.
        $plainname = format_string($name, true, ['context' => $context, 'escape' => false]);
        $this->assertStringContainsString('<span>' . s($plainname) . '</span>', $html);
        $this->assertStringContainsString('O&#039;Brien &quot;A&amp;B&quot;', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
    }

    /**
     * Render the preview template with a template context.
     *
     * @param array $data The template context, as export_for_template() builds it.
     * @return string The rendered fragment.
     */
    private function render(array $data): string {
        $page = new \moodle_page();
        $page->set_url('/local/unlistedcourses/category.php');
        $page->set_context(\core\context\system::instance());

        return $page->get_renderer('core')->render_from_template('local_unlistedcourses/category_preview', $data);
    }

    /**
     * Assert that a rendered fragment parses as one well-formed element tree.
     *
     * The fragment has a single root div, so XML parsing is exactly the question
     * asked: every element opened is closed, in order, with quoted attributes.
     *
     * @param string $html The rendered fragment.
     * @param string $message What was rendered, named in the failure.
     * @return void
     */
    private function assert_well_formed(string $html, string $message): void {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $parsed = simplexml_load_string($html);
        $errors = array_map(static function ($error) {
            return trim($error->message) . ' (line ' . $error->line . ')';
        }, libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->assertNotFalse($parsed, $message . ' did not parse: ' . implode('; ', $errors));
    }

    /**
     * The well-formedness helper rejects a fragment with a mismatched tag.
     *
     * Without this control a helper that accepted anything would let the positive checks pass.
     *
     * @return void
     */
    public function test_the_well_formedness_helper_rejects_a_malformed_fragment(): void {
        $this->assert_well_formed('<div><p>text</p></div>', 'The control fragment');

        $failed = false;
        try {
            $this->assert_well_formed('<div><p>text</div>', 'The malformed fragment');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $failed = true;
        }
        $this->assertTrue($failed, 'The helper must fail on a fragment whose tags do not match.');
    }

    /**
     * An unlisted category counts the public courses and subcategories listing it again would make public.
     *
     * Only what it alone holds back: a hidden public course and a public subcategory under a
     * second unlisted category are not counted. A category that holds back nothing, and the same
     * category once listed, export no warning.
     *
     * @return void
     */
    public function test_an_unlisted_category_counts_what_listing_it_again_would_make_public(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $category = $generator->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $public = $generator->create_course(['category' => $category->id]);
        $hidden = $generator->create_course(['category' => $category->id]);
        $sub = $generator->create_category(['parent' => $category->id]);
        $inner = $generator->create_category(['parent' => $category->id]);
        $deep = $generator->create_category(['parent' => $inner->id]);
        foreach ([$public, $hidden] as $course) {
            discoverability::set_state((int) $course->id, discoverability::STATE_PUBLIC);
        }
        foreach ([$sub, $deep] as $publiccategory) {
            category_discoverability::set_state((int) $publiccategory->id, category_discoverability::STATE_PUBLIC);
        }
        category_discoverability::set_state((int) $inner->id, category_discoverability::STATE_UNLISTED);
        category_discoverability::set_state((int) $category->id, category_discoverability::STATE_UNLISTED);
        $DB->set_field('course', 'visible', 0, ['id' => $hidden->id]);
        discoverability::reset_caches();

        $data = $this->export($category, $context);
        $this->assertSame([1, 1], [$data['relistcourses'], $data['relistcategories']]);
        $this->assertTrue($data['relistwarning']);
        $this->assertFalse($data['relistblocked'], 'The administrator may publish both.');
        $html = $this->render($data);
        $this->assertStringContainsString(
            get_string('preview_relist', 'local_unlistedcourses', (object) ['courses' => 1, 'categories' => 1]),
            $html
        );

        // Control: an unlisted category holding back nothing public counts nothing and warns of nothing.
        $empty = $generator->create_category();
        category_discoverability::set_state((int) $empty->id, category_discoverability::STATE_UNLISTED);
        $data = $this->export($empty, \core\context\coursecat::instance($empty->id));
        $this->assertSame([0, 0, false], [$data['relistcourses'], $data['relistcategories'], $data['relistwarning']]);
        $this->assertStringNotContainsString(
            get_string('preview_relist', 'local_unlistedcourses', (object) ['courses' => 0, 'categories' => 0]),
            $this->render($data)
        );

        // Control: the same category, listed, has nothing left to warn about.
        category_discoverability::set_state((int) $category->id, category_discoverability::STATE_DEFAULT);
        $data = $this->export($category, $context);
        $this->assertSame([0, 0, false], [$data['relistcourses'], $data['relistcategories'], $data['relistwarning']]);
    }

    /**
     * A delegate who may not publish what listing would make public is told so; a publisher is not.
     *
     * @return void
     */
    public function test_the_relist_is_blocked_for_a_delegate_and_open_to_a_publisher(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();

        $category = $generator->create_category();
        $context = \core\context\coursecat::instance($category->id);
        $course = $generator->create_course(['category' => $category->id]);
        discoverability::set_state((int) $course->id, discoverability::STATE_PUBLIC);
        category_discoverability::set_state((int) $category->id, category_discoverability::STATE_UNLISTED);

        $delegate = $generator->create_user();
        $roleid = $generator->create_role();
        assign_capability(category_discoverability::CAPABILITY_MANAGE, CAP_ALLOW, $roleid, $context->id, true);
        role_assign($roleid, $delegate->id, $context->id);
        $blocked = get_string('preview_relistblocked', 'local_unlistedcourses');

        $this->setUser($delegate);
        $data = $this->export($category, $context);
        $this->assertSame([1, 0], [$data['relistcourses'], $data['relistcategories']], 'The count is the same for everybody.');
        $this->assertTrue($data['relistblocked']);
        $html = $this->render($data);
        $this->assertStringContainsString($blocked, $html);
        $this->assert_well_formed($html, 'The unlisted panel with its relist warning and sentence.');

        // Control: the administrator, who may publish the course, sees the count and not the sentence.
        $this->setAdminUser();
        $data = $this->export($category, $context);
        $this->assertSame([1, 0], [$data['relistcourses'], $data['relistcategories']]);
        $this->assertFalse($data['relistblocked']);
        $this->assertStringNotContainsString($blocked, $this->render($data));
    }
}
