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
 * Course discoverability - The state of a course and the gate for its public page
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_unlistedcourses;

use local_unlistedcourses\event\course_state_updated;
use local_unlistedcourses\local\id_chunks;
use local_unlistedcourses\local\state_busy_exception;
use local_unlistedcourses\local\state_lock;

/**
 * The discoverability state of a course: who may learn that it exists.
 *
 * Three states. LISTED, the default, is a course like any other. UNLISTED is
 * named only to people who are enrolled, have applied, could enrol right now
 * or are staff - the predicate in {@see access} decides that per viewer.
 * PUBLIC is the opposite direction: the course's landing page may be served
 * to visitors who are not logged in, on a site that forces login. Only a
 * course in a non-default state has a row; absence means listed.
 *
 * The capability check lives in set_state() and nowhere else. The course form
 * is one of four writers - the web service, tool_uploadcourse and course
 * restore all dispatch the same hook or call this class directly - so a check
 * placed in the form would be a check three of them route around. Only the
 * transitions that enter or leave the public state are gated here, on
 * local/unlistedcourses:publish: publishing a course to the internet is not
 * an editing act, and un-publishing one is that same decision reversed.
 * Moving between listed and unlisted carries no gate of its own, on purpose -
 * every caller is already behind moodle/course:update or the restore
 * capabilities, and core authorises the visible flag through those same gates
 * (restore applies it without asking moodle/course:visibility). A second gate
 * here would only ever refuse a restoring teacher, and refuse them in the
 * un-hiding direction.
 *
 * One exception: unpublish_after_move() takes a public row back to listed with no capability
 * asked, a restriction reachable only from {@see local\delete_move_guard}.
 *
 * A call that changes nothing needs no capability. That is what lets the
 * course form re-submit "public" from a frozen control when an editor who may
 * not publish saves an unrelated change: the save must never un-publish
 * silently, and it must never fail over a value the editor did not touch.
 *
 * Nothing here is cached beyond the request. The state feeds an access
 * decision, and the rest of the decision (enrolments, cohort membership,
 * enrolment windows) is deliberately uncached in {@see access} - a cross
 * request cache of the state alone would buy nothing and would add a second
 * place to keep coherent.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class discoverability {
    /** @var int The default: the course is listed like any other. */
    public const STATE_DEFAULT = 0;

    /** @var int Named only to people who are enrolled, have applied, could enrol, or are staff. */
    public const STATE_UNLISTED = 1;

    /** @var int The course's landing page may be served to visitors who are not logged in. */
    public const STATE_PUBLIC = 2;

    /** @var string The table holding the non-default states. */
    public const TABLE = 'local_unlistedcourses_state';

    /** @var string The capability that gates entering and leaving the public state. */
    public const CAPABILITY_PUBLISH = 'local/unlistedcourses:publish';

    /** @var string The setting holding the state a course created without an explicit one receives. */
    public const SETTING_DEFAULT = 'defaultstate';

    /** @var string The setting holding the state a new course restored from a backup without one receives. */
    public const SETTING_RESTORE_DEFAULT = 'restoredefaultstate';

    /** @var array Request cache of the state, keyed courseid => int. */
    private static array $states = [];

    /** @var array Request cache of the anonymous answer, keyed courseid => bool. */
    private static array $public = [];

    /**
     * The valid states.
     *
     * @return array List of the state constants.
     */
    public static function states(): array {
        return [self::STATE_DEFAULT, self::STATE_UNLISTED, self::STATE_PUBLIC];
    }

    /**
     * The states an administrator may choose as a default.
     *
     * Never public: publishing needs local/unlistedcourses:publish of whoever
     * creates or restores the course, and a web service call, a CSV upload or a
     * restore run by a user without it would be refused in set_state().
     *
     * @return array List of the state constants.
     */
    public static function default_states(): array {
        return [self::STATE_DEFAULT, self::STATE_UNLISTED];
    }

    /**
     * The state a course created without an explicit one receives.
     *
     * Read by {@see local\courseform}: the select's default for a new course, and
     * the state applied when create_course() is called without the element.
     *
     * @return int One of {@see default_states()}.
     */
    public static function get_creation_default(): int {
        return self::read_default(self::SETTING_DEFAULT);
    }

    /**
     * The state a new course restored from a backup that carries none receives.
     *
     * @return int One of {@see default_states()}.
     */
    public static function get_restore_default(): int {
        return self::read_default(self::SETTING_RESTORE_DEFAULT);
    }

    /**
     * Read a default setting, reading anything outside the choices as listed.
     *
     * An unset setting (a site that has not visited the upgrade's settings page
     * yet) and a value written by hand, public included, both read as listed,
     * which is what the plugin did before the settings existed.
     *
     * @param string $name The setting name.
     * @return int One of {@see default_states()}.
     */
    private static function read_default(string $name): int {
        $value = get_config('local_unlistedcourses', $name);
        if ($value === false || !is_numeric($value)) {
            return self::STATE_DEFAULT;
        }
        $value = (int) $value;
        return in_array($value, self::default_states(), true) ? $value : self::STATE_DEFAULT;
    }

    /**
     * Forget everything cached for this request.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$states = [];
        self::$public = [];
    }

    /**
     * The state of each of these courses, in the order given.
     *
     * One query for every id not already known in this request, which is the
     * shape {@see access::are_courses_discoverable()} needs for a listing, and
     * one per {@see id_chunks::SIZE} of them beyond that, so no list is too long
     * for the driver.
     * A course without a row is listed. A row holding a value outside the
     * known states reads as listed too, never as public: the table is the
     * gate for an anonymous page, so an unknown value fails closed.
     *
     * @param array $courseids Course ids.
     * @return array Map of courseid => state constant, in the order given.
     */
    public static function get_states(array $courseids): array {
        global $DB;

        $courseids = array_values(array_unique(array_map('intval', $courseids)));

        $unknown = [];
        foreach ($courseids as $courseid) {
            if (!array_key_exists($courseid, self::$states)) {
                $unknown[] = $courseid;
            }
        }
        if ($unknown) {
            $rows = id_chunks::read(
                $unknown,
                fn(array $chunk): array => $DB->get_records_list(self::TABLE, 'courseid', $chunk, '', 'courseid, state')
            );
            foreach ($unknown as $courseid) {
                $state = isset($rows[$courseid]) ? (int) $rows[$courseid]->state : self::STATE_DEFAULT;
                $state = in_array($state, self::states(), true) ? $state : self::STATE_DEFAULT;
                self::$states[$courseid] = $state;
            }
        }

        $states = [];
        foreach ($courseids as $courseid) {
            $states[$courseid] = self::$states[$courseid];
        }
        return $states;
    }

    /**
     * The state of one course.
     *
     * @param int $courseid The course id.
     * @return int One of the state constants.
     */
    public static function get_state(int $courseid): int {
        $states = self::get_states([$courseid]);
        return $states[$courseid];
    }

    /**
     * Whether the course is unlisted.
     *
     * This is the state only. Whether the current user may still discover an
     * unlisted course is {@see access::is_course_discoverable()}.
     *
     * @param int $courseid The course id.
     * @return bool True when the course is in the unlisted state.
     */
    public static function is_unlisted(int $courseid): bool {
        return self::get_state($courseid) === self::STATE_UNLISTED;
    }

    /**
     * The join and the column a bulk statement uses to read each course's own state beside its row.
     *
     * Use this, not {@see get_states()}, to read the state of a population.
     * get_states() hands the ids it is asked about to the database as an IN
     * list, one placeholder per id, which is the right shape for a page of
     * courses and the wrong one for a subtree of thousands: it stays correct past
     * the driver's parameter limit only by paying a statement per
     * {@see id_chunks::SIZE} ids, and the caller ships every id to the database.
     * A LEFT JOIN on this table carries no parameter at all, so a listing that
     * already runs one statement over {course} reads the state in that same
     * statement.
     *
     * The caller selects the column under a name of its own and compares it
     * against the STATE_* constants. Two rules travel with it: a course without
     * a row reads as the default (that is what the COALESCE is for), and a value
     * the table holds that is not one of the known states must be read as listed
     * and never as public - so an anonymous page tests `= STATE_PUBLIC` (an
     * unknown value fails that for free) and never `<> STATE_UNLISTED`.
     *
     * Both aliases are interpolated into SQL, so they are checked against the
     * shape of an identifier and anything else is refused before a statement
     * is built.
     *
     * @param string $coursealias The alias of the {course} table in the caller's statement.
     * @param string $alias The alias to give this table; must be unused in the caller's statement.
     * @return array{join: string, column: string} The LEFT JOIN clause and the COALESCEd state expression.
     * @throws \coding_exception When either alias is not a plain identifier.
     */
    public static function state_sql(string $coursealias, string $alias = 'lus'): array {
        foreach ([$coursealias, $alias] as $identifier) {
            // The end anchor is \z, not $: $ also matches before a final newline.
            if (!preg_match('/^[a-z][a-z0-9_]{0,29}\z/', $identifier)) {
                throw new \coding_exception('state_sql() aliases must be plain lowercase identifiers.');
            }
        }
        if ($coursealias === $alias) {
            throw new \coding_exception('state_sql() needs two different aliases.');
        }
        return [
            'join' => "LEFT JOIN {" . self::TABLE . "} {$alias} ON {$alias}.courseid = {$coursealias}.id",
            'column' => "COALESCE({$alias}.state, " . self::STATE_DEFAULT . ")",
        ];
    }

    /**
     * Whether the course's landing page may be served to a visitor who is not logged in.
     *
     * This is the gate for an anonymous page, so it delegates to no capability:
     * a course that is public in this table but hidden, or that sits inside a
     * hidden category, is not public. Core's own answer to "may this visitor see the
     * course" (core_course_category::can_view_course_info()) ends in a
     * capability check, and accesslib hard-denies every capability for user
     * id 0 while forcelogin is on - so the visibility half of that answer is
     * reproduced here, from the course row and the category path, with no
     * capability involved. Every category on the path must exist and be
     * visible; a missing ancestor fails closed.
     *
     * An unlisted category on the path refuses it too. That is not a second
     * rule but the same one: {@see category_access} admits a viewer through a
     * cohort membership, a role assignment or a capability, and an anonymous
     * visitor can hold none of the three, so a course inside an unlisted
     * category has nobody it could be served to anonymously. Answering
     * otherwise would let "public" quietly outrank the category above it.
     *
     * Independent of the viewer, unlike the predicates in {@see access}. One course
     * at a time; {@see are_public()} is the same answer for a whole listing and
     * holds the composition, which this hands over to so the two can never
     * disagree.
     *
     * @param int $courseid The course id.
     * @return bool True when the course may be served anonymously.
     */
    public static function is_public(int $courseid): bool {
        $answers = self::are_public([$courseid]);
        return $answers[$courseid] ?? false;
    }

    /**
     * Whether each of these courses may be served to a visitor who is not logged in.
     *
     * The batched form of {@see is_public()}, composing exactly the same answer
     * and costing four statements for a list of up to {@see id_chunks::SIZE}
     * ids: the state of the ids, the courses' own rows, the paths of the distinct
     * categories they sit in, and the visibility of the distinct categories on
     * those paths. The memoised unlisted ids are the fifth read, shared with the
     * rest of the plugin. Every IN list is bounded by what the caller asked for
     * or by the paths those ids carry, so an anonymous listing can ask about a
     * whole page at once; a longer list pays each of the four once per chunk of
     * that size rather than failing on the driver's parameter limit.
     *
     * Non-throwing, and false, for a course that is not there: the ids reaching
     * this come from an anonymous surface, so a missing course is an answer,
     * never an exception. Memoised per course for the request, with no viewer
     * in the key, because there is no viewer in the answer.
     *
     * @param array $courseids Course ids.
     * @return array Map of courseid => bool, deduplicated, in the order given.
     */
    public static function are_public(array $courseids): array {
        $courseids = array_values(array_unique(array_map('intval', $courseids)));
        $answers = [];
        $unknown = [];
        foreach ($courseids as $courseid) {
            if (array_key_exists($courseid, self::$public)) {
                $answers[$courseid] = self::$public[$courseid];
            } else {
                $unknown[] = $courseid;
            }
        }

        if ($unknown) {
            foreach (self::compose($unknown, null) as $courseid => $answer) {
                $answers[$courseid] = self::remember($courseid, $answer);
            }
        }

        $ordered = [];
        foreach ($courseids as $courseid) {
            $ordered[$courseid] = $answers[$courseid];
        }
        return $ordered;
    }

    /**
     * Whether each of these courses would be public if one category were not unlisted.
     *
     * The composition of {@see are_public()}, with that one category read as not unlisted and
     * nothing else changed, read from the database and memoised nowhere: the answer is about a
     * state that is not stored. {@see category_discoverability::relist_activations()} predicts
     * with it what taking that category out of the unlisted state would make public, with the
     * rule that will answer once the state is written rather than a copy of it.
     *
     * @param array $courseids Course ids.
     * @param int $relisted The category to read as not unlisted.
     * @return array Map of courseid => bool, deduplicated.
     */
    public static function would_be_public(array $courseids, int $relisted): array {
        $courseids = array_values(array_unique(array_map('intval', $courseids)));
        return $courseids ? self::compose($courseids, $relisted) : [];
    }

    /**
     * The public answer for each of these courses, read from the database, memoising nothing.
     *
     * @param array $courseids Course ids, deduplicated ints.
     * @param int|null $relisted A category to read as not unlisted, null for the categories as they are.
     * @return array Map of courseid => bool, for every id given.
     */
    private static function compose(array $courseids, ?int $relisted): array {
        global $DB;

        // One statement for the state of every id not already known in this request.
        $states = self::get_states($courseids);
        $answers = [];
        $candidates = [];
        foreach ($courseids as $courseid) {
            if ($states[$courseid] !== self::STATE_PUBLIC) {
                $answers[$courseid] = false;
            } else {
                $candidates[] = $courseid;
            }
        }

        // One statement for the candidates' own rows: their visibility and their category.
        $courses = $candidates
            ? id_chunks::read(
                $candidates,
                fn(array $chunk): array => $DB->get_records_list('course', 'id', $chunk, '', 'id, category, visible')
            )
            : [];
        $categories = [];
        foreach ($candidates as $courseid) {
            $course = $courses[$courseid] ?? null;
            if (!$course || !$course->visible) {
                $answers[$courseid] = false;
                continue;
            }
            $categories[$courseid] = (int) $course->category;
        }

        $paths = self::category_paths($categories);
        $visible = self::path_visibility($paths);
        foreach ($categories as $courseid => $categoryid) {
            $answers[$courseid] = self::path_is_public($paths[$categoryid] ?? [], $visible, $relisted);
        }
        return $answers;
    }

    /**
     * Memoise one anonymous answer for the rest of the request, and hand it back.
     *
     * @param int $courseid The course id.
     * @param bool $answer The answer.
     * @return bool The same answer.
     */
    private static function remember(int $courseid, bool $answer): bool {
        self::$public[$courseid] = $answer;
        return $answer;
    }

    /**
     * The path of every distinct category these courses sit in, in one statement.
     *
     * @param array $categories Map of courseid => categoryid.
     * @return array Map of categoryid => int[] path ids, missing for a category with no row.
     */
    private static function category_paths(array $categories): array {
        global $DB;

        $categoryids = array_values(array_unique($categories));
        if (!$categoryids) {
            return [];
        }

        $rows = id_chunks::read(
            $categoryids,
            fn(array $chunk): array => $DB->get_records_list('course_categories', 'id', $chunk, '', 'id, path')
        );
        $paths = [];
        foreach ($rows as $category) {
            $paths[(int) $category->id] = array_values(
                array_map('intval', array_filter(explode('/', (string) $category->path)))
            );
        }
        return $paths;
    }

    /**
     * The visibility of every distinct category named by these paths, in one statement.
     *
     * @param array $paths Map of categoryid => int[] path ids.
     * @return array Map of categoryid => record carrying visible, missing for an id with no row.
     */
    private static function path_visibility(array $paths): array {
        global $DB;

        $ids = [];
        foreach ($paths as $pathids) {
            foreach ($pathids as $pathid) {
                $ids[$pathid] = true;
            }
        }
        if (!$ids) {
            return [];
        }
        return id_chunks::read(
            array_keys($ids),
            fn(array $chunk): array => $DB->get_records_list('course_categories', 'id', $chunk, '', 'id, visible')
        );
    }

    /**
     * Whether a course's category path admits an anonymous visitor.
     *
     * Every category on it must exist and be visible, and none of them may be
     * unlisted. An empty path - a course whose category has vanished - fails
     * closed.
     *
     * @param array $ids The category ids on the path, ancestor first.
     * @param array $visible Map of categoryid => record carrying visible.
     * @param int|null $relisted A category to read as not unlisted, null for none ({@see would_be_public()}).
     * @return bool True when nothing on the path refuses it.
     */
    private static function path_is_public(array $ids, array $visible, ?int $relisted): bool {
        if (!$ids) {
            return false;
        }
        // Category id 0 is on no path, so without a relisted category nothing is taken out.
        if (array_intersect(array_diff($ids, [$relisted ?? 0]), category_discoverability::unlisted_ids())) {
            return false;
        }
        foreach ($ids as $pathid) {
            if (empty($visible[$pathid]) || !$visible[$pathid]->visible) {
                return false;
            }
        }
        return true;
    }

    /**
     * Set the state of a course.
     *
     * The one place the publish capability is checked - see the class
     * docblock for why it is here and not in the form. A call that does not
     * change the state returns without checking anything, and without a lock.
     * A change is read again, decided and written under the course's lock
     * ({@see local\state_lock}), so two writers of one course never decide on
     * the same stale row. Every change fires {@see course_state_updated}.
     *
     * @param int $courseid The course id. Not the site course.
     * @param int $state One of the state constants.
     * @param int|null $userid The user performing the change, null for the current user. Restore passes the
     *   restoring user, which is not necessarily $USER.
     * @return void
     * @throws \coding_exception On an unknown state or the site course.
     * @throws \required_capability_exception When the change enters or leaves the public state and the user may not
     *   publish courses here.
     * @throws \local_unlistedcourses\local\state_busy_exception When another writer of this course holds its lock past
     *   the timeout, or wrote its first row meanwhile without the lock; nothing is written.
     */
    public static function set_state(int $courseid, int $state, ?int $userid = null): void {
        global $USER;

        if (!in_array($state, self::states(), true)) {
            throw new \coding_exception("Unknown discoverability state '{$state}'.");
        }
        if ($courseid == SITEID) {
            throw new \coding_exception('The site course has no discoverability state.');
        }
        $context = \core\context\course::instance($courseid);
        $userid = $userid ?? (int) $USER->id;

        // Lock-free first: most calls change nothing (every course form save re-submits the state).
        [, $current] = self::read_row($courseid);
        if ($current === $state) {
            self::remember_unchanged($courseid, $state);
            return;
        }

        $lock = state_lock::course($courseid);
        try {
            // Read again under the lock: the capability decision and the write are about this row.
            [$row, $current] = self::read_row($courseid);
            if ($current === $state) {
                self::remember_unchanged($courseid, $state);
                return;
            }

            if ($current === self::STATE_PUBLIC || $state === self::STATE_PUBLIC) {
                require_capability(self::CAPABILITY_PUBLISH, $context, $userid);
            }

            self::write($courseid, $state, $current, $row, $userid, $context);
        } finally {
            $lock->release();
        }
    }

    /**
     * Take back to listed a public course that a category deletion has just made effective.
     *
     * For {@see local\delete_move_guard} alone, which calls it when core deleted a category with
     * its contents moved and the move, not a decision of somebody holding
     * local/unlistedcourses:publish, is what lets this course be served anonymously: the course
     * was public in its own row and inert before the deletion, and is effective after it. No
     * capability is asked because nothing is published here: the course goes from public to
     * listed, a restriction. Core's delete_move() checks no capability itself (the check is
     * can_move_content_to(), which the management page and the web service call before it): the
     * callers of core's deletion have passed core's own check, and this method asks nothing. It
     * cannot be used for any other transition.
     *
     * The row is read again under the course's lock, as {@see set_state()} reads it, and a course
     * that is no longer public there is left alone. The write is set_state()'s own, so
     * {@see course_state_updated} fires and every request cache is reset.
     *
     * Internal to the plugin: public only so that {@see local\delete_move_guard} can call it, and no
     * other caller, in this plugin or outside it, may.
     *
     * @param int $courseid The course id.
     * @param int $userid The user who deleted the category, named in the event.
     * @return void
     * @throws \local_unlistedcourses\local\state_busy_exception When another writer of this course holds its lock past
     *   the timeout; nothing is written.
     */
    public static function unpublish_after_move(int $courseid, int $userid): void {
        $context = \core\context\course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            return;
        }

        $lock = state_lock::course($courseid);
        try {
            [$row, $current] = self::read_row($courseid);
            if ($current !== self::STATE_PUBLIC) {
                return;
            }
            self::write($courseid, self::STATE_DEFAULT, $current, $row, $userid, $context);
        } finally {
            $lock->release();
        }
    }

    /**
     * Write a decided change of state, reset the caches and fire the event.
     *
     * The caller holds the course's lock and has decided the change on the row it read under it.
     *
     * The lock keeps out every writer that goes through this class, but not
     * {@see local\default_backfill}, which inserts without it on purpose and relies on the unique
     * key on courseid. Its row can land between the read under the lock and the insert here: that
     * is somebody else's state, set meanwhile, so nothing is overwritten and the caller hears
     * "busy", as it would for a held lock. Inside a caller's transaction the failed insert has
     * already aborted that transaction on PostgreSQL, so the original error goes back to its owner,
     * on every database family alike. The insert is {@see insert_row()}, called through static so
     * that state_lock_test can play the other writer.
     *
     * @param int $courseid The course id.
     * @param int $state The new state.
     * @param int $current The state the row held, read under the lock.
     * @param \stdClass|false $row The row read under the lock, false when there was none.
     * @param int $userid The user performing the change.
     * @param \core\context\course $context The course context.
     * @return void
     * @throws state_busy_exception When a first row was written meanwhile without the lock; nothing is written.
     * @throws \dml_write_exception When the insert fails for any other reason, or inside a transaction.
     */
    private static function write(
        int $courseid,
        int $state,
        int $current,
        \stdClass|false $row,
        int $userid,
        \core\context\course $context
    ): void {
        global $DB;

        if ($state === self::STATE_DEFAULT) {
            $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
        } else if ($row) {
            $row->state = $state;
            $row->usermodified = $userid;
            $row->timemodified = time();
            $DB->update_record(self::TABLE, $row);
        } else {
            try {
                static::insert_row((object) [
                    'courseid' => $courseid,
                    'state' => $state,
                    'usermodified' => $userid,
                    'timemodified' => time(),
                ]);
            } catch (\dml_write_exception $e) {
                if (!$DB->is_transaction_started() && $DB->record_exists(self::TABLE, ['courseid' => $courseid])) {
                    throw new state_busy_exception();
                }
                throw $e;
            }
        }

        // The discoverability answer for this course is a function of the state: forget it.
        access::reset_caches();
        self::$states[$courseid] = $state;

        course_state_updated::create([
            'context' => $context,
            'objectid' => $courseid,
            'userid' => $userid,
            'other' => ['oldstate' => $current, 'newstate' => $state],
        ])->trigger();
    }

    /**
     * Insert a course's first state row.
     *
     * The one statement of {@see write()} a test replaces, through a subclass whose set_state() reaches it by late
     * static binding, to play a writer that inserts first: the catch, the re-read and the busy-or-rethrow decision
     * stay in write(). Nothing else may override it.
     *
     * @param \stdClass $record The row: courseid, state, usermodified and timemodified.
     * @return int The new row's id.
     * @throws \dml_write_exception When the database refuses the insert, a row for the course already there included.
     */
    protected static function insert_row(\stdClass $record): int {
        global $DB;

        return (int) $DB->insert_record(self::TABLE, $record);
    }

    /**
     * Remember the state a call that changes nothing read, the request's answers reset if another request changed it.
     *
     * The state read is the stored one. When this request had remembered another, the row changed
     * behind it, and every answer this request composed from the old read (public, unlisted ids,
     * discoverability) is stale: they are reset with it, so get_state() and is_public() never
     * disagree within the request.
     *
     * @param int $courseid The course id.
     * @param int $state The state just read.
     * @return void
     */
    private static function remember_unchanged(int $courseid, int $state): void {
        if (array_key_exists($courseid, self::$states) && self::$states[$courseid] !== $state) {
            access::reset_caches();
        }
        self::$states[$courseid] = $state;
    }

    /**
     * The stored row of a course and the state it holds, an unknown value read as listed.
     *
     * @param int $courseid The course id.
     * @return array The row or false, then the state constant.
     */
    private static function read_row(int $courseid): array {
        global $DB;

        $row = $DB->get_record(self::TABLE, ['courseid' => $courseid]);
        $current = $row ? (int) $row->state : self::STATE_DEFAULT;
        $current = in_array($current, self::states(), true) ? $current : self::STATE_DEFAULT;
        return [$row, $current];
    }

    /**
     * Drop the state of a course core has deleted.
     *
     * Called from the course_deleted observer, {@see observer::course_deleted()}, which says why
     * it is not the before_course_deleted hook. No capability and no event: the course is gone,
     * and core's own deletion is the audited act.
     *
     * @param int $courseid The course id.
     * @return void
     */
    public static function on_course_deleted(int $courseid): void {
        global $DB;

        $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
        access::reset_caches();
    }
}
