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

namespace local_unlistedcourses;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Course discoverability - Tests for the courses a viewer waits for in a program (enrol_muprog)
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Tests access::get_program_courses() and the relationship it gives an unlisted course.
 *
 * Programs, items, allocations and the user_enrolments rows behind them are produced by
 * tool_muprog's own generator and its own sync (allocation, course completion, archiving), never
 * written by hand, except where a test says that muprog cannot produce the case and why. Every
 * refusal sits beside a control, in the same method, in which the same viewer is answered once the
 * refusing fact changes back. Every test skips on a site without tool_muprog and enrol_muprog.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(access::class)]
final class access_program_test extends \advanced_testcase {
    /** @var \component_generator_base The tool_muprog generator. */
    private \component_generator_base $muprog;

    /** @var \stdClass The learner allocated to the programs. */
    private \stdClass $learner;

    /** @var \stdClass Somebody allocated to nothing. */
    private \stdClass $outsider;

    /**
     * Every test writes to the database, and the plugin's request caches are static.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG, $DB;

        parent::setUp();
        $this->resetAfterTest();
        access::reset_caches();

        if (!\core_component::get_component_directory('tool_muprog') || !enrol_get_plugin('muprog')) {
            $this->markTestSkipped('tool_muprog and enrol_muprog are not installed.');
        }
        require_once($CFG->libdir . '/completionlib.php');
        \core\plugininfo\enrol::enable_plugin('muprog', true);
        // The schema checks read the table list and the columns once, then cache them; read both before any count.
        $DB->get_manager()->table_exists('tool_muprog_allocation');
        $DB->get_manager()->field_exists('tool_muprog_program', 'draft');

        $this->setAdminUser();
        $this->muprog = $this->getDataGenerator()->get_plugin_generator('tool_muprog');
        $this->learner = $this->getDataGenerator()->create_user(['username' => 'learner']);
        $this->outsider = $this->getDataGenerator()->create_user(['username' => 'outsider']);
    }

    /**
     * A course with completion on, which the program's sequence reads.
     *
     * @param array $fields Extra course fields.
     * @return \stdClass The course.
     */
    private function course(array $fields = []): \stdClass {
        return $this->getDataGenerator()->create_course(['enablecompletion' => 1] + $fields);
    }

    /**
     * A program holding these courses, through tool_muprog's generator.
     *
     * @param string $name The program's full name.
     * @param array $courses The courses, in the program's order.
     * @param bool $inorder Whether each course waits for the previous one (all in order), else all in any order.
     * @return \stdClass The program record.
     */
    private function program(string $name, array $courses, bool $inorder = true): \stdClass {
        $program = $this->muprog->create_program(['fullname' => $name, 'sources' => ['manual' => []]]);
        if ($inorder) {
            $top = \tool_muprog\local\program::load_content($program->id);
            $top->update_set($top, ['fullname' => '', 'sequencetype' => \tool_muprog\local\content\set::SEQUENCE_TYPE_ALLINORDER]);
        }
        foreach ($courses as $course) {
            $this->muprog->create_program_item(['programid' => $program->id, 'courseid' => $course->id]);
        }
        return $program;
    }

    /**
     * Allocate a user to a program by its manual source, which syncs their enrolments at once.
     *
     * @param \stdClass $program The program.
     * @param \stdClass $user The user.
     * @param array $dates Allocation date overrides (timestart, timeend).
     * @return \stdClass The allocation record.
     */
    private function allocate(\stdClass $program, \stdClass $user, array $dates = []): \stdClass {
        return $this->muprog->create_program_allocation(['programid' => $program->id, 'userid' => $user->id] + $dates);
    }

    /**
     * Change an allocation's dates through tool_muprog, which syncs the enrolments.
     *
     * @param \stdClass $allocation The allocation.
     * @param array $dates The new dates.
     * @return void
     */
    private function update_allocation(\stdClass $allocation, array $dates): void {
        global $DB;

        $record = $DB->get_record('tool_muprog_allocation', ['id' => $allocation->id], '*', MUST_EXIST);
        foreach ($dates as $field => $value) {
            $record->{$field} = $value;
        }
        \tool_muprog\local\source\base::allocation_update($record);
    }

    /**
     * Mark a course complete for a user: tool_muprog's observer then opens the next step.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $user The user.
     * @return void
     */
    private function complete(\stdClass $course, \stdClass $user): void {
        (new \completion_completion(['course' => $course->id, 'userid' => $user->id]))->mark_complete();
    }

    /**
     * Make a course unlisted, as an administrator.
     *
     * @param \stdClass $course The course.
     * @return void
     */
    private function unlist(\stdClass $course): void {
        $current = $GLOBALS['USER'];
        $this->setAdminUser();
        discoverability::set_state((int) $course->id, discoverability::STATE_UNLISTED);
        $this->setUser($current);
    }

    /**
     * The enrol_muprog instance of a program in a course.
     *
     * @param \stdClass $program The program.
     * @param \stdClass $course The course.
     * @return \stdClass The instance.
     */
    private function instance(\stdClass $program, \stdClass $course): \stdClass {
        global $DB;

        return $DB->get_record(
            'enrol',
            ['courseid' => $course->id, 'enrol' => 'muprog', 'customint1' => $program->id],
            '*',
            MUST_EXIST
        );
    }

    /**
     * Switch to a viewer with every request memo dropped, as a new request would.
     *
     * @param \stdClass|int $user The user, or 0 for a visitor.
     * @return void
     */
    private function become($user): void {
        $this->setUser($user);
        access::reset_caches();
        \core\context_helper::reset_caches();
    }

    /**
     * Statements issued by a callable.
     *
     * @param callable $fn The code to meter.
     * @return int The reads.
     */
    private function reads(callable $fn): int {
        global $DB;

        $before = (int) $DB->perf_get_reads();
        $fn();
        return (int) $DB->perf_get_reads() - $before;
    }

    /**
     * One program entry, as the API spells it.
     *
     * @param \stdClass $program The program.
     * @param bool $locked Whether the entry is locked.
     * @param int $opensat The opening date, 0 for none.
     * @return array The entry.
     */
    private static function entry(\stdClass $program, bool $locked, int $opensat = 0): array {
        return ['programid' => (int) $program->id, 'name' => $program->fullname, 'locked' => $locked, 'opensat' => $opensat];
    }

    /**
     * A course that waits for the previous step is locked and discoverable; it opens when that step is complete.
     *
     * The viewer's state there is suspended, which keeps nothing by itself: only the program term
     * can keep the unlisted course. The controls are somebody allocated to nothing, who learns
     * nothing, and the same learner once the first course is complete, whose row the program's own
     * sync has activated.
     *
     * @return void
     */
    public function test_a_course_waiting_for_the_previous_step_is_locked_and_discoverable_until_it_opens(): void {
        $first = $this->course();
        $second = $this->course();
        $this->unlist($second);
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertSame([
            (int) $first->id => ['locked' => false, 'programs' => [self::entry($program, false)]],
            (int) $second->id => ['locked' => true, 'programs' => [self::entry($program, true)]],
        ], access::get_program_courses());
        $this->assertSame(
            access::RELATIONSHIP_SUSPENDED,
            access::get_enrolment_state((int) $second->id)['type'],
            'Precondition: the learner\'s own state keeps nothing by itself.'
        );
        $this->assertTrue(access::is_course_discoverable((int) $second->id), 'The locked course stays discoverable.');

        $this->become($this->outsider);
        $this->assertSame([], access::get_program_courses(), 'Not allocated: no entry.');
        $this->assertFalse(access::is_course_discoverable((int) $second->id), 'Not allocated: the course stays hidden.');

        $this->complete($first, $this->learner);
        $this->become($this->learner);
        $answer = access::get_program_courses([(int) $second->id]);
        $this->assertSame(
            [(int) $second->id => ['locked' => false, 'programs' => [self::entry($program, false)]]],
            $answer,
            'Control: the program\'s own sync opened the second step.'
        );
        $this->assertSame(access::RELATIONSHIP_ENROLLED, access::get_enrolment_state((int) $second->id)['type']);
        $this->assertTrue(access::is_course_discoverable((int) $second->id));
    }

    /**
     * A program that has not started dates the opening of every step; once it has, only the first opens.
     *
     * @return void
     */
    public function test_a_program_that_has_not_started_dates_its_opening(): void {
        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Later', [$first, $second]);
        $start = time() + 2 * DAYSECS;
        $allocation = $this->allocate($program, $this->learner, ['timestart' => $start]);

        $this->become($this->learner);
        $this->assertSame([
            (int) $first->id => ['locked' => true, 'programs' => [self::entry($program, true, $start)]],
            (int) $second->id => ['locked' => true, 'programs' => [self::entry($program, true, $start)]],
        ], access::get_program_courses());

        $this->update_allocation($allocation, ['timestart' => time() - HOURSECS]);
        $this->become($this->learner);
        $this->assertSame([
            (int) $first->id => ['locked' => false, 'programs' => [self::entry($program, false)]],
            (int) $second->id => ['locked' => true, 'programs' => [self::entry($program, true)]],
        ], access::get_program_courses(), 'Control: a start in the past dates nothing; the second step waits for the first.');
    }

    /**
     * An entry that is not locked carries no date, even before the allocation starts.
     *
     * Tool_muprog's sync never leaves a row active before its allocation starts, so the row is
     * activated here through core's enrolment API (enrol_plugin::update_user_enrol()), the call that
     * sync itself makes: the only way to show that the date belongs to a locked entry alone. The
     * control is the other course of the same allocation, still locked and dated.
     *
     * @return void
     */
    public function test_an_entry_that_is_not_locked_carries_no_date(): void {
        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Later', [$first, $second]);
        $start = time() + 2 * DAYSECS;
        $this->allocate($program, $this->learner, ['timestart' => $start]);

        enrol_get_plugin('muprog')->update_user_enrol($this->instance($program, $first), $this->learner->id, ENROL_USER_ACTIVE);

        $this->become($this->learner);
        $this->assertSame([
            (int) $first->id => ['locked' => false, 'programs' => [self::entry($program, false)]],
            (int) $second->id => ['locked' => true, 'programs' => [self::entry($program, true, $start)]],
        ], access::get_program_courses());
    }

    /**
     * An archived allocation keeps nothing, while another user's live allocation to the same program does keep theirs.
     *
     * The learner's rows stay, suspended by the program's sync, so only the allocation tells the
     * ended tie apart. The other user's allocation is live: an entry read from any allocation of
     * the program, not the viewer's own, would keep the learner's course too.
     *
     * @return void
     */
    public function test_an_archived_allocation_keeps_nothing(): void {
        $first = $this->course();
        $second = $this->course();
        $this->unlist($second);
        $program = $this->program('Onboarding', [$first, $second]);
        $allocation = $this->allocate($program, $this->learner);
        $this->allocate($program, $this->outsider);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: live, the course is locked.');
        $this->assertTrue(access::is_course_discoverable((int) $second->id));

        $this->setAdminUser();
        \tool_muprog\local\source\base::allocation_archive((int) $allocation->id);

        $this->become($this->learner);
        $this->assertSame([], access::get_program_courses());
        $this->assertSame(
            access::RELATIONSHIP_SUSPENDED,
            access::get_enrolment_state((int) $second->id)['type'],
            'Precondition: the row is still there, suspended.'
        );
        $this->assertFalse(access::is_course_discoverable((int) $second->id));

        $this->become($this->outsider);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'The other allocation is live.');
    }

    /**
     * An allocation whose end date has passed keeps nothing; one that ends later still does.
     *
     * @return void
     */
    public function test_an_ended_allocation_keeps_nothing(): void {
        $first = $this->course();
        $second = $this->course();
        $this->unlist($second);
        $program = $this->program('Onboarding', [$first, $second]);
        $allocation = $this->allocate($program, $this->learner, ['timestart' => time() - 2 * DAYSECS]);

        $this->update_allocation($allocation, ['timeend' => time() + DAYSECS]);
        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: an end date ahead counts.');
        $this->assertTrue(access::is_course_discoverable((int) $second->id));

        $this->update_allocation($allocation, ['timeend' => time() - HOURSECS]);
        $this->become($this->learner);
        $this->assertSame([], access::get_program_courses());
        $this->assertSame(access::RELATIONSHIP_SUSPENDED, access::get_enrolment_state((int) $second->id)['type']);
        $this->assertFalse(access::is_course_discoverable((int) $second->id));
    }

    /**
     * An archived program keeps nothing, even with its instance enabled again.
     *
     * Archiving through tool_muprog disables the program's instances too. Re-enabling the
     * instance through core's enrolment API, which only tool_muprog's next instance sync would
     * otherwise undo, leaves the program term alone to refuse.
     *
     * @return void
     */
    public function test_an_archived_program_keeps_nothing(): void {
        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: live, the course is locked.');

        $this->setAdminUser();
        \tool_muprog\local\program::archive((int) $program->id);
        $instance = $this->instance($program, $second);
        $this->assertSame(ENROL_INSTANCE_DISABLED, (int) $instance->status, 'Precondition: archiving disabled the instance.');

        $this->become($this->learner);
        $this->assertSame([], access::get_program_courses());

        enrol_get_plugin('muprog')->update_status($instance, ENROL_INSTANCE_ENABLED);
        $this->become($this->learner);
        $this->assertSame([], access::get_program_courses(), 'The program term refuses on its own.');
    }

    /**
     * A disabled instance keeps nothing, and neither does a row of another method that carries the program's id.
     *
     * Tool_muprog disables an instance only when it archives the program, which the program term
     * refuses as well; here the instance is disabled through core's enrolment API so that the
     * instance term refuses alone. Then the manual instance of the course is given the program's id
     * in customint1 (written by hand once the learner holds a suspended row on it: no plugin writes a
     * program id there, but the column is the one every method has).
     *
     * @return void
     */
    public function test_a_disabled_instance_keeps_nothing_and_neither_does_another_method(): void {
        global $DB;

        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: enabled, the course is locked.');

        enrol_get_plugin('muprog')->update_status($this->instance($program, $second), ENROL_INSTANCE_DISABLED);
        $this->become($this->learner);
        $this->assertArrayNotHasKey((int) $second->id, access::get_program_courses());
        $this->assertArrayHasKey((int) $first->id, access::get_program_courses(), 'The other course keeps its entry.');

        $manual = $DB->get_record('enrol', ['courseid' => $second->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $this->getDataGenerator()->enrol_user($this->learner->id, $second->id, null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        // After the enrolment: enrol_manual reads customint1 as its expiry notification option while it enrols.
        $DB->set_field('enrol', 'customint1', $program->id, ['id' => $manual->id]);

        $this->become($this->learner);
        $this->assertSame(
            access::RELATIONSHIP_SUSPENDED,
            access::get_enrolment_state((int) $second->id)['type'],
            'Precondition: the manual row looks like a locked program row.'
        );
        $this->assertArrayNotHasKey((int) $second->id, access::get_program_courses());
    }

    /**
     * A draft program keeps nothing.
     *
     * Tool_muprog allocates to released programs only and never returns one to draft
     * (program::release() is one-way), so the flag is written by hand: the term refuses a program
     * row that says draft, however it came to say it.
     *
     * @return void
     */
    public function test_a_draft_program_keeps_nothing(): void {
        global $DB;

        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: released, the course is locked.');

        $DB->set_field('tool_muprog_program', 'draft', 1, ['id' => $program->id]);
        $this->become($this->learner);
        $this->assertSame([], access::get_program_courses());
    }

    /**
     * A course the program no longer holds keeps nothing.
     *
     * Removing an item through tool_muprog deletes the instance and its rows in the same sync, which
     * leaves nothing any term could refuse; the item row is deleted by hand so that the instance and
     * the row are left behind and the item term refuses alone.
     *
     * @return void
     */
    public function test_a_course_the_program_no_longer_holds_keeps_nothing(): void {
        global $DB;

        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: held, the course is locked.');

        $DB->delete_records('tool_muprog_item', ['programid' => $program->id, 'courseid' => $second->id]);
        $this->become($this->learner);
        $this->assertArrayNotHasKey((int) $second->id, access::get_program_courses());
        $this->assertArrayHasKey((int) $first->id, access::get_program_courses(), 'The course still held keeps its entry.');
    }

    /**
     * With enrol_muprog disabled on the site, nothing is answered and the locked course is hidden again.
     *
     * @return void
     */
    public function test_nothing_is_answered_while_enrol_muprog_is_disabled(): void {
        $first = $this->course();
        $second = $this->course();
        $this->unlist($second);
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: enabled, the course is locked.');
        $this->assertTrue(access::is_course_discoverable((int) $second->id));

        \core\plugininfo\enrol::enable_plugin('muprog', false);
        $this->become($this->learner);
        $this->assertSame([], access::get_program_courses());
        $this->assertFalse(access::is_course_discoverable((int) $second->id));
    }

    /**
     * Every tool_muprog table the rule's statement reads.
     *
     * @return array One case per table.
     */
    public static function program_table_provider(): array {
        return [
            'allocation' => ['tool_muprog_allocation'],
            'program' => ['tool_muprog_program'],
            'item' => ['tool_muprog_item'],
        ];
    }

    /**
     * Without any one of tool_muprog's tables, enrol_muprog enabled answers nothing and throws nothing.
     *
     * Enrol_muprog installs and enables itself without tool_muprog. On a site that has both, the
     * table is renamed for the length of the assertion and restored in a finally block; on a site
     * without tool_muprog the whole class skips.
     *
     * @param string $table The table taken away.
     * @return void
     */
    #[DataProvider('program_table_provider')]
    public function test_nothing_is_answered_without_the_program_tables(string $table): void {
        global $DB;

        $first = $this->course();
        $second = $this->course();
        $this->unlist($second);
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: with the tables, locked.');

        $dbman = $DB->get_manager();
        $dbman->rename_table(new \xmldb_table($table), $table . '_x');
        try {
            $this->assertTrue(enrol_is_enabled('muprog'), 'Precondition: enrol_muprog is still enabled.');
            $this->become($this->learner);
            $this->assertSame([], access::get_program_courses());
            $this->assertFalse(access::is_course_discoverable((int) $second->id));
        } finally {
            $dbman->rename_table(new \xmldb_table($table . '_x'), $table);
        }
    }

    /**
     * A tool_muprog older than its draft column answers nothing and throws nothing.
     *
     * The column is renamed for the length of the assertion and restored in a finally block.
     *
     * @return void
     */
    public function test_nothing_is_answered_without_the_draft_column(): void {
        global $DB;

        $first = $this->course();
        $second = $this->course();
        $this->unlist($second);
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: with the column, locked.');

        $dbman = $DB->get_manager();
        $table = new \xmldb_table('tool_muprog_program');
        $definition = [XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0'];
        $dbman->rename_field($table, new \xmldb_field('draft', ...$definition), 'draft_x');
        try {
            $this->assertTrue(enrol_is_enabled('muprog'), 'Precondition: enrol_muprog is still enabled.');
            $this->become($this->learner);
            $this->assertSame([], access::get_program_courses());
            $this->assertFalse(access::is_course_discoverable((int) $second->id));
        } finally {
            $dbman->rename_field($table, new \xmldb_field('draft_x', ...$definition), 'draft');
        }
    }

    /**
     * Another enrolment, active or starting later, wins over the lock; the program entry still says locked.
     *
     * @return void
     */
    public function test_another_enrolment_wins_over_the_lock(): void {
        global $DB;

        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: by the program alone, locked.');

        $this->getDataGenerator()->enrol_user($this->learner->id, $second->id, null, 'manual');
        $this->become($this->learner);
        $this->assertSame(
            ['locked' => false, 'programs' => [self::entry($program, true)]],
            access::get_program_courses()[(int) $second->id],
            'An active enrolment by another method wins.'
        );

        $manual = $DB->get_record('enrol', ['courseid' => $second->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($manual, $this->learner->id, ENROL_USER_ACTIVE, time() + DAYSECS);
        $this->become($this->learner);
        $this->assertSame(access::RELATIONSHIP_SCHEDULED, access::get_enrolment_state((int) $second->id)['type']);
        $this->assertFalse(access::get_program_courses()[(int) $second->id]['locked'], 'An enrolment that starts later wins.');
    }

    /**
     * A course whose only program entry is not locked is not locked, whatever another row of the viewer's says.
     *
     * Tool_muprog writes its rows with no dates. Core's enrolment API is given an end that is still
     * ahead but before the start for the learner's active row in the first course, a row core reads
     * as no enrolment, and the learner a suspended manual row there: their state is suspended, and
     * the program entry is not locked. The second course, with the same state and a locked entry,
     * is the control.
     *
     * @return void
     */
    public function test_a_course_with_no_locked_entry_is_not_locked(): void {
        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        enrol_get_plugin('muprog')->update_user_enrol(
            $this->instance($program, $first),
            $this->learner->id,
            null,
            time() + 2 * DAYSECS,
            time() + DAYSECS
        );
        $this->getDataGenerator()->enrol_user($this->learner->id, $first->id, null, 'manual', 0, 0, ENROL_USER_SUSPENDED);

        $this->become($this->learner);
        $this->assertSame(access::RELATIONSHIP_SUSPENDED, access::get_enrolment_state((int) $first->id)['type']);
        $this->assertSame(
            ['locked' => false, 'programs' => [self::entry($program, false)]],
            access::get_program_courses()[(int) $first->id]
        );
        $this->assertSame(access::RELATIONSHIP_SUSPENDED, access::get_enrolment_state((int) $second->id)['type']);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: a locked entry, the same state.');
    }

    /**
     * A row whose own end has passed is no entry: the program cannot open the course through it.
     *
     * Tool_muprog writes its rows with no end date, keeps an allocation's end on the allocation, and
     * its sync neither reads nor rewrites a row's dates, so a date set through core's enrolment API
     * stays. The learner also holds a suspended manual row, so their state is suspended and only the
     * entry could call the course locked. The controls are the same row with no end and with an end
     * still ahead.
     *
     * @return void
     */
    public function test_a_row_whose_own_end_has_passed_keeps_nothing(): void {
        global $DB;

        $first = $this->course();
        $second = $this->course();
        $this->unlist($second);
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);
        $this->getDataGenerator()->enrol_user($this->learner->id, $second->id, null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $plugin = enrol_get_plugin('muprog');
        $instance = $this->instance($program, $second);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: no end, locked.');

        $plugin->update_user_enrol($instance, $this->learner->id, null, null, time() + DAYSECS);
        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Control: an end still ahead, locked.');
        $this->assertTrue(access::is_course_discoverable((int) $second->id));

        $past = time() - HOURSECS;
        $plugin->update_user_enrol($instance, $this->learner->id, null, null, $past);
        \tool_muprog\local\allocation::fix_user_enrolments((int) $program->id, (int) $this->learner->id);
        $this->assertSame(
            $past,
            (int) $DB->get_field('user_enrolments', 'timeend', ['enrolid' => $instance->id, 'userid' => $this->learner->id]),
            'Precondition: the program\'s sync leaves the date.'
        );

        $this->become($this->learner);
        $this->assertSame(access::RELATIONSHIP_SUSPENDED, access::get_enrolment_state((int) $second->id)['type']);
        $this->assertArrayNotHasKey((int) $second->id, access::get_program_courses());
        $this->assertFalse(access::is_course_discoverable((int) $second->id));
        $this->assertArrayHasKey((int) $first->id, access::get_program_courses(), 'The other step keeps its entry.');
    }

    /**
     * A course in several programs lists them by opening date, then by name; one program opening it wins.
     *
     * The names run against the program ids, so an order by id would read differently.
     *
     * @return void
     */
    public function test_a_course_in_several_programs_lists_them_in_order(): void {
        $shared = $this->course();
        $before1 = $this->course();
        $before2 = $this->course();
        $gamma = $this->program('Gamma', [$before1, $shared]);
        $beta = $this->program('Beta', [$before2, $shared]);
        $alpha = $this->program('Alpha', [$shared], false);
        $start = time() + DAYSECS;
        $this->allocate($gamma, $this->learner);
        $this->allocate($beta, $this->learner);
        $this->allocate($alpha, $this->learner, ['timestart' => $start]);

        $this->become($this->learner);
        $this->assertSame([
            'locked' => true,
            'programs' => [self::entry($beta, true), self::entry($gamma, true), self::entry($alpha, true, $start)],
        ], access::get_program_courses()[(int) $shared->id]);

        $this->complete($before1, $this->learner);
        $this->become($this->learner);
        $this->assertSame([
            'locked' => false,
            'programs' => [self::entry($beta, true), self::entry($gamma, false), self::entry($alpha, true, $start)],
        ], access::get_program_courses()[(int) $shared->id], 'One program opening the course wins over the two that lock it.');
    }

    /**
     * The answer belongs to the viewer it was read for: another viewer in the same request gets their own.
     *
     * @return void
     */
    public function test_the_answer_is_memoised_per_viewer(): void {
        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked']);

        $this->setUser($this->outsider);
        $this->assertSame([], access::get_program_courses(), 'Nothing reset: the outsider still gets their own answer.');

        $this->setUser($this->learner);
        $this->assertSame(0, $this->reads(function (): void {
            access::get_program_courses();
        }), 'Control: the learner\'s answer is still in the memo.');
    }

    /**
     * A visitor and the guest account get nothing, and nothing is read for them.
     *
     * @return void
     */
    public function test_a_visitor_and_the_guest_account_get_nothing_and_read_nothing(): void {
        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        foreach (['visitor' => 0, 'guest' => guest_user()] as $label => $viewer) {
            $this->become($viewer);
            $answer = null;
            $this->assertSame(0, $this->reads(function () use (&$answer): void {
                $answer = access::get_program_courses();
            }), "{$label}: nothing is read");
            $this->assertSame([], $answer, $label);
        }

        $this->become($this->learner);
        $this->assertNotSame([], access::get_program_courses(), 'Control: the learner is answered.');
    }

    /**
     * Two statements per viewer and request whatever is asked, one when the viewer holds no program row.
     *
     * @return void
     */
    public function test_two_statements_per_viewer_and_request(): void {
        $first = $this->course();
        $second = $this->course();
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);

        $this->become($this->learner);
        $this->assertSame(2, $this->reads(fn() => access::get_program_courses([(int) $second->id])));
        $answer = [];
        $this->assertSame(0, $this->reads(function () use (&$answer, $first): void {
            $answer = access::get_program_courses([(int) $first->id, -1]);
        }), 'Another question in the same request reads nothing.');
        $this->assertSame([(int) $first->id], array_keys($answer), 'A course with no entry is absent.');

        access::reset_caches();
        $this->assertSame(2, $this->reads(fn() => access::get_program_courses()), 'Reset: read again.');

        $this->become($this->outsider);
        $this->assertSame(1, $this->reads(fn() => access::get_program_courses()));
    }

    /**
     * The program is asked only of a viewer suspended on an enabled enrol_muprog instance of the course.
     *
     * Somebody with no row in the unlisted course, and somebody suspended there by another method
     * (whose state is suspended too), are answered without the program memo being filled, in the
     * per-course path and in a listing's bulk probe alike; the locked learner, the control, fills it.
     *
     * @return void
     */
    public function test_the_program_is_asked_only_of_a_suspended_viewer(): void {
        $first = $this->course();
        $second = $this->course();
        $this->unlist($second);
        $program = $this->program('Onboarding', [$first, $second]);
        $this->allocate($program, $this->learner);
        $memo = new \ReflectionProperty(access::class, 'programs');

        $this->become($this->outsider);
        $this->assertFalse(access::is_course_discoverable((int) $second->id));
        $this->assertArrayNotHasKey((int) $this->outsider->id, $memo->getValue(), 'No row: the program is not asked.');

        $this->getDataGenerator()->enrol_user($this->outsider->id, $second->id, null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $this->become($this->outsider);
        $this->assertSame(
            access::RELATIONSHIP_SUSPENDED,
            access::get_enrolment_state((int) $second->id)['type'],
            'Precondition: suspended, by another method.'
        );
        $this->assertFalse(access::is_course_discoverable((int) $second->id));
        $this->assertArrayNotHasKey((int) $this->outsider->id, $memo->getValue(), 'Suspended by manual: not asked.');

        $listing = [(object) ['id' => $second->id, 'category' => $second->category]];
        $this->become($this->outsider);
        $this->assertSame([], access::filter_courses($listing));
        $this->assertArrayNotHasKey((int) $this->outsider->id, $memo->getValue(), 'Nor by the bulk probe.');

        /* A program row whose end date has passed, set through core's enrolment API (tool_muprog's sync
           writes no end date): the row is one the program could hold, but the state is expired. */
        $ended = $this->getDataGenerator()->create_user();
        $this->allocate($program, $ended);
        enrol_get_plugin('muprog')->update_user_enrol(
            $this->instance($program, $second),
            $ended->id,
            ENROL_USER_SUSPENDED,
            time() - 2 * DAYSECS,
            time() - DAYSECS
        );
        $this->become($ended);
        $this->assertSame(access::RELATIONSHIP_EXPIRED, access::get_enrolment_state((int) $second->id)['type']);
        $this->assertFalse(access::is_course_discoverable((int) $second->id));
        $this->assertArrayNotHasKey((int) $ended->id, $memo->getValue(), 'Expired: the program is not asked.');

        $this->become($this->learner);
        $this->assertSame([0], array_keys(access::filter_courses($listing)));
        $this->assertArrayHasKey((int) $this->learner->id, $memo->getValue(), 'Control: the bulk probe asks the learner.');

        $this->become($this->learner);
        $this->assertTrue(access::is_course_discoverable((int) $second->id));
        $this->assertArrayHasKey((int) $this->learner->id, $memo->getValue(), 'Control: suspended, it is.');
    }

    /**
     * The category term lets a locked course through, and withholds it once the allocation is archived.
     *
     * @return void
     */
    public function test_the_category_term_lets_a_locked_course_through(): void {
        $category = $this->getDataGenerator()->create_category();
        category_discoverability::set_state((int) $category->id, category_discoverability::STATE_UNLISTED);
        $first = $this->course(['category' => $category->id]);
        $second = $this->course(['category' => $category->id]);
        $program = $this->program('Onboarding', [$first, $second]);
        $allocation = $this->allocate($program, $this->learner);
        $listing = [
            (object) ['id' => $first->id, 'category' => $category->id],
            (object) ['id' => $second->id, 'category' => $category->id],
        ];

        $this->become($this->learner);
        $this->assertSame([0, 1], array_keys(access::filter_courses($listing)), 'Enrolled in one, locked in the other.');

        $this->become($this->outsider);
        $this->assertSame([], access::filter_courses($listing), 'Control: the category withholds both from an outsider.');

        $this->setAdminUser();
        \tool_muprog\local\source\base::allocation_archive((int) $allocation->id);
        $this->become($this->learner);
        $this->assertSame([], access::filter_courses($listing), 'Archived: both withheld.');
    }
}
