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
 * Course discoverability - Course restore support
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_unlistedcourses\discoverability;
use local_unlistedcourses\local\state_busy_exception;

/**
 * Restores the discoverability state into the target course.
 *
 * The write goes through set_state() like every other writer, so the publish
 * capability is checked there, against the restoring user - the task's user,
 * not $USER - in the target course. A restorer without it cannot publish
 * through a restore: when set_state() refuses, the target keeps the state it
 * already had (for a new course, the restore default; whatever it was for an
 * overwrite) and the refusal is logged. A restorer who holds it keeps the
 * backup's public state, exactly as they could set it by hand on the course
 * form. There is deliberately no clamp of an incoming public
 * state to listed ahead of that call: on an overwrite restore into an unlisted
 * course, such a clamp would turn a refusal into an un-hiding write.
 *
 * A write that finds the course's state held by another writer past the lock's
 * wait ({@see \local_unlistedcourses\local\state_lock}) is logged as well and
 * leaves the state as that writer leaves it: the rest of the course must still
 * restore. Only an existing course can meet one; nobody else can name a new
 * course's id yet.
 *
 * The element is written for every course ({@see backup_local_unlistedcourses_plugin}),
 * so the state follows the rule core applies to the visible flag - with one
 * exception: on a tool_uploadcourse template restore, Moodle keeps a visible
 * value given in the CSV over the template's, and no CSV column can do the same
 * for this state.
 *
 * A backup taken on a site without this plugin carries no element at all, and one
 * may carry a value that was not applied (unknown here, or a refused public). When
 * such a backup is restored as a new course, the course receives the site's
 * restore default ({@see discoverability::get_restore_default()}) from
 * after_execute_course(), which core calls on this object whether or not the
 * element was in course.xml. A restore into an existing course never receives
 * it: that course keeps the state it has.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_unlistedcourses_plugin extends restore_local_plugin {
    /** @var bool Whether a state from the backup was applied: set only after set_state() succeeded. */
    protected bool $stateapplied = false;

    /**
     * Declare the state path inside course.xml.
     *
     * @return restore_path_element[] The paths this plugin handles.
     */
    protected function define_course_plugin_structure() {
        return [
            new restore_path_element($this->get_namefor('state'), $this->get_pathfor('/state')),
        ];
    }

    /**
     * Restore the state row.
     *
     * The flag read by after_execute_course() records the effect, not the sight of the element: it is set
     * only once set_state() has succeeded. A value this version does not know, and a value set_state()
     * refuses (public, for a restorer without the publish capability), leave it false, so a new course
     * falls back to the restore default, which is listed or unlisted and never public.
     *
     * The site course has no state, and set_state() refuses it, but its backup carries the element
     * like every other course's, and core restores that backup over the site course with its
     * configuration overwritten: the element is skipped there before anything is asked. Nothing is
     * logged, as nothing was refused. after_execute_course() never reaches the site course either:
     * it acts only on TARGET_NEW_COURSE, and every new-course restore core offers (the restore page,
     * course copy, duplicate) creates the course first.
     *
     * @param array $data The parsed state element.
     * @return void
     */
    public function process_local_unlistedcourses_state($data) {
        if ((int) $this->task->get_courseid() === (int) SITEID) {
            return;
        }
        $data = (object) $data;
        $raw = isset($data->state) ? trim((string) $data->state) : '';
        // An empty or non-numeric value is not a state: an int cast would read it as 0, listed.
        if (!preg_match('/^-?\d+\z/', $raw)) {
            return;
        }
        $state = (int) $raw;
        if (!in_array($state, discoverability::states(), true)) {
            // A value this version does not know is skipped: the target keeps the state it has, or gets the default.
            return;
        }

        $courseid = (int) $this->task->get_courseid();
        $userid = (int) $this->task->get_userid();

        try {
            discoverability::set_state($courseid, $state, $userid);
            $this->stateapplied = true;
        } catch (\required_capability_exception $e) {
            $key = ($state === discoverability::STATE_PUBLIC) ? 'restore_publicclamped' : 'restore_statenotapplied';
            $this->task->log(get_string($key, 'local_unlistedcourses'), backup::LOG_WARNING);
        } catch (state_busy_exception $e) {
            /* Somebody else was writing this course's state for the whole wait. The rest of the
               course must still restore: the state is left as that writer leaves it, and said so. */
            $this->task->log(get_string('restore_statebusy', 'local_unlistedcourses'), backup::LOG_WARNING);
        }
    }

    /**
     * Give a new course the site's restore default when no state from the backup was applied.
     *
     * That covers a backup without the element, one whose value this version does not know and one
     * whose public value was refused to the restorer; the default is never public, so none of them
     * can end more visible than the admin chose.
     *
     * Core launches this after parsing course.xml for every processing object
     * registered on the course element (restore_structure_step::execute() calls
     * launch_after_execute_methods()), so it runs when the element was absent
     * too, which is the case it exists for. The course step runs only for a
     * new course, an overwrite of configuration or a template restore
     * ({@see restore_course_task::build()}); only the first gets the default.
     *
     * A busy state is logged and the course restores without the default, as in
     * {@see process_local_unlistedcourses_state()}: the new course's row exists before this
     * runs, so the default backfill, which inserts without the lock, can have written its first
     * row meanwhile, and a lock held past the timeout must not abort the whole restore.
     *
     * @return void
     */
    protected function after_execute_course() {
        if ($this->stateapplied || $this->task->get_target() != backup::TARGET_NEW_COURSE) {
            return;
        }
        $courseid = (int) $this->task->get_courseid();
        $userid = (int) $this->task->get_userid();
        // The default is never public, so the publish gate in set_state() is never reached from here.
        try {
            discoverability::set_state($courseid, discoverability::get_restore_default(), $userid);
        } catch (state_busy_exception $e) {
            $this->task->log(get_string('restore_statebusy', 'local_unlistedcourses'), backup::LOG_WARNING);
        }
    }
}
