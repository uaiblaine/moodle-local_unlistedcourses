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

namespace local_unlistedcourses\local;

use local_unlistedcourses\access;
use local_unlistedcourses\discoverability;
use local_unlistedcourses\output\program_list;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Course discoverability - Tests for the program page
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Tests program.php's three outcomes, its list and its guards.
 *
 * The outcomes are asked of program_page::outcome(), the page's one decision; the page is a
 * script, so the order of its guards is read from its source, as applydefault_page_test reads
 * applydefault.php. The programs and allocations come from tool_muprog's generator. The tests that
 * need it skip on a site without tool_muprog; the source test runs everywhere.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(program_page::class)]
#[CoversClass(program_list::class)]
final class program_page_test extends \advanced_testcase {
    /**
     * Skip where tool_muprog is absent; reset the request memos.
     *
     * @return void
     */
    private function require_muprog(): void {
        global $DB;

        $this->resetAfterTest();
        access::reset_caches();
        if (!\core_component::get_component_directory('tool_muprog') || !enrol_get_plugin('muprog')) {
            $this->markTestSkipped('tool_muprog and enrol_muprog are not installed.');
        }
        \core\plugininfo\enrol::enable_plugin('muprog', true);
        $DB->get_manager()->table_exists('tool_muprog_allocation');
        $this->setAdminUser();
    }

    /**
     * A program holding these courses, all in order, with a manual source.
     *
     * @param array $fields Program fields: fullname, and category for a program in a category context.
     * @param array $courses The courses.
     * @return \stdClass The program record.
     */
    private function program(array $fields, array $courses): \stdClass {
        $generator = $this->getDataGenerator()->get_plugin_generator('tool_muprog');
        $program = $generator->create_program($fields + ['sources' => ['manual' => []]]);
        $top = \tool_muprog\local\program::load_content($program->id);
        $top->update_set($top, ['fullname' => '', 'sequencetype' => \tool_muprog\local\content\set::SEQUENCE_TYPE_ALLINORDER]);
        foreach ($courses as $course) {
            $generator->create_program_item(['programid' => $program->id, 'courseid' => $course->id]);
        }
        return $program;
    }

    /**
     * Allocate a user to a program.
     *
     * @param \stdClass $program The program.
     * @param \stdClass $user The user.
     * @return void
     */
    private function allocate(\stdClass $program, \stdClass $user): void {
        $this->getDataGenerator()->get_plugin_generator('tool_muprog')
            ->create_program_allocation(['programid' => $program->id, 'userid' => $user->id]);
    }

    /**
     * Switch to a viewer with every request memo dropped.
     *
     * @param \stdClass|int $user The user, or 0 for a visitor.
     * @return void
     */
    private function become($user): void {
        $this->setUser($user);
        access::reset_caches();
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
     * With no program entry the page goes to the course page, alike for a missing, an unlisted and an unrelated course.
     *
     * The learner holds program rows elsewhere, so the program statements run for every id; a
     * course read would make the missing id cost a different number of statements. The control is
     * the learner's own program course, which goes to the program.
     *
     * @return void
     */
    public function test_no_entry_goes_to_the_course_page_alike_for_every_course(): void {
        global $DB;

        $this->require_muprog();
        $learner = $this->getDataGenerator()->create_user();
        $mine = $this->getDataGenerator()->create_course();
        $unlisted = $this->getDataGenerator()->create_course();
        discoverability::set_state((int) $unlisted->id, discoverability::STATE_UNLISTED);
        $program = $this->program(['fullname' => 'Onboarding'], [$mine]);
        $this->allocate($program, $learner);
        $missing = (int) $DB->get_field_sql('SELECT MAX(id) FROM {course}') + 1000;

        $costs = [];
        foreach (['missing' => $missing, 'unlisted' => (int) $unlisted->id] as $label => $courseid) {
            $this->become($learner);
            $outcome = null;
            $costs[$label] = $this->reads(function () use ($courseid, &$outcome): void {
                $outcome = program_page::outcome($courseid);
            });
            $this->assertInstanceOf(\core\url::class, $outcome['redirect'], $label);
            $this->assertSame(
                (new \core\url('/course/view.php', ['id' => $courseid]))->out(false),
                $outcome['redirect']->out(false),
                $label
            );
            $this->assertSame([], $outcome['programs'], $label);
        }
        $this->assertSame($costs['missing'], $costs['unlisted'], 'A missing course and an unlisted one cost the same.');

        $this->become($learner);
        $this->assertSame(
            program_page::program_url((int) $program->id)->out(false),
            program_page::outcome((int) $mine->id)['redirect']->out(false),
            'Control: the learner\'s program course goes to the program.'
        );
    }

    /**
     * One program goes to its page, whether the course is locked there or not; a visitor and the guest account go to the course.
     *
     * @return void
     */
    public function test_one_program_goes_to_its_page(): void {
        $this->require_muprog();
        $learner = $this->getDataGenerator()->create_user();
        $first = $this->getDataGenerator()->create_course();
        $second = $this->getDataGenerator()->create_course();
        $program = $this->program(['fullname' => 'Onboarding'], [$first, $second]);
        $this->allocate($program, $learner);

        $this->become($learner);
        $this->assertTrue(access::get_program_courses()[(int) $second->id]['locked'], 'Precondition: locked.');
        foreach ([$first, $second] as $course) {
            $this->assertInstanceOf(\core\url::class, program_page::outcome((int) $course->id)['redirect']);
            $this->assertSame(
                (new \core\url('/admin/tool/muprog/my/program.php', ['id' => $program->id]))->out(false),
                program_page::outcome((int) $course->id)['redirect']->out(false)
            );
        }

        foreach (['visitor' => 0, 'guest' => guest_user()] as $label => $viewer) {
            $this->become($viewer);
            $this->assertSame(
                (new \core\url('/course/view.php', ['id' => $second->id]))->out(false),
                program_page::outcome((int) $second->id)['redirect']->out(false),
                "{$label}: no entry, the course page"
            );
        }
    }

    /**
     * Several programs are listed, each formatted in its own context, linked to its page, with its state line.
     *
     * The name carries an ampersand: escaped once by the template, never twice. The course's own
     * name is not printed.
     *
     * @return void
     */
    public function test_several_programs_are_listed(): void {
        global $PAGE;

        $this->require_muprog();
        $learner = $this->getDataGenerator()->create_user();
        $category = $this->getDataGenerator()->create_category(['name' => 'Programs here']);
        $before = $this->getDataGenerator()->create_course();
        $shared = $this->getDataGenerator()->create_course(['fullname' => 'Secret course name']);
        $first = $this->program(['fullname' => 'Safety & compliance', 'category' => 'Programs here'], [$shared]);
        $second = $this->program(['fullname' => 'Onboarding'], [$before, $shared]);
        $third = $this->program(['fullname' => 'Advanced'], [$shared]);
        $this->allocate($first, $learner);
        $this->allocate($second, $learner);
        $start = time() + DAYSECS;
        $this->getDataGenerator()->get_plugin_generator('tool_muprog')
            ->create_program_allocation(['programid' => $third->id, 'userid' => $learner->id, 'timestart' => $start]);

        $this->become($learner);
        $outcome = program_page::outcome((int) $shared->id);
        $this->assertNull($outcome['redirect']);
        $this->assertSame(
            [(int) $second->id, (int) $first->id, (int) $third->id],
            array_column($outcome['programs'], 'programid')
        );
        $system = (int) \core\context\system::instance()->id;
        $this->assertSame(
            [$system, (int) \core\context\coursecat::instance($category->id)->id, $system],
            array_column($outcome['programs'], 'contextid'),
            'Each program comes with its own context.'
        );

        $html = $PAGE->get_renderer('core')->render(new program_list($outcome['programs']));
        $this->assertStringContainsString('>Safety &amp; compliance</a>', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringContainsString(
            'href="' . s(program_page::program_url((int) $first->id)->out(false)) . '"',
            $html
        );
        $this->assertStringContainsString(get_string('programstate_available', 'local_unlistedcourses'), $html);
        $this->assertStringContainsString(get_string('programstate_afterprevious', 'local_unlistedcourses'), $html);
        $this->assertStringContainsString(s(get_string(
            'programstate_opens',
            'local_unlistedcourses',
            userdate($start, get_string('strftimedatetime', 'langconfig'))
        )), $html);
        $this->assertStringNotContainsString('Secret course name', $html);
    }

    /**
     * The page logs in without the guest account, sends the guest account home, and decides only after both.
     *
     * Read from the source: a visitor reaches require_login() with autologinguest off, the guest
     * account is redirected before program_page::outcome() is asked, and the course is never read.
     *
     * @return void
     */
    public function test_the_page_refuses_visitors_and_guests_before_it_asks(): void {
        global $CFG;

        $source = file_get_contents($CFG->dirroot . '/local/unlistedcourses/program.php');
        $this->assertNotFalse($source);
        $login = strpos($source, 'require_login(null, false);');
        $guest = strpos($source, "if (isguestuser()) {\n    redirect(new \\core\\url('/'));\n}");
        $outcome = strpos($source, 'program_page::outcome($courseid)');

        $this->assertNotFalse($login, 'The page does not log the visitor in, or lets them in as the guest account.');
        $this->assertNotFalse($guest, 'The page does not send the guest account home.');
        $this->assertNotFalse($outcome);
        $this->assertLessThan($guest, $login);
        $this->assertLessThan($outcome, $guest);
        $this->assertSame(1, preg_match_all('/::outcome\(\$/', $source), 'The page decides in a second place.');
        foreach (['get_course(', "'course'", 'course_get_format(', 'get_fast_modinfo('] as $read) {
            $this->assertStringNotContainsString($read, $source, "The page reads the course: {$read}");
        }
    }
}
