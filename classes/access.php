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
 * Unlisted courses - Whether the current user may discover a course
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_unlistedcourses;

use local_unlistedcourses\local\id_chunks;

/**
 * Decides whether the current user may discover a course, and what they may do to join it.
 *
 * A course in the unlisted state ({@see discoverability}) is discoverable
 * only by someone who is actively enrolled, has an enrolment that starts later,
 * has an application pending or on its waiting list, is staff of the course,
 * waits for it in a live program of theirs ({@see get_program_courses()}),
 * could enrol right now, or will be enrolled on completing another course.
 * Everyone else must not learn that it exists, so the answer feeds course
 * listings, the enrolment page and anything else that would otherwise print its
 * name. The other two states (listed, public) are discoverable by anybody.
 * Whether a public course may be served to a visitor who is not logged in is
 * {@see discoverability::is_public()}, not this; {@see filter_courses_public()}
 * is the one method here that asks it, and it reads no $USER.
 *
 * Two questions about a viewer and a course are answered here for the themes
 * and blocks that print them: the relationship their enrolment rows give them
 * and the next action the course's enrolment methods offer them. The two are
 * independent: a viewer may hold a relationship and still be offered a route in.
 *
 * The supported API for other plugins is those answers and the constants that
 * name their values (RELATIONSHIP_*, NEXT_*, BLOCKED_*, GUEST_*):
 * {@see get_enrolment_state()} for one course, {@see get_next_action()} for one
 * course, {@see get_next_actions()} for a page of courses, and
 * {@see classify_enrolment()}, the pure per-row rule behind the first, for a
 * caller that already holds the rows. A plugin that depends on this one reads
 * enrolment state through them and never re-derives it; everything private here
 * may change. The discoverability predicates ({@see is_course_discoverable()},
 * {@see filter_courses()} and their kin) are the listing layer's.
 *
 * Current user only: enrol_self_plugin::can_self_enrol() reads $USER for its
 * cohort, existing-enrolment and capability checks and takes no user id, and a
 * reimplementation for another user would fail open as soon as it drifted from
 * the plugin. Tests switch users with setUser() instead.
 *
 * Two methods are decided by a copy of the plugin's own check rather than by
 * calling it, because the plugin renders its refusals or reads per instance what
 * a listing reads in bulk: enrol_self ({@see self_enrol_admits()}) and
 * enrol_conditional ({@see conditional_outcome()}, whose condition tree is still
 * evaluated by the plugin's engine). Each copy is held to its plugin by a parity
 * test and a fingerprint of the copied source.
 *
 * Nothing here is cached beyond the request. The answer depends on cohort
 * membership, which can change without an event: tool_dynamic_cohorts, for
 * one, writes cohort_members in bulk without firing cohort_member_added or
 * cohort_member_removed, so a cache invalidated by those events would keep
 * showing a course to someone just removed from the cohort that gated it. The
 * answer also depends on time(), through the enrolment window each enrol
 * plugin enforces.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class access {
    /** Enrolment relationship: an active enrolment, inside its window. */
    public const RELATIONSHIP_ENROLLED = 'enrolled';

    /** Enrolment relationship: an active enrolment on an enabled instance whose start date is still ahead. */
    public const RELATIONSHIP_SCHEDULED = 'scheduled';

    /** Enrolment relationship: an enrol_apply row that is not active and has not ended, an application awaiting a decision. */
    public const RELATIONSHIP_PENDING = 'pending';

    /** Enrolment relationship: an enrol_apply row on its waiting list (status 2) that has not ended. */
    public const RELATIONSHIP_WAITLISTED = 'waitlisted';

    /** Enrolment relationship: a suspended row on an enabled instance whose end date has not passed. */
    public const RELATIONSHIP_SUSPENDED = 'suspended';

    /** Enrolment relationship: a row on an enabled instance whose end date has passed. */
    public const RELATIONSHIP_EXPIRED = 'expired';

    /** Enrolment relationship: nothing that ties the user to the course. */
    public const RELATIONSHIP_NONE = 'none';

    /** Next action: at least one enrolment method would take the viewer now; the routes list them. */
    public const NEXT_OPEN = 'open';

    /** Next action: no route, but guest access is enabled, free or behind a key. */
    public const NEXT_GUEST = 'guest';

    /** Next action: no route and no guest access, but the viewer will be enrolled on completing another course. */
    public const NEXT_CONDITIONAL = 'conditional';

    /** Next action: an enrolment method exists for the viewer and refuses them now; the reason says why. */
    public const NEXT_BLOCKED = 'blocked';

    /** Next action: nothing on offer to this viewer. */
    public const NEXT_NONE = 'none';

    /** Why a method refuses: its enrolment window is not open yet, or has closed. */
    public const BLOCKED_WINDOW = 'window';

    /** Why a method refuses: it has no place left. */
    public const BLOCKED_FULL = 'full';

    /** Why a method refuses: it is restricted to a cohort the viewer is not a member of. */
    public const BLOCKED_COHORT = 'cohort';

    /** Why a method refuses: the viewer's own enrolment stands in the way, a row on that instance or one in the course. */
    public const BLOCKED_OWN_ROW = 'own_row';

    /** Why a method refuses: it takes no new enrolments, has no price, or refuses for a reason it does not tell. */
    public const BLOCKED_OFF = 'off';

    /** Guest access with no password. */
    public const GUEST_FREE = 'free';

    /** Guest access behind a key, asked for on entry. */
    public const GUEST_KEY = 'key';

    /** The user_enrolments status of an enrol_apply waiting-list row; that plugin's own constant may be absent. */
    private const APPLY_WAITLIST = 2;

    /** The rank of each relationship: when several rows exist the highest wins. */
    private const RELATIONSHIP_RANK = [
        self::RELATIONSHIP_ENROLLED => 6,
        self::RELATIONSHIP_SCHEDULED => 5,
        self::RELATIONSHIP_PENDING => 4,
        self::RELATIONSHIP_WAITLISTED => 3,
        self::RELATIONSHIP_SUSPENDED => 2,
        self::RELATIONSHIP_EXPIRED => 1,
        self::RELATIONSHIP_NONE => 0,
    ];

    /** The relationships that keep an unlisted course discoverable; suspended and expired do not. */
    private const DISCOVERABLE_RELATIONSHIPS = [
        self::RELATIONSHIP_ENROLLED,
        self::RELATIONSHIP_SCHEDULED,
        self::RELATIONSHIP_PENDING,
        self::RELATIONSHIP_WAITLISTED,
    ];

    /**
     * The strongest relationships that mean the viewer's own enrolment has lapsed, when they hold a row at all.
     *
     * None counts only beside a row: a row on a disabled method, or one that ends before it starts,
     * which core's is_enrolled($context, $user, '', true) refuses too. A viewer with no row is not
     * lapsed. {@see enrolment_has_lapsed()} applies both halves.
     */
    private const LAPSED_RELATIONSHIPS = [
        self::RELATIONSHIP_SUSPENDED,
        self::RELATIONSHIP_EXPIRED,
        self::RELATIONSHIP_NONE,
    ];

    /** The capability core asks to decide who still sees a hidden course; {@see is_staff()} reads it as staff. */
    private const STAFF_CAPABILITY = 'moodle/course:viewhiddencourses';

    /** The next actions that let the viewer into the course, and so keep an unlisted course discoverable. */
    private const ENROLABLE_ACTIONS = [self::NEXT_OPEN, self::NEXT_GUEST, self::NEXT_CONDITIONAL];

    /** The refusal reasons, the most useful to a learner first: when several methods refuse, the first wins. */
    private const BLOCKED_PRIORITY = [
        self::BLOCKED_WINDOW,
        self::BLOCKED_FULL,
        self::BLOCKED_COHORT,
        self::BLOCKED_OWN_ROW,
        self::BLOCKED_OFF,
    ];

    /**
     * The enrol plugins the next action has a rule for; any other method offers a learner nothing to act on.
     *
     * A route's kind is the plugin name, so enrol_conditional's route reads 'conditional': it shares
     * only its spelling with {@see NEXT_CONDITIONAL}, which stays enrol_coursecompleted's promise.
     */
    private const ROUTE_PLUGINS = ['self', 'apply', 'fee', 'paypal', 'guest', 'autoenrol', 'coursecompleted', 'conditional'];

    /** The enrol plugin of programs (enrol_muprog): one instance per program and course, enrol.customint1 naming the program. */
    private const PROGRAM_ENROL = 'muprog';

    /** The next action of a viewer who is offered nothing. */
    private const NO_NEXT_ACTION = [
        'type' => self::NEXT_NONE,
        'routes' => [],
        'guest' => null,
        'conditional' => null,
        'blocked' => null,
        'opens' => null,
    ];

    /** @var array Request cache of the enrolment relationship, keyed "userid:courseid" => classification. */
    private static array $enrolmentstate = [];

    /**
     * @var array Request cache of whether the viewer holds any user_enrolments row in the course, keyed
     *      "userid:courseid" => bool; written with $enrolmentstate, from the same rows, and never without it.
     */
    private static array $holdsrow = [];

    /**
     * @var array Request cache of whether the viewer holds a row on an enrol_muprog instance of the course, keyed
     *      "userid:courseid" => bool; written with $enrolmentstate, from the same rows. Every program entry is
     *      such a row, so without one the program is not asked.
     */
    private static array $programrow = [];

    /** @var array Request cache of the discoverability answer, keyed "userid:courseid" => bool. */
    private static array $discoverable = [];

    /** @var array Request cache of the course relationship, keyed "userid:courseid" => bool. */
    private static array $related = [];

    /** @var array Request cache of the next action, keyed "userid:courseid" => the answer of get_next_action(). */
    private static array $nextaction = [];

    /** @var array Request cache of the courses {@see prime_probe()} has read for, keyed "userid:courseid" => true. */
    private static array $probed = [];

    /** @var array Request cache of a course's enabled instances, keyed courseid => what enrol_get_instances() returns. */
    private static array $instances = [];

    /**
     * @var array Request cache of what the self-service rules read per viewer, keyed "userid:instanceid" => facts:
     *      {holdsrow, taken, incohort} for enrol_self, {holdsrow, taken} for enrol_conditional.
     */
    private static array $selffacts = [];

    /**
     * @var array Request cache of the viewer's program courses, keyed by user id => the whole answer of
     *      {@see get_program_courses()} for that viewer (every course, before any filter).
     */
    private static array $programs = [];

    /**
     * Forget everything cached for this request, both state caches included.
     *
     * Called by tests, by {@see discoverability::set_state()}, and by anything
     * that changes the current user's enrolments inside one request. The
     * category side is reset from here as well, because a listing answer is
     * composed from both: {@see category_access::reset_caches()} clears its own
     * memos and the category state behind them.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$discoverable = [];
        self::$related = [];
        self::$enrolmentstate = [];
        self::$holdsrow = [];
        self::$programrow = [];
        self::$nextaction = [];
        self::$probed = [];
        self::$instances = [];
        self::$selffacts = [];
        self::$programs = [];
        discoverability::reset_caches();
        category_access::reset_caches();
    }

    /**
     * Whether the current user may discover this course.
     *
     * The course's own state only: an unlisted category above it does not enter
     * this answer. Callers gate pages reached by link on it, such as
     * /enrol/index.php and /course/info.php, so a category rule here would stop
     * being a listing rule and become an enrolment block: somebody handed the
     * link to a course inside an unlisted category, who may enrol in it, must
     * still be able to. The category term applies to listings only, in
     * {@see filter_courses()}.
     *
     * @param int $courseid The course id.
     * @return bool True when the course may be named to this user.
     */
    public static function is_course_discoverable(int $courseid): bool {
        $answers = self::are_courses_discoverable([$courseid]);
        return $answers[$courseid] ?? true;
    }

    /**
     * Whether the current user may discover each of these courses.
     *
     * Resolves the state for every id in one query and then evaluates
     * eligibility only for the courses that are unlisted, normally a small
     * minority of a listing. Eligibility is the expensive half - relationship
     * queries, enrol_get_instances() and the per-instance enrol checks, none of
     * them cached by core - so it never runs over the whole page.
     *
     * The course's own state alone, like {@see is_course_discoverable()} and
     * for the same reason: the category term belongs to {@see filter_courses()}.
     *
     * Memoised per viewer and course. An unlisted course's answer is entirely a
     * property of the viewer - {@see eligible()} reads $USER through
     * is_enrolled(), has_capability() and can_self_enrol() - and setUser() and
     * "log in as" switch users inside one request.
     *
     * @param array $courseids Course ids.
     * @return array Map of courseid => bool, in the order given.
     */
    public static function are_courses_discoverable(array $courseids): array {
        global $USER;

        $courseids = array_values(array_unique(array_map('intval', $courseids)));
        $viewer = (int) $USER->id;
        $answers = [];

        $unknown = [];
        foreach ($courseids as $courseid) {
            $key = self::memo_key($viewer, $courseid);
            if (array_key_exists($key, self::$discoverable)) {
                $answers[$courseid] = self::$discoverable[$key];
            } else {
                $unknown[] = $courseid;
            }
        }
        if (!$unknown) {
            return $answers;
        }

        $states = discoverability::get_states($unknown);
        self::prime_probe(array_keys(array_filter(
            $states,
            fn(int $state): bool => $state === discoverability::STATE_UNLISTED
        )));
        foreach ($unknown as $courseid) {
            $answer = ($states[$courseid] === discoverability::STATE_UNLISTED) ? self::eligible($courseid) : true;
            self::$discoverable[self::memo_key($viewer, $courseid)] = $answer;
            $answers[$courseid] = $answer;
        }

        return $answers;
    }

    /**
     * The memo key of one answer.
     *
     * @param int $viewer The user the answer belongs to.
     * @param int $courseid The course id.
     * @return string The key.
     */
    private static function memo_key(int $viewer, int $courseid): string {
        // The viewer is half the key: setUser() and "log in as" switch users inside one request.
        return $viewer . ':' . $courseid;
    }

    /**
     * Keep only the courses the current user may discover in a listing.
     *
     * Accepts anything with an ->id, which covers both the stdClass records
     * and the core_course_list_element objects the course renderer passes
     * around, and preserves the incoming keys so a caller can keep paginating
     * with them. An item's ->category is trusted when it carries one, so it
     * must come from a record read in the current request: an item kept across
     * a move answers for its old category. {@see filter_courses_public()} reads
     * nothing off the item, the stricter rule an anonymous page needs.
     *
     * This is the one place the category term applies. A course whose category
     * is effectively unlisted is withheld here even when the course itself is
     * listed: unlisting a category has to withhold what is inside it. The same
     * course is not withheld by {@see is_course_discoverable()}, which gates the
     * enrolment page: a listing rule must not become an enrolment block.
     *
     * The relationships exempt a course from the category term - enrolled,
     * application pending, staff of the course, locked in a live program of the
     * viewer's ({@see get_program_courses()}) - so the people who already work
     * in a course keep it on their own listings. Being able to enrol right now
     * does not: an open self-enrolment instance is the normal case inside an
     * unlisted category, so honouring it here would leave the category rule
     * withholding nothing.
     *
     * @param array $courses Course records or list elements, any keys.
     * @return array The same array minus the courses this user must not discover.
     */
    public static function filter_courses(array $courses): array {
        if (!$courses) {
            return $courses;
        }

        $ids = [];
        foreach ($courses as $course) {
            $ids[] = (int) $course->id;
        }
        $categories = self::course_categories($courses);
        $catanswers = category_access::are_categories_discoverable(array_values($categories));

        // Every course either half of the rule will probe, read for at once: an unlisted one, and one its category withholds.
        $states = discoverability::get_states($ids);
        $probed = [];
        foreach ($ids as $courseid) {
            $withheld = !($catanswers[$categories[$courseid] ?? 0] ?? true);
            if ($withheld || $states[$courseid] === discoverability::STATE_UNLISTED) {
                $probed[] = $courseid;
            }
        }
        self::prime_probe($probed);
        $answers = self::are_courses_discoverable($ids);

        $kept = [];
        foreach ($courses as $key => $course) {
            $courseid = (int) $course->id;
            if (!($answers[$courseid] ?? true)) {
                continue;
            }
            $categoryid = $categories[$courseid] ?? 0;
            if (!($catanswers[$categoryid] ?? true) && !self::has_course_relationship($courseid)) {
                continue;
            }
            $kept[$key] = $course;
        }
        return $kept;
    }

    /**
     * Keep only the courses a visitor who is not logged in may be shown.
     *
     * The only predicate a page served to such visitors may use, and the one
     * method here that never consults the viewer: everything else in this class
     * is an answer about $USER. A course is kept when
     * {@see discoverability::are_public()} says so - its own state public, the
     * course visible, every category on its path existing and visible, and no
     * category on that path unlisted - so the answer is the same for a visitor,
     * an administrator and a crawler.
     *
     * A course whose own state is not public is dropped however public the
     * category around it is: a course reaches the internet only when somebody
     * holding the publish capability said so about that course. A listed course
     * inside a public category has no anonymous page to offer, and an unlisted
     * one is being withheld on purpose.
     *
     * Accepts anything with an ->id, which covers the course records and the
     * core_course_list_element objects a listing passes around, and preserves
     * the incoming keys. A ->category or ->visible carried by the item is not
     * read: those are the two fields a stale or hand-built list element gets
     * wrong, and trusting them would save one statement per request, not one
     * per course.
     *
     * @param array $courses Course records or list elements, any keys.
     * @return array The same array minus every course a visitor must not be shown.
     */
    public static function filter_courses_public(array $courses): array {
        if (!$courses) {
            return $courses;
        }

        $ids = [];
        foreach ($courses as $course) {
            $ids[] = (int) $course->id;
        }
        $answers = discoverability::are_public($ids);

        $kept = [];
        foreach ($courses as $key => $course) {
            // Fail closed: an id the predicate did not answer for is not served anonymously.
            if (!($answers[(int) $course->id] ?? false)) {
                continue;
            }
            $kept[$key] = $course;
        }
        return $kept;
    }

    /**
     * Vouch for the current user's relationship with these courses, for this request.
     *
     * A caller that has just read the {user_enrolments} table for a whole
     * subtree already knows which of its courses this user is enrolled in and
     * which ones hold an application of theirs. Handing that over fills the
     * relationship memo, so {@see filter_courses()} answers the category term
     * for those courses from memory instead of running is_enrolled() and the
     * pending-application query course by course - about one statement per
     * course, the one part of a listing that is not flat.
     *
     * Only true is ever written. The caller is vouching for a relationship it
     * read itself; it is not authoritative about the absence of one, because
     * being staff of a course is a relationship too and no enrolment table
     * carries it. An unprimed course is computed as usual.
     *
     * Keyed by the current viewer, like every other memo here: setUser() and
     * "log in as" switch users inside one request, and what was primed for one
     * of them must never answer for the next. {@see reset_caches()} drops it.
     *
     * @param array $enrolledcourseids Course ids this user holds an active enrolment in.
     * @param array $pendingcourseids Course ids this user has an application awaiting a decision in, on its
     *        waiting list included.
     * @param array $scheduledcourseids Course ids this user holds an active enrolment in that starts later.
     * @return void
     */
    public static function prime_relationships(
        array $enrolledcourseids,
        array $pendingcourseids = [],
        array $scheduledcourseids = []
    ): void {
        global $USER;

        if (self::refuses_viewer()) {
            // The memo is read before viewer_context(), so a visitor or the guest account must never reach it.
            return;
        }
        $viewer = (int) $USER->id;
        foreach (array_merge($enrolledcourseids, $pendingcourseids, $scheduledcourseids) as $courseid) {
            self::$related[self::memo_key($viewer, (int) $courseid)] = true;
        }
    }

    /**
     * Read, for a whole listing at once, the facts the per-course probe would read course by course.
     *
     * The probe ({@see eligible()} and {@see has_course_relationship()}) still decides every
     * course, in the same order and by the same rules; this only fills the memos it reads, so
     * a listing costs a fixed number of statements instead of about four per probed course:
     *
     * 1. the course contexts and the category context above each, with every enabled instance of
     *    those courses: the rows of enrol_get_instances($courseid, true), in its order and with its
     *    filter;
     * 2. every row the viewer holds, driven by their user id alone: the answer of
     *    {@see get_enrolment_state()} for each course, and the own-row test of enrol_self and
     *    enrol_conditional;
     * 3. the viewer's cohorts, only when a self enrolment instance restricts by one (an
     *    enrol_conditional instance never does: its cohort is a condition in its tree);
     * 4. one grouped count of the rows on every capped self or conditional instance.
     *
     * Staff is decided by {@see is_staff()}, the term {@see compute_course_relationship()} asks
     * first. Statements 2 to 4 are skipped for a course whose viewer is staff by moodle/course:view
     * or by the capability held above the course, which no enrolment row changes; a viewer who
     * holds it through a role in the course alone needs their own state, so their courses join
     * statement 2, which reads it for every course at once, and skip 3 and 4 once it shows their
     * enrolment has not lapsed. So a manager or a teacher of the category costs one statement, a
     * teacher by a role in the course two, and a teacher whose enrolment there has lapsed what
     * anybody else costs. 3 and 4 are skipped for a course its enrolment state already keeps too.
     * The conditions of an enrol_conditional instance are not read here: they
     * are evaluated per instance by {@see conditional_outcome()}, at whatever the conditions read
     * themselves. Nothing is primed with a value the per-course call could not have
     * produced: each memo holds what the statement it replaces reads, from the same rows. A course
     * that is not primed is computed as before, so priming is an optimisation, never a term.
     *
     * Keyed by the viewer, like every memo here, and dropped by {@see reset_caches()}. The
     * course ids go into one IN list up to {@see id_chunks::SIZE} of them, and statements 1 and
     * 4 run once per chunk of that size beyond it; the probe itself still costs per course, so
     * the probed courses of a listing (unlisted or in a withheld category) are what belongs here.
     *
     * @param array $courseids Course ids the probe is about to ask about.
     * @return void
     */
    private static function prime_probe(array $courseids): void {
        global $CFG, $DB, $USER;

        if (!$courseids || self::refuses_viewer()) {
            // A visitor and the guest account are refused before any of these facts is read.
            return;
        }
        $viewer = (int) $USER->id;
        $asked = [];
        foreach (array_unique(array_map('intval', $courseids)) as $courseid) {
            $key = self::memo_key($viewer, $courseid);
            if (isset(self::$probed[$key]) || (self::$related[$key] ?? false) === true) {
                continue;
            }
            self::$probed[$key] = true;
            $asked[] = $courseid;
        }
        if (!$asked) {
            return;
        }

        /* 1. The contexts and the enabled instances, one row per instance or per course without one.
           Keyed by an instance or a context, each of one course, so chunks merge into the same rows.
           Each row also carries the category context above its course, under aliases of its own,
           which the staff term asks the capability at (staff_without_enrolment()). */
        $ctxfields = \core\context_helper::get_preload_record_columns_sql('ctx');
        $parentcolumns = \core\context_helper::get_preload_record_columns('pctx');
        $parentfields = implode(', ', array_map(
            fn(string $column, string $alias): string => "{$column} AS parent{$alias}",
            array_keys($parentcolumns),
            $parentcolumns
        ));
        $records = id_chunks::read($asked, function (array $chunk) use ($DB, $ctxfields, $parentfields): array {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'crs');
            return $DB->get_records_sql(
                "SELECT COALESCE(e.id, -ctx.id) AS probekey, e.*, {$ctxfields}, {$parentfields}
                   FROM {context} ctx
              LEFT JOIN {course} c ON c.id = ctx.instanceid
              LEFT JOIN {context} pctx ON pctx.contextlevel = :categorylevel AND pctx.instanceid = c.category
              LEFT JOIN {enrol} e ON e.courseid = ctx.instanceid AND e.status = :enabled
                  WHERE ctx.contextlevel = :courselevel AND ctx.instanceid {$insql}
               ORDER BY ctx.instanceid, e.sortorder, e.id",
                $params + [
                    'enabled' => ENROL_INSTANCE_ENABLED,
                    'courselevel' => CONTEXT_COURSE,
                    'categorylevel' => CONTEXT_COURSECAT,
                ]
            );
        });
        /* The filter of enrol_get_instances($courseid, true): an enabled plugin whose code is present.
           A course without instances comes back as one row of nulls, which it drops first, so the
           course keeps []. The setting's empty entries (an empty value, a trailing comma) name no
           plugin, and the comparison is strict, so nothing reaches the file test without a name. */
        $enabled = array_filter(explode(',', (string) $CFG->enrol_plugins_enabled), fn(string $name): bool => $name !== '');
        foreach ($records as $record) {
            $courseid = (int) $record->ctxinstance;
            \core\context_helper::preload_from_record($record);
            // The site course has no category row above it: all nulls, which the preload ignores.
            $parent = new \stdClass();
            foreach ($parentcolumns as $alias) {
                $parent->{$alias} = $record->{'parent' . $alias};
                unset($record->{'parent' . $alias});
            }
            \core\context_helper::preload_from_record($parent);
            unset($record->probekey);
            self::$instances[$courseid] = self::$instances[$courseid] ?? [];
            if (
                $record->enrol === null
                || !in_array($record->enrol, $enabled, true)
                || !file_exists("$CFG->dirroot/enrol/$record->enrol/lib.php")
            ) {
                continue;
            }
            self::$instances[$courseid][$record->id] = $record;
        }

        /* Staff by a term no enrolment row can take away is settled here and reads nothing more; a
           capability held in the course alone needs the state statement 2 is about to give. */
        $open = [];
        $contexts = [];
        foreach ($asked as $courseid) {
            $context = self::viewer_context($courseid);
            if ($context && self::staff_without_enrolment($context) !== true) {
                $open[] = $courseid;
                $contexts[$courseid] = $context;
            }
        }
        if (!$open) {
            return;
        }

        // 2. Every row the viewer holds; rides the userid foreign key of {user_enrolments}.
        $rows = $DB->get_records_sql(
            "SELECT ue.id, ue.enrolid, ue.status, ue.timestart, ue.timeend,
                    e.courseid, e.enrol, e.status AS instancestatus
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid = :userid",
            ['userid' => $viewer]
        );
        $held = [];
        $bycourse = [];
        foreach ($rows as $row) {
            $held[(int) $row->enrolid] = true;
            $bycourse[(int) $row->courseid][] = $row;
        }

        $now = time();
        $selfinstances = [];
        $conditionalinstances = [];
        foreach ($open as $courseid) {
            $key = self::memo_key($viewer, $courseid);
            if (!isset(self::$enrolmentstate[$key])) {
                // The row memos travel with the state: enrolment_has_lapsed() and the program term trust them to.
                self::$enrolmentstate[$key] = self::strongest_state($bycourse[$courseid] ?? [], $now);
                self::$holdsrow[$key] = isset($bycourse[$courseid]);
                self::$programrow[$key] = self::holds_program_row($bycourse[$courseid] ?? []);
            }
            if (in_array(self::$enrolmentstate[$key]['type'], self::DISCOVERABLE_RELATIONSHIPS, true)) {
                continue;
            }
            // The rule itself, answered from the state just primed: staff ask no enrolment method.
            if (self::is_staff($contexts[$courseid])) {
                continue;
            }
            foreach (self::$instances[$courseid] ?? [] as $instance) {
                if ($instance->enrol === 'self') {
                    $selfinstances[] = $instance;
                } else if ($instance->enrol === 'conditional') {
                    $conditionalinstances[] = $instance;
                }
            }
        }
        if (!$selfinstances && !$conditionalinstances) {
            return;
        }

        // 3. The viewer's cohorts, when a self enrolment instance restricts by one.
        $restricted = false;
        $capped = [];
        foreach ($selfinstances as $instance) {
            // The loose tests of enrol_self_plugin::is_self_enrol_available(), so a field reads the same in both.
            if ($instance->customint5) {
                $restricted = true;
            }
            if ($instance->customint3 > 0) {
                $capped[] = (int) $instance->id;
            }
        }
        foreach ($conditionalinstances as $instance) {
            // Enrol_conditional keeps its limit where enrol_self does, and its customint5 means nothing.
            if ($instance->customint3 > 0) {
                $capped[] = (int) $instance->id;
            }
        }
        $cohorts = [];
        if ($restricted) {
            $cohorts = array_flip(array_map('intval', $DB->get_fieldset_select(
                'cohort_members',
                'cohortid',
                'userid = :userid',
                ['userid' => $viewer]
            )));
        }

        // 4. The rows on every capped instance: the count can_self_enrol() tests its limit against.
        $taken = [];
        if ($capped) {
            // Grouped by instance, so each count comes from the one chunk its instance is in.
            $taken = id_chunks::read($capped, function (array $chunk) use ($DB): array {
                [$capsql, $capparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cap');
                return $DB->get_records_sql_menu(
                    "SELECT ue.enrolid, COUNT(ue.id)
                       FROM {user_enrolments} ue
                      WHERE ue.enrolid {$capsql}
                   GROUP BY ue.enrolid",
                    $capparams
                );
            });
        }

        foreach ($selfinstances as $instance) {
            $id = (int) $instance->id;
            self::$selffacts[self::memo_key($viewer, $id)] = [
                'holdsrow' => isset($held[$id]),
                'taken' => (int) ($taken[$id] ?? 0),
                'incohort' => isset($cohorts[(int) $instance->customint5]),
            ];
        }
        foreach ($conditionalinstances as $instance) {
            $conditionalid = (int) $instance->id;
            self::$selffacts[self::memo_key($viewer, $conditionalid)] = [
                'holdsrow' => isset($held[$conditionalid]),
                'taken' => (int) ($taken[$conditionalid] ?? 0),
            ];
        }
    }

    /**
     * The category of each of these courses.
     *
     * Reads the category off the item when it carries one, which both a course
     * record and a core_course_list_element do, and falls back to one query for
     * the rest - so a caller handing over real records costs nothing here, and
     * an object carrying only an id is still safe to pass. A course that no
     * longer exists gets category 0, which has no row: while any category is
     * unlisted, the category term then refuses it to everybody but a site admin.
     *
     * @param array $courses Course records or list elements.
     * @return array Map of courseid => categoryid.
     */
    private static function course_categories(array $courses): array {
        global $DB;

        $categories = [];
        $missing = [];
        foreach ($courses as $course) {
            $courseid = (int) $course->id;
            if (isset($course->category)) {
                $categories[$courseid] = (int) $course->category;
            } else {
                $missing[] = $courseid;
            }
        }
        if ($missing) {
            $rows = id_chunks::read(
                $missing,
                fn(array $chunk): array => $DB->get_records_list('course', 'id', $chunk, '', 'id, category')
            );
            foreach ($missing as $courseid) {
                $categories[$courseid] = isset($rows[$courseid]) ? (int) $rows[$courseid]->category : 0;
            }
        }
        return $categories;
    }

    /**
     * Whether the current user is enrolled in, has applied to, is staff of, or could join this course.
     *
     * Every term but the last is a relationship the course already has with
     * this user, and they live in {@see has_course_relationship()} so the
     * category term in {@see filter_courses()} can ask for them on their own.
     * "Could join right now" is the one term that check deliberately does not
     * honour, which is why it stays here and nowhere else.
     *
     * @param int $courseid The course id.
     * @return bool True when the course may be named to this user.
     */
    private static function eligible(int $courseid): bool {
        if (self::has_course_relationship($courseid)) {
            return true;
        }

        // The visitor and guest guard in viewer_context() covers this last term as well.
        return self::viewer_context($courseid) !== null && self::can_enrol($courseid);
    }

    /**
     * Whether the current user already has a relationship with this course.
     *
     * Enrolled, enrolled from a later date, staff of it, an application pending or on its
     * waiting list, or locked in a live program of theirs ({@see get_program_courses()}, asked only
     * when their enrolment state is suspended and they hold an enrol_muprog row there) - the things
     * that keep a course on somebody's own listings whatever the category above it says.
     * Deliberately not {@see can_enrol()}: being able to join a course is not a relationship with it
     * ({@see filter_courses()} says why that matters).
     *
     * Memoised per viewer and course: setUser() and "log in as" switch users
     * inside one request, and this answer is entirely a property of the viewer.
     *
     * @param int $courseid The course id.
     * @return bool True when this user is enrolled or scheduled, is staff, has applied, or waits in a program.
     */
    private static function has_course_relationship(int $courseid): bool {
        global $USER;

        $key = self::memo_key((int) $USER->id, $courseid);
        if (!array_key_exists($key, self::$related)) {
            self::$related[$key] = self::compute_course_relationship($courseid);
        }
        return self::$related[$key];
    }

    /**
     * Work out the course relationship, with no memo in the way.
     *
     * @param int $courseid The course id.
     * @return bool True when this user is enrolled or scheduled, is staff, has applied, or waits in a program.
     */
    private static function compute_course_relationship(int $courseid): bool {
        global $USER;

        if ($courseid == SITEID) {
            // Everybody participates on the frontpage.
            return true;
        }

        $context = self::viewer_context($courseid);
        if (!$context) {
            return false;
        }

        /* Staff first, from the capability terms alone: a manager costs no statement, and a holder of the
           capability above the course costs at most the category context's row, which a listing has
           already read. Only a role in the course itself waits for the enrolment state, which the
           allow-list below reads anyway (the same memo). */
        if (self::is_staff($context)) {
            return true;
        }

        // An allow-list, not "anything but none": a suspended or ended enrolment ties nobody to an unlisted course.
        $state = self::get_enrolment_state($courseid)['type'];
        if (in_array($state, self::DISCOVERABLE_RELATIONSHIPS, true)) {
            return true;
        }

        /* A course the viewer waits for in a live program of theirs: {@see get_program_courses()} owns
           the rule. A locked program row is suspended, so the viewer's state is at least that, and it is
           a row holds_program_row() finds: the program is asked only then, so nobody else, a learner
           suspended by another method included, pays its statements. */
        $programrow = self::$programrow[self::memo_key((int) $USER->id, $courseid)] ?? false;
        if (
            $state === self::RELATIONSHIP_SUSPENDED
            && $programrow
            && (self::get_program_courses([$courseid])[$courseid]['locked'] ?? false)
        ) {
            return true;
        }

        /* Every row is_enrolled($context, $USER, '', true) counts - active, on an enabled instance,
           now inside its window - is one classify_enrolment() calls enrolled, which the test above
           already kept. What is left is core's own memo of an earlier answer, which is_enrolled()
           trusts before reading any row, so it is asked only when that memo holds the course: a
           course no row ties the viewer to costs no statement here, and the answer is still core's. */
        return isset($USER->enrol['enrolled'][$courseid]) && is_enrolled($context, $USER, '', true);
    }

    /**
     * Whether the current user is staff of a course: may see it without being enrolled.
     *
     * Staff keep the course. A manager is not enrolled and is usually not in the gating cohort,
     * so without this term an unlisted course would vanish from the listings of the people who
     * administer it.
     *
     * The two capabilities are core's own idioms for "may see this course without being
     * enrolled": moodle/course:view is what is_viewing() tests and what managers hold, and
     * {@see STAFF_CAPABILITY} is the one core consults to decide who still sees a hidden course -
     * held by teacher, editingteacher, coursecreator and manager. Site admins pass both.
     *
     * The second one does not make staff of a viewer whose own enrolment in the course has lapsed
     * - suspended, ended, or on a disabled method ({@see enrolment_has_lapsed()}) - unless it
     * reaches them from above the course: core keeps the role an enrolment gave after the
     * enrolment lapses, so the capability alone would keep naming the course to a teacher the
     * course has let go, while a student in the same state loses it. Such a viewer is judged like
     * anybody else with that enrolment state. A role in the course with no enrolment row at all
     * still makes staff.
     *
     * The one definition, asked by {@see compute_course_relationship()} and {@see prime_probe()}
     * alike. The enrolment state is read only when the capability terms leave the answer open; a
     * listing primes it in bulk.
     *
     * @param \core\context\course $context The course context.
     * @return bool True for staff of the course.
     */
    private static function is_staff(\core\context\course $context): bool {
        $answer = self::staff_without_enrolment($context);
        if ($answer !== null) {
            return $answer;
        }
        return !self::enrolment_has_lapsed((int) $context->instanceid);
    }

    /**
     * Whether the current user's own enrolment in the course has lapsed: rows, and none of them counts.
     *
     * Suspended, ended, or only on a disabled method (or ending before it starts), which
     * {@see classify_enrolment()} reads as none; a viewer with no row at all has not lapsed. Reads
     * the state through {@see get_enrolment_state()} first, which loads the row fact with it or
     * finds both primed by {@see prime_probe()}: no statement of its own.
     *
     * @param int $courseid The course id.
     * @return bool True when the viewer holds a row in the course and none of them ties them to it.
     */
    private static function enrolment_has_lapsed(int $courseid): bool {
        global $USER;

        $state = self::get_enrolment_state($courseid)['type'];
        $holdsrow = self::$holdsrow[self::memo_key((int) $USER->id, $courseid)] ?? false;
        return $holdsrow && in_array($state, self::LAPSED_RELATIONSHIPS, true);
    }

    /**
     * The staff answer as far as the capabilities give it, before any enrolment row is read.
     *
     * True for moodle/course:view in the course and for {@see STAFF_CAPABILITY} held at the
     * category above it (or higher): nothing about the viewer's enrolment in the course takes
     * either away. False without the capability in the course. Null when the capability comes
     * from the course alone, where a lapsed enrolment of the viewer's ends it. The category
     * context is read by statement 1 of {@see prime_probe()}, so a listing pays nothing here.
     *
     * @param \core\context\course $context The course context.
     * @return bool|null True or false when the enrolment state cannot change the answer, null when it decides.
     */
    private static function staff_without_enrolment(\core\context\course $context): ?bool {
        if (is_viewing($context)) {
            return true;
        }
        if (!has_capability(self::STAFF_CAPABILITY, $context)) {
            return false;
        }
        $parent = $context->get_parent_context();
        if ($parent && has_capability(self::STAFF_CAPABILITY, $parent)) {
            return true;
        }
        return null;
    }

    /**
     * Whether the current user may not be asked about any course: a visitor who is not logged in, or the guest account.
     *
     * One place for the visitor and guest guard of the per-course path ({@see viewer_context()})
     * and of the batch ({@see get_next_actions()}), so that neither can be written without it.
     *
     * @return bool True for a visitor or the guest account.
     */
    private static function refuses_viewer(): bool {
        /* Fail closed for visitors and guests before consulting any enrol plugin.
           enrol_apply's allow_apply() checks neither guest status nor a capability, so
           a guest would otherwise pass any apply instance without a cohort restriction,
           and can_self_enrol($instance, false) skips its own guest check. */
        return !isloggedin() || isguestuser();
    }

    /**
     * The course context, for a user entitled to be asked about one at all.
     *
     * One place for the visitor and guest guard, so that neither the
     * relationship half nor the enrolability half can be written without it.
     *
     * @param int $courseid The course id.
     * @return \core\context\course|null The context, or null for a visitor, a guest or a missing course.
     */
    private static function viewer_context(int $courseid): ?\core\context\course {
        if (self::refuses_viewer()) {
            return null;
        }

        $context = \core\context\course::instance($courseid, IGNORE_MISSING);
        return $context ?: null;
    }

    /**
     * Classify one user_enrolments row against a point in time.
     *
     * The single owner of the rule that turns an enrolment row into a relationship with the
     * course, so that this class and a caller that already reads the rows (a listing, a card)
     * cannot drift apart. Pure: no database, no $USER. The branches, in the order they are
     * tried:
     *
     * - none: a row on a disabled instance (a staff setting, which tells the learner nothing),
     *   whatever its plugin and status. Core's is_enrolled() reads no row of a disabled instance,
     *   and an application on one is no tie either: a method switched off for a course, or for one
     *   learner's row, ends the discovery it gave, as it does for every other method.
     * - pending and waitlisted: a row of an enabled enrol_apply instance that is not active and
     *   whose end date is unset or still ahead, an application awaiting a decision; waitlisted when
     *   the row is on the waiting list (status 2). That is enrol_apply's own queue rule, the
     *   authority on what awaits a decision: it does not read the start date, so it is tried before
     *   it. An approved enrolment re-suspended by the expiry sweep after its end date is not
     *   awaiting anything, and falls through to expired. enrol_apply writes an awaiting application
     *   with the suspended status, so a teacher who suspends an approved learner whose end date is
     *   unset or ahead puts the row back in that plugin's queue, and here it reads pending: on such
     *   an instance a learner stops discovering an unlisted course when they are unenrolled, their
     *   end date passes, or the instance is disabled, not when they are suspended.
     * - none: a row whose end date precedes its start date, which core skips as well.
     * - expired: any row whose end date has passed, whatever its status - an ended enrolment, an
     *   approved application the expiry sweep suspended, a waiting-list row the queue no longer
     *   counts.
     * - suspended: a row that is not active and has not ended - a suspended manual enrolment, or
     *   a self enrolment a teacher suspended.
     * - scheduled: an active row whose start date is still ahead. Core does not call this user
     *   enrolled yet, but an administrator decided they take part, so the course is theirs.
     * - enrolled: an active row, now inside its window.
     *
     * @param \stdClass $row A user_enrolments row joined with its instance: status, timestart,
     *        timeend, enrol (the plugin name) and instancestatus.
     * @param int $now The time to judge against.
     * @return array {type: one of the RELATIONSHIP_* constants, startsat: int, endsat: int}, the
     *         dates being the row's own timestart and timeend, 0 when unset and for none.
     */
    public static function classify_enrolment(\stdClass $row, int $now): array {
        $status = (int) $row->status;
        $timestart = (int) $row->timestart;
        $timeend = (int) $row->timeend;
        $none = ['type' => self::RELATIONSHIP_NONE, 'startsat' => 0, 'endsat' => 0];

        if ((int) $row->instancestatus !== ENROL_INSTANCE_ENABLED) {
            return $none;
        }

        // On an enabled instance, must agree with \enrol_apply\local\queue::is_awaiting_decision(), which is the same test.
        if ($status !== ENROL_USER_ACTIVE && $row->enrol === 'apply' && ($timeend === 0 || $timeend > $now)) {
            $type = ($status === self::APPLY_WAITLIST) ? self::RELATIONSHIP_WAITLISTED : self::RELATIONSHIP_PENDING;
            return ['type' => $type, 'startsat' => $timestart, 'endsat' => $timeend];
        }

        if ($timeend !== 0 && $timeend < $timestart) {
            return $none;
        }

        if ($status === self::APPLY_WAITLIST && $row->enrol === 'apply') {
            /* A waiting-list row whose end date has passed: the queue no longer counts it, so it
               is expired, the answer the end-date test below would give. It stays a branch of its
               own so the waiting list's whole rule reads in one place, next to its awaiting case. */
            return ['type' => self::RELATIONSHIP_EXPIRED, 'startsat' => $timestart, 'endsat' => $timeend];
        }
        if ($timeend !== 0 && $timeend <= $now) {
            return ['type' => self::RELATIONSHIP_EXPIRED, 'startsat' => $timestart, 'endsat' => $timeend];
        }
        if ($status !== ENROL_USER_ACTIVE) {
            return ['type' => self::RELATIONSHIP_SUSPENDED, 'startsat' => $timestart, 'endsat' => $timeend];
        }
        $type = $timestart > $now ? self::RELATIONSHIP_SCHEDULED : self::RELATIONSHIP_ENROLLED;
        return ['type' => $type, 'startsat' => $timestart, 'endsat' => $timeend];
    }

    /**
     * How the current user's enrolments tie them to a course, with the dates.
     *
     * One statement for the course, memoised per viewer. When several rows exist the highest rank
     * wins: enrolled, scheduled, pending, waitlisted, suspended, expired, none. The dates are the
     * winning row's own: between two scheduled rows the earlier start wins, which is the date the
     * user waits for; between two expired rows the later end wins, which is when their access
     * ended. It is the payload a surface needs to say "access opens on DATE" or "your enrolment
     * ended on DATE"; rendering is the caller's. A visitor or guest, and the site course, which has no rows, answer none
     * without a statement. Staff and "could enrol" are not enrolments and are not reported here.
     *
     * @param int $courseid The course id.
     * @return array {type: RELATIONSHIP_*, startsat: int, endsat: int}, as {@see classify_enrolment()}.
     */
    public static function get_enrolment_state(int $courseid): array {
        global $DB, $USER;

        $none = ['type' => self::RELATIONSHIP_NONE, 'startsat' => 0, 'endsat' => 0];
        if ($courseid == SITEID || !isloggedin() || isguestuser()) {
            return $none;
        }

        $key = self::memo_key((int) $USER->id, $courseid);
        if (isset(self::$enrolmentstate[$key])) {
            return self::$enrolmentstate[$key];
        }

        $rows = $DB->get_records_sql(
            "SELECT ue.id, ue.status, ue.timestart, ue.timeend, e.enrol, e.status AS instancestatus
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid = :userid
                AND e.courseid = :courseid",
            ['userid' => $USER->id, 'courseid' => $courseid]
        );

        // The row memos travel with the state: enrolment_has_lapsed() and the program term trust them to.
        self::$enrolmentstate[$key] = self::strongest_state($rows, time());
        self::$holdsrow[$key] = (bool) $rows;
        self::$programrow[$key] = self::holds_program_row($rows);
        return self::$enrolmentstate[$key];
    }

    /**
     * Whether one course's rows include one a program could hold.
     *
     * A row on an enrol_muprog instance: {@see read_program_courses()} reads nothing else, so a course
     * without one has no program entry and its viewer pays no program statement for it. Only the
     * method is read; the instance and row terms stay {@see read_program_courses()}'s alone.
     *
     * @param array $rows The viewer's user_enrolments rows of one course, each with its enrol (the plugin name).
     * @return bool True when one of them is such a row.
     */
    private static function holds_program_row(array $rows): bool {
        foreach ($rows as $row) {
            if ($row->enrol === self::PROGRAM_ENROL) {
                return true;
            }
        }
        return false;
    }

    /**
     * The relationship a course's rows give the viewer: the rule of {@see get_enrolment_state()}.
     *
     * One place for it, so that the per-course read and {@see prime_probe()} cannot drift apart.
     *
     * @param array $rows The viewer's user_enrolments rows of one course, each as {@see classify_enrolment()} reads it.
     * @param int $now The time to judge against.
     * @return array {type: RELATIONSHIP_*, startsat: int, endsat: int}.
     */
    private static function strongest_state(array $rows, int $now): array {
        $best = ['type' => self::RELATIONSHIP_NONE, 'startsat' => 0, 'endsat' => 0];
        foreach ($rows as $row) {
            $state = self::classify_enrolment($row, $now);
            $stronger = self::RELATIONSHIP_RANK[$state['type']] > self::RELATIONSHIP_RANK[$best['type']];
            $sametype = $state['type'] === $best['type'];
            $earlier = $sametype && $state['type'] === self::RELATIONSHIP_SCHEDULED && $state['startsat'] < $best['startsat'];
            $later = $sametype && $state['type'] === self::RELATIONSHIP_EXPIRED && $state['endsat'] > $best['endsat'];
            if ($stronger || $earlier || $later) {
                $best = $state;
            }
        }
        return $best;
    }

    /**
     * The current user's courses in their live programs (enrol_muprog), and which of them are locked.
     *
     * Allocating a user to a program gives them, at once, a suspended user_enrolments row on the
     * program's enrol_muprog instance of every course in it; the program's own sync activates a row
     * once the allocation has started and the previous item is complete, and suspends it again when
     * the allocation is archived or ends. A suspended row alone cannot tell "waiting to open" from
     * "ended": the allocation can, so this reads it. A program counts for a course when ALL of these
     * hold:
     *
     * - the viewer holds a row on an enabled enrol_muprog instance of the course (whatever the row's
     *   status), whose customint1 names the program;
     * - the viewer's own allocation to that program is not archived and has not ended (its end date
     *   unset or still ahead);
     * - the program is neither archived nor a draft;
     * - the program still holds the course as an item;
     * - the row's own end date is unset or still ahead. Tool_muprog writes none (an allocation's end is
     *   on the allocation) and its sync never rewrites one, so a date put there by other code stays,
     *   and core grants nothing through that row once it has passed.
     *
     * Per program, `locked` is true when that row is not active, and `opensat` is the allocation's
     * start date when the entry is locked and that date is still ahead, else 0 (locked until the
     * previous item is complete, or not locked). Per course, `locked` is true when the strongest
     * relationship of ALL the viewer's rows in the course ({@see strongest_state()}) is suspended AND
     * at least one program entry is locked: an enrolment that is active, starts later, or awaits a
     * decision, by any method, wins over the program. The precedence lives here; a consumer reads
     * `locked` and never re-derives it.
     *
     * A self-allocation the viewer could still make, and a request awaiting approval, are no entry:
     * only an allocation is.
     *
     * Empty for a visitor or the guest account (without a statement), and when programs are not
     * available on the site: enrol_muprog disabled, or tool_muprog's tables absent (enrol_muprog
     * installs and enables itself without them). Neither plugin is asked anything: their tables are
     * read, as their own sync reads them, and none of their classes is named.
     *
     * At most two statements per viewer per request, both driven by the viewer's user id, with no
     * list of courses: the viewer's program rows, and, only when there is one, every row the viewer
     * holds (the strongest state per course). Memoised per viewer for the whole set, whatever
     * $courseids asks, and dropped by {@see reset_caches()}. Nothing is cached across requests: an
     * allocation that ends changes no user_enrolments row.
     *
     * @param array|null $courseids Course ids to answer for; null for every program course of the viewer.
     * @return array courseid => {locked: bool, programs: list of {programid: int, name: string, locked: bool,
     *         opensat: int}}, programs ordered by opensat 0 first, then opensat ascending, then name, then
     *         programid. A course with no program entry is absent. `name` is the program's stored full name:
     *         unformatted and unescaped, so a consumer passes it through format_string() with the program's
     *         context (tool_muprog_program.contextid) and escapes it for where it is printed, as
     *         {@see \local_unlistedcourses\output\program_list} and its template do.
     */
    public static function get_program_courses(?array $courseids = null): array {
        global $USER;

        if (self::refuses_viewer()) {
            return [];
        }
        $viewer = (int) $USER->id;
        if (!array_key_exists($viewer, self::$programs)) {
            self::$programs[$viewer] = self::read_program_courses($viewer);
        }
        $all = self::$programs[$viewer];
        if ($courseids === null) {
            return $all;
        }

        $answer = [];
        foreach (array_unique(array_map('intval', $courseids)) as $courseid) {
            if (isset($all[$courseid])) {
                $answer[$courseid] = $all[$courseid];
            }
        }
        return $answer;
    }

    /**
     * The address of the page that sends the current user to their program for a course.
     *
     * For a consumer that links a course the viewer waits for in a program. The page itself decides
     * where it goes, from {@see get_program_courses()} for whoever opens it: the course page when
     * they hold no program entry there, the one program's page, or a list of their programs.
     *
     * @param int $courseid The course id.
     * @return \core\url The page's address.
     */
    public static function program_page_url(int $courseid): \core\url {
        return new \core\url('/local/unlistedcourses/program.php', ['courseid' => $courseid]);
    }

    /**
     * Whether programs can be read on this site: enrol_muprog enabled, every tool_muprog table that
     * {@see read_program_courses()} reads present, and the program table carrying the draft column,
     * which a later 5.3 build of tool_muprog added.
     *
     * @return bool True when the program tables may be read.
     */
    private static function programs_available(): bool {
        global $DB;

        // Enrol_muprog enables itself on install and does not need tool_muprog, whose tables are read.
        // The column is asked after the tables: field_exists() throws on a missing table.
        $dbman = $DB->get_manager();
        return enrol_is_enabled(self::PROGRAM_ENROL)
            && $dbman->table_exists('tool_muprog_allocation')
            && $dbman->table_exists('tool_muprog_program')
            && $dbman->table_exists('tool_muprog_item')
            && $dbman->field_exists('tool_muprog_program', 'draft');
    }

    /**
     * Read one viewer's program courses: the rule of {@see get_program_courses()}, with no memo in the way.
     *
     * @param int $viewer The user id.
     * @return array The answer of {@see get_program_courses()} for every program course of the viewer.
     */
    private static function read_program_courses(int $viewer): array {
        global $DB;

        if (!self::programs_available()) {
            return [];
        }

        $now = time();
        // One condition per line: each is a guard of its own.
        $entries = $DB->get_records_sql(
            "SELECT ue.id, ue.status, e.courseid, e.customint1 AS programid, a.timestart, p.fullname
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
               JOIN {tool_muprog_allocation} a ON a.programid = e.customint1
               JOIN {tool_muprog_program} p ON p.id = a.programid
              WHERE ue.userid = :userid
                AND a.userid = ue.userid
                AND e.enrol = :plugin
                AND e.status = :enabled
                AND (ue.timeend = 0 OR ue.timeend > :rowend)
                AND a.archived = 0
                AND (a.timeend IS NULL OR a.timeend > :now)
                AND p.archived = 0
                AND p.draft = 0
                AND EXISTS (SELECT 1 FROM {tool_muprog_item} i WHERE i.programid = p.id AND i.courseid = e.courseid)",
            [
                'userid' => $viewer,
                'plugin' => self::PROGRAM_ENROL,
                'enabled' => ENROL_INSTANCE_ENABLED,
                'rowend' => $now,
                'now' => $now,
            ]
        );
        if (!$entries) {
            return [];
        }

        $bycourse = [];
        foreach ($entries as $entry) {
            $locked = (int) $entry->status !== ENROL_USER_ACTIVE;
            $timestart = (int) $entry->timestart;
            // Enrol_muprog keeps one instance per program and course, so one entry per pair.
            $bycourse[(int) $entry->courseid][(int) $entry->programid] = [
                'programid' => (int) $entry->programid,
                'name' => (string) $entry->fullname,
                'locked' => $locked,
                'opensat' => ($locked && $timestart > $now) ? $timestart : 0,
            ];
        }

        // Every row the viewer holds, as prime_probe() reads them: the strongest state of each program course.
        $rows = $DB->get_records_sql(
            "SELECT ue.id, ue.status, ue.timestart, ue.timeend, e.courseid, e.enrol, e.status AS instancestatus
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid = :userid",
            ['userid' => $viewer]
        );
        $rowsbycourse = [];
        foreach ($rows as $row) {
            $rowsbycourse[(int) $row->courseid][] = $row;
        }

        $answer = [];
        ksort($bycourse);
        foreach ($bycourse as $courseid => $programs) {
            $programs = array_values($programs);
            usort($programs, fn(array $a, array $b): int => self::program_order($a) <=> self::program_order($b));
            $state = self::strongest_state($rowsbycourse[$courseid] ?? [], $now)['type'];
            $anylocked = in_array(true, array_column($programs, 'locked'), true);
            $answer[$courseid] = [
                'locked' => $state === self::RELATIONSHIP_SUSPENDED && $anylocked,
                'programs' => $programs,
            ];
        }
        return $answer;
    }

    /**
     * The sort key of one program entry: opensat ascending, so 0 first, then name, then programid.
     *
     * @param array $entry A program entry of {@see get_program_courses()}.
     * @return array The key, compared with the spaceship operator.
     */
    private static function program_order(array $entry): array {
        // Opensat is never negative, so ascending order already puts the entries without a date first.
        return [$entry['opensat'], $entry['name'], $entry['programid']];
    }

    /**
     * What the current user may do next to join this course, asking each enrolment method its own question.
     *
     * Independent of the relationship: a viewer who is enrolled from a later date, has applied,
     * or is suspended may still be offered another route in, which is core's default and the
     * teacher's choice through each method's own settings. The summary, best first:
     *
     * - open: at least one route would take the viewer now; `routes` lists every one, in the
     *   course's own order of methods.
     * - guest: no route, but an enabled guest instance; `guest` is free when one asks for no key.
     * - conditional: no route and no guest access, but an enrol_coursecompleted instance inside
     *   its window, for a viewer actively enrolled in the course it names; the viewer will be
     *   enrolled on completing that course.
     * - blocked: no offer, but a method that exists for the viewer refuses them now; `blocked`
     *   carries the most useful reason ({@see BLOCKED_PRIORITY}).
     * - none: nothing on offer. A visitor who is not logged in, the guest account, a missing
     *   course and the site course answer none without asking any plugin.
     *
     * `guest` and `conditional` describe offers and are filled whenever one exists, whatever the
     * summary; `blocked` is filled only when the summary is blocked.
     *
     * `opens` is when a refused route would take the viewer: the earliest enrolment start date
     * still ahead among the instances whose ONLY refusal is that their window has not opened yet.
     * Each such instance is asked again by the same rule, as if its window were open
     * ({@see opening_date()}), and counts when it then offers a route (self, apply, fee, paypal,
     * autoenrol, conditional). An instance that would still refuse - full, a cohort, the viewer's
     * own row, new enrolments off, the self enrolment capability, autoenrol's rule, the conditions
     * of enrol_conditional as they stand now - gives no date, nor does a window that has closed or
     * one that ends before it starts, nor enrol_coursecompleted, which offers no route. A date
     * condition inside an enrol_conditional tree gives no date either: the engine has no API that
     * says when a tree will be met. Filled only when the summary is blocked; `blocked` stays the most useful
     * reason across the instances, so it reads window unless another instance's refusal outranks
     * it, and a consumer that shows the date reads `opens`, never `blocked`. Like an open route, a
     * date says when the instance's own rule admits the viewer, not that a key, a payment or an
     * enrolment by another method will not stand in the way. Consumers print this date and never
     * work one out themselves: the rule lives here.
     *
     * The methods and what each is asked - the question its own enrolment page asks:
     *
     * - self (route): can_self_enrol(), strictly true.
     * - apply (route): allow_apply() and the places limit, on an instance where the viewer holds
     *   no row. The branch mirrors the landing-page resolver of theme_dimensions
     *   (theme_dimensions\local\landing\resolver); keep the two in step.
     * - fee and paypal (route): the conditions their enrol_page_hook() tests before it offers the
     *   payment button - no row of the viewer's on the instance, the enrolment window open, and a
     *   cost - which the same theme resolver mirrors for fee.
     * - guest: any enabled instance. A key, when set, is asked for on entry.
     * - autoenrol (route): the plugin's own enrol_allowed(), the check behind its enrolment page
     *   and its enrol-me link: its rule, its window, its limit and the viewer's enrolments.
     * - coursecompleted: an instance inside its window on which the viewer holds no row, for a
     *   viewer actively enrolled in the course it names. Anyone else has no tie to the
     *   prerequisite and is offered nothing by it, not even a refusal: naming the course to them
     *   would defeat the unlisting.
     * - conditional (route; enrol_conditional): {@see conditional_outcome()}, a copy of the
     *   plugin's can_self_enrol($instance, false) - window, new enrolments, own row, places, the
     *   enrol/conditional:enrolself capability - with the condition tree evaluated through the
     *   plugin's evaluate_conditions(), admitted only when met (an unknown result refuses). Its
     *   route kind is 'conditional', the plugin name; it has nothing to do with the conditional
     *   summary above, which is enrol_coursecompleted's.
     *
     * The reason of a refusal is read from the instance in the plugin's own order of checks,
     * after the plugin said no; a refusal those fields do not explain (the self enrolment
     * capability, autoenrol's rule, enrol_conditional's capability or conditions) is off.
     *
     * This answers what may be done, not whether the course may be named: a caller that prints
     * it for a course in a listing must already have filtered the listing with
     * {@see filter_courses()}. Statements per instance; for a page of courses use
     * {@see get_next_actions()}. Memoised per viewer and course.
     *
     * @param int $courseid The course id.
     * @return array {type: NEXT_*, routes: array of {kind: the enrol plugin name, instanceid: int},
     *         guest: GUEST_*|null, conditional: {prerequisiteid: int, instanceid: int}|null,
     *         blocked: BLOCKED_*|null, opens: int|null, a timestamp}.
     */
    public static function get_next_action(int $courseid): array {
        global $USER;

        $key = self::memo_key((int) $USER->id, $courseid);
        if (!array_key_exists($key, self::$nextaction)) {
            self::$nextaction[$key] = self::evaluate_next_action($courseid, true);
        }
        return self::$nextaction[$key];
    }

    /**
     * Whether the course's next action for the current user lets them in: open, guest or conditional.
     *
     * The same evaluation as {@see get_next_action()}, without working out why a refusing method
     * refuses: those are the statements a listing probing unrelated unlisted courses would pay
     * for an answer it never reads.
     *
     * @param int $courseid The course id.
     * @return bool True when at least one instance offers this user a way in.
     */
    private static function can_enrol(int $courseid): bool {
        global $USER;

        $key = self::memo_key((int) $USER->id, $courseid);
        $answer = self::$nextaction[$key] ?? self::evaluate_next_action($courseid, false);
        return in_array($answer['type'], self::ENROLABLE_ACTIONS, true);
    }

    /**
     * Ask every enabled instance of the course what it offers the current user, and summarise.
     *
     * @param int $courseid The course id.
     * @param bool $withreasons Whether to work out why a refusing method refuses.
     * @return array The answer, shaped as {@see get_next_action()}'s; blocked and opens are null when reasons were skipped.
     */
    private static function evaluate_next_action(int $courseid, bool $withreasons): array {
        global $CFG;

        if ($courseid == SITEID || self::viewer_context($courseid) === null) {
            return self::NO_NEXT_ACTION;
        }

        require_once($CFG->dirroot . '/enrol/self/lib.php');

        $now = time();
        $outcomes = [];
        // What prime_probe() read for a listing is what enrol_get_instances() would return, in its order.
        foreach (self::$instances[$courseid] ?? enrol_get_instances($courseid, true) as $instance) {
            $plugin = enrol_get_plugin($instance->enrol);
            if (!$plugin) {
                continue;
            }
            $outcome = self::instance_outcome($instance, $plugin, $now, $withreasons);
            if ($outcome === null) {
                continue;
            }
            if ($withreasons && $outcome['type'] === self::NEXT_BLOCKED) {
                $outcome['opens'] = self::opening_date(
                    $instance,
                    $now,
                    fn(\stdClass $opened): bool =>
                        (self::instance_outcome($opened, $plugin, $now, false)['type'] ?? null) === self::NEXT_OPEN
                );
            }
            $outcomes[] = $outcome;
        }
        return self::summarise($outcomes);
    }

    /**
     * What one enabled instance offers the current user, asking the plugin's own methods.
     *
     * The methods outside core are optional here. allow_apply(), enrol_allowed() and
     * evaluate_conditions() are called through the plugin object behind is_callable(), because a
     * build without them may be installed and naming a class of theirs (or of
     * local_enrolconditions, enrol_conditional's engine) would need the autoloader to find it; a
     * build without the method offers nothing. coursecompleted is read from its instance alone.
     * The applicant limit is checked separately because allow_apply() does not check it.
     * enrol_conditional is decided by {@see conditional_outcome()}, the one rule every door of
     * this class asks about that method.
     *
     * Every method but guest also enforces an enrolment window, and some a places limit, so an
     * unlisted course disappears from the listing while its window is shut or once it is full.
     * That is deliberate - for enrol_self it is the answer core's own enrolment icons give - but
     * it does make the listing time-dependent.
     *
     * @param \stdClass $instance Enrol instance, enabled, of an enabled plugin.
     * @param \enrol_plugin $plugin The instance's plugin.
     * @param int $now The time windows are judged against.
     * @param bool $withreasons Whether to work out why a refusing method refuses.
     * @return array|null The outcome ({@see outcome()}), or null when the instance offers this viewer nothing to act on.
     */
    private static function instance_outcome(
        \stdClass $instance,
        \enrol_plugin $plugin,
        int $now,
        bool $withreasons
    ): ?array {
        global $USER;

        if ($instance->enrol === 'self') {
            /* Strictly === true: can_self_enrol() returns true, an error string, or
               null - the last when customint5 points at a deleted cohort, which
               cohort_delete_cohort() never clears. Only === true fails closed. */
            $facts = self::$selffacts[self::memo_key((int) $USER->id, (int) $instance->id)] ?? null;
            $admits = $facts !== null
                ? self::self_enrol_admits($instance, $facts)
                : $plugin->can_self_enrol($instance, false) === true;
            if ($admits) {
                return self::outcome($instance, self::NEXT_OPEN);
            }
            if (!$withreasons) {
                return self::outcome($instance, self::NEXT_BLOCKED);
            }
            $reason = self::self_refusal(
                $instance,
                $now,
                self::holds_enrolment($instance),
                self::places_taken($instance, (int) $instance->customint3),
                self::passes_cohort((int) $instance->customint5)
            );
            return self::outcome($instance, self::NEXT_BLOCKED, $reason ?? self::BLOCKED_OFF);
        }

        if ($instance->enrol === 'apply' && is_callable([$plugin, 'allow_apply'])) {
            // An application already made, decided or not, is no route: allow_apply() does not look for one.
            if (self::holds_enrolment($instance)) {
                return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OWN_ROW);
            }
            if ($plugin->allow_apply($instance) !== true) {
                if (!$withreasons) {
                    return self::outcome($instance, self::NEXT_BLOCKED);
                }
                $reason = self::apply_refusal($instance, $now, self::passes_cohort((int) $instance->customint5));
                return self::outcome($instance, self::NEXT_BLOCKED, $reason ?? self::BLOCKED_OFF);
            }
            if (self::apply_is_full($instance, $plugin)) {
                return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_FULL);
            }
            return self::outcome($instance, self::NEXT_OPEN);
        }

        if ($instance->enrol === 'fee' || $instance->enrol === 'paypal') {
            return self::payment_outcome($instance, $plugin, $now, self::holds_enrolment($instance));
        }

        if ($instance->enrol === 'guest') {
            return self::guest_outcome($instance);
        }

        if ($instance->enrol === 'autoenrol' && is_callable([$plugin, 'enrol_allowed'])) {
            if ($plugin->enrol_allowed($instance, $USER) === true) {
                return self::outcome($instance, self::NEXT_OPEN);
            }
            if (!$withreasons) {
                return self::outcome($instance, self::NEXT_BLOCKED);
            }
            $context = \core\context\course::instance((int) $instance->courseid);
            $reason = self::autoenrol_refusal(
                $instance,
                $now,
                self::holds_enrolment($instance),
                is_enrolled($context, $USER),
                self::places_taken($instance, (int) $instance->customint5)
            );
            return self::outcome($instance, self::NEXT_BLOCKED, $reason ?? self::BLOCKED_OFF);
        }

        if ($instance->enrol === 'coursecompleted') {
            /* The prerequisite is the course the instance names (customint1); only a viewer
               working towards it is promised this one. The site course is no prerequisite:
               is_enrolled() is true there for every logged-in user, nobody completes it, and
               the batch, which reads real enrolment rows, already answers null for it. */
            if ((int) $instance->customint1 === (int) SITEID) {
                return null;
            }
            $prerequisite = \core\context\course::instance((int) $instance->customint1, IGNORE_MISSING);
            if (!$prerequisite || !is_enrolled($prerequisite, $USER, '', true)) {
                return null;
            }
            return self::completed_outcome($instance, $now, self::holds_enrolment($instance));
        }

        if ($instance->enrol === 'conditional' && is_callable([$plugin, 'evaluate_conditions'])) {
            // The facts prime_probe() read for this viewer's listing, or null to read them here when the rule needs them.
            $factskey = self::memo_key((int) $USER->id, (int) $instance->id);
            return self::conditional_outcome($instance, $plugin, $now, self::$selffacts[$factskey] ?? null);
        }

        return null;
    }

    /**
     * What the current user may do next to join each of these courses, in a fixed number of statements.
     *
     * The batch form of {@see get_next_action()} for a page of courses, ported from the
     * classifier of the theme's category showcase: it never asks a plugin per course (save
     * enrol_conditional's conditions and enrol_apply's last refusal, below), it reads
     * what each plugin's rule reads from the instance and from at most four bulk statements, all
     * array-returning, so the count is the same on PostgreSQL and MariaDB:
     *
     * 1. the enabled instances of the enabled plugins this class has a rule for, in these courses,
     *    whole rows, because enrol_conditional's conditions and enrol_apply's allow_apply() receive the instance;
     * 2. every row the viewer holds, driven by their user id alone (the own-row tests, autoenrol's
     *    "already enrolled" test and the course completed prerequisite all read from it);
     * 3. the viewer's cohorts, only when an instance restricts by one;
     * 4. one grouped count of the rows on every capped instance, only when an instance is capped.
     *
     * What cannot be read that way is dropped, which can only make a refusing method read open:
     * enrol_self's enrol/self:enrolself capability and enrol_autoenrol's rule (customtext2, judged
     * per user by availability conditions). Everything else is the per-course rule. So this may
     * answer open where {@see get_next_action()} answers blocked, never the reverse, and it must
     * therefore never decide whether a course may be named: discoverability always goes through
     * {@see filter_courses()}, which asks the plugins.
     *
     * enrol_conditional is the exception that drops nothing: an instance that passes every check
     * read from the statements above has its capability checked (the contexts come with statement
     * 1) and its conditions evaluated, through the one rule the per-course path asks
     * ({@see conditional_outcome()}), so the batch answers exactly what {@see get_next_action()}
     * answers for that method. The fixed statements then gain whatever the conditions of each such
     * instance read themselves, per instance: the engine has no bulk API.
     *
     * enrol_apply drops nothing either. allow_apply() refuses a learner's method to whoever applied
     * to the same course through a method whose role decides applications, which only the plugin can
     * tell, so it is asked itself, about the methods that pass every other check in a course where the
     * viewer holds another enrol_apply row; a course they never applied to costs no statement more.
     *
     * The opening date is the exception, because a date is a promise a card prints: it may only
     * err towards null. Before dating an instance the batch reads the two dropped checks
     * ({@see batch_vouches()}): the capability from the course context, preloaded by the first
     * statement and checked against the viewer's access data, loaded once per request; and the
     * autoenrol rule, which it cannot judge, so an instance with one is never dated here. An
     * enrol_conditional instance needs neither: its rule already asked both.
     *
     * The four statements hold for up to {@see id_chunks::SIZE} course ids, which go into one IN
     * list; past that, statements 1 and 4 run once per chunk of that size, so a longer list stays
     * correct and costs more. It is meant for a page of courses. A visitor, the guest account,
     * the site course and an id with no instance answer none; a visitor and the guest account cost
     * no statement.
     *
     * @param array $courseids Course ids.
     * @return array Map of courseid => the answer of {@see get_next_action()}, in the order given.
     */
    public static function get_next_actions(array $courseids): array {
        global $DB, $USER;

        $courseids = array_values(array_unique(array_map('intval', $courseids)));
        $answers = array_fill_keys($courseids, self::NO_NEXT_ACTION);
        $asked = array_values(array_diff($courseids, [(int) SITEID]));
        if (!$asked || self::refuses_viewer()) {
            return $answers;
        }

        $plugins = [];
        foreach (enrol_get_plugins(true) as $name => $plugin) {
            if (!in_array($name, self::ROUTE_PLUGINS, true)) {
                continue;
            }
            // The same is_callable() guards as the per-course path: a build without the method offers nothing.
            if (
                ($name === 'apply' && !is_callable([$plugin, 'allow_apply']))
                || ($name === 'autoenrol' && !is_callable([$plugin, 'enrol_allowed']))
                || ($name === 'conditional' && !is_callable([$plugin, 'evaluate_conditions']))
            ) {
                continue;
            }
            $plugins[$name] = $plugin;
        }
        if (!$plugins) {
            return $answers;
        }

        /* 1. The enabled instances, in each course's own order of methods. A course's instances
           all come from the chunk it is in, so each course keeps that order whatever the chunks.
           The whole row: enrol_conditional's engine hands it to every condition, which may read any field, and
           enrol_apply's allow_apply() reads fields no rule here does, the method's role among them. */
        [$pluginsql, $pluginparams] = $DB->get_in_or_equal(array_keys($plugins), SQL_PARAMS_NAMED, 'plg');
        $ctxfields = \core\context_helper::get_preload_record_columns_sql('ctx');
        $instances = id_chunks::read(
            $asked,
            function (array $chunk) use ($DB, $pluginsql, $pluginparams, $ctxfields): array {
                [$coursesql, $courseparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'crs');
                return $DB->get_records_sql(
                    "SELECT e.*, {$ctxfields}
                       FROM {enrol} e
                  LEFT JOIN {context} ctx ON ctx.instanceid = e.courseid AND ctx.contextlevel = :courselevel
                      WHERE e.courseid {$coursesql} AND e.status = :enabled AND e.enrol {$pluginsql}
                   ORDER BY e.sortorder, e.id",
                    $courseparams + $pluginparams + ['enabled' => ENROL_INSTANCE_ENABLED, 'courselevel' => CONTEXT_COURSE]
                );
            }
        );
        if (!$instances) {
            return $answers;
        }
        // Cache the course contexts, so the capability batch_vouches() checks costs no statement per course.
        foreach ($instances as $instance) {
            \core\context_helper::preload_from_record($instance);
        }

        // 2. Every row the viewer holds; rides the userid foreign key of {user_enrolments}.
        $rows = $DB->get_records_sql(
            "SELECT ue.id, ue.enrolid, ue.status, ue.timestart, ue.timeend,
                    e.courseid, e.enrol, e.status AS instancestatus
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid = :userid",
            ['userid' => $USER->id]
        );
        $now = time();
        $held = [];
        $incourse = [];
        $active = [];
        $applied = [];
        foreach ($rows as $row) {
            $held[(int) $row->enrolid] = true;
            $incourse[(int) $row->courseid] = true;
            if ($row->enrol === 'apply') {
                $applied[(int) $row->courseid] = true;
            }
            // An active enrolment as is_enrolled() reads it: the row active, the instance enabled, now inside the window.
            if (self::classify_enrolment($row, $now)['type'] === self::RELATIONSHIP_ENROLLED) {
                $active[(int) $row->courseid] = true;
            }
        }

        /* Enrol_self and enrol_apply: a cohort in customint5, a limit in customint3. Enrol_autoenrol: a limit in
           customint5. Enrol_conditional: a limit in customint3, and no cohort (it is a condition of its tree). */
        $restricted = false;
        $capped = [];
        foreach ($instances as $instance) {
            $cohorted = $instance->enrol === 'self' || $instance->enrol === 'apply';
            if ($cohorted && (int) $instance->customint5 > 0) {
                $restricted = true;
            }
            $cap = match ($instance->enrol) {
                'self', 'apply' => (int) $instance->customint3,
                'conditional' => (int) $instance->customint3,
                'autoenrol' => (int) $instance->customint5,
                default => 0,
            };
            if ($cap > 0) {
                $capped[] = (int) $instance->id;
            }
        }

        // 3. The viewer's cohorts; rides the userid foreign key of {cohort_members}.
        $cohorts = [];
        if ($restricted) {
            $cohorts = array_flip(array_map('intval', $DB->get_fieldset_select(
                'cohort_members',
                'cohortid',
                'userid = :userid',
                ['userid' => $USER->id]
            )));
        }

        // 4. The rows on every capped instance, all of them and the ones that have not ended (enrol_apply's count).
        $taken = [];
        if ($capped) {
            // Grouped by instance, so each count comes from the one chunk its instance is in.
            $taken = id_chunks::read($capped, function (array $chunk) use ($DB, $now): array {
                [$capsql, $capparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cap');
                return $DB->get_records_sql(
                    "SELECT ue.enrolid, COUNT(ue.id) AS total,
                            SUM(CASE WHEN ue.timeend = 0 OR ue.timeend > :now THEN 1 ELSE 0 END) AS live
                       FROM {user_enrolments} ue
                      WHERE ue.enrolid {$capsql}
                   GROUP BY ue.enrolid",
                    $capparams + ['now' => $now]
                );
            });
        }

        $outcomes = [];
        foreach ($instances as $instance) {
            $id = (int) $instance->id;
            // The same facts judge the instance as it is and, for its opening date, as if its window were open.
            $judge = fn(\stdClass $candidate): ?array => self::batch_outcome(
                $candidate,
                $plugins[$instance->enrol],
                $now,
                isset($held[$id]),
                (int) ($taken[$id]->total ?? 0),
                (int) ($taken[$id]->live ?? 0),
                (int) $instance->customint5 === 0 || isset($cohorts[(int) $instance->customint5]),
                isset($incourse[(int) $instance->courseid]),
                isset($active[(int) $instance->customint1]),
                isset($applied[(int) $instance->courseid])
            );
            $outcome = $judge($instance);
            if ($outcome === null) {
                continue;
            }
            if ($outcome['type'] === self::NEXT_BLOCKED) {
                $outcome['opens'] = self::opening_date(
                    $instance,
                    $now,
                    fn(\stdClass $opened): bool =>
                        ($judge($opened)['type'] ?? null) === self::NEXT_OPEN && self::batch_vouches($opened)
                );
            }
            $outcomes[(int) $instance->courseid][] = $outcome;
        }
        foreach ($outcomes as $courseid => $courseoutcomes) {
            $answers[$courseid] = self::summarise($courseoutcomes);
        }
        return $answers;
    }

    /**
     * What one enabled instance offers the current user, from facts read in bulk: the batch's rule.
     *
     * @param \stdClass $instance Enrol instance, enabled, of an enabled plugin.
     * @param \enrol_plugin $plugin The instance's plugin.
     * @param int $now The time windows are judged against.
     * @param bool $holdsrow Whether the viewer holds a row on the instance.
     * @param int $taken The rows on the instance, 0 when it is not capped.
     * @param int $live The rows on the instance whose end date is unset or ahead, 0 when it is not capped.
     * @param bool $incohort Whether the instance admits the viewer by cohort: unrestricted, or a member.
     * @param bool $incourse Whether the viewer holds any row in the instance's course.
     * @param bool $prerequisite Whether the viewer is actively enrolled in the course customint1 names.
     * @param bool $applied Whether the viewer holds a row on any enrol_apply instance of the instance's course.
     * @return array|null The outcome ({@see outcome()}), or null when the instance offers this viewer nothing to act on.
     */
    private static function batch_outcome(
        \stdClass $instance,
        \enrol_plugin $plugin,
        int $now,
        bool $holdsrow,
        int $taken,
        int $live,
        bool $incohort,
        bool $incourse,
        bool $prerequisite,
        bool $applied
    ): ?array {
        switch ($instance->enrol) {
            case 'self':
                // Dropped: the enrol/self:enrolself capability, which can only make a refusal read open.
                $reason = self::self_refusal($instance, $now, $holdsrow, $taken, $incohort);
                return self::outcome($instance, $reason === null ? self::NEXT_OPEN : self::NEXT_BLOCKED, $reason);

            case 'apply':
                $reason = $holdsrow ? self::BLOCKED_OWN_ROW : self::apply_refusal($instance, $now, $incohort);
                /* Its last refusal looks at the viewer's rows on the course's other apply methods and at which
                   roles decide applications there, so the plugin answers it, only where such a row exists. */
                if ($reason === null && $applied && $plugin->allow_apply($instance) !== true) {
                    $reason = self::BLOCKED_OFF;
                }
                $cap = (int) $instance->customint3;
                // The count apply_is_full() reads: the rows not ended when the plugin has is_full(), else every row.
                $count = is_callable([$plugin, 'is_full']) ? $live : $taken;
                if ($reason === null && $cap > 0 && $count >= $cap) {
                    $reason = self::BLOCKED_FULL;
                }
                return self::outcome($instance, $reason === null ? self::NEXT_OPEN : self::NEXT_BLOCKED, $reason);

            case 'fee':
            case 'paypal':
                return self::payment_outcome($instance, $plugin, $now, $holdsrow);

            case 'guest':
                return self::guest_outcome($instance);

            case 'autoenrol':
                // Dropped: the rule in customtext2, judged per user, which can only make a refusal read open.
                $reason = self::autoenrol_refusal($instance, $now, $holdsrow, $incourse, $taken);
                return self::outcome($instance, $reason === null ? self::NEXT_OPEN : self::NEXT_BLOCKED, $reason);

            case 'coursecompleted':
                return $prerequisite ? self::completed_outcome($instance, $now, $holdsrow) : null;

            case 'conditional':
                // Nothing dropped: the per-course rule itself, its two statements answered from the bulk reads.
                return self::conditional_outcome($instance, $plugin, $now, ['holdsrow' => $holdsrow, 'taken' => $taken]);

            default:
                return null;
        }
    }

    /**
     * When an instance's enrolment window opens, if that window is the only thing refusing the viewer.
     *
     * The instance is asked again by the caller's own rule with its start date cleared, which is
     * the window open and every other fact as it is now: a route then means nothing but the start
     * date refuses. A start date that is not ahead gives none, so a closed window or an open one
     * never reads as "opens", and neither does a window that ends before it starts, which would
     * read open with its start cleared but never opens.
     *
     * @param \stdClass $instance Enrol instance carrying enrolstartdate and enrolenddate.
     * @param int $now The time the window is judged against.
     * @param callable $offersroute Takes the instance with its window open; true when it then offers a route.
     * @return int|null The start date, or null when the instance would not take the viewer once it opens.
     */
    private static function opening_date(\stdClass $instance, int $now, callable $offersroute): ?int {
        $start = (int) $instance->enrolstartdate;
        $end = (int) $instance->enrolenddate;
        if ($start <= $now || ($end !== 0 && $end < $start)) {
            return null;
        }
        $opened = clone $instance;
        $opened->enrolstartdate = 0;
        return $offersroute($opened) ? $start : null;
    }

    /**
     * Whether the batch may date an opening: the two checks it drops, read for a date only.
     *
     * enrol_self's capability is checked as can_self_enrol() checks it, in the course context
     * the batch preloaded. enrol_autoenrol's rule is judged per user by availability conditions,
     * which the batch cannot do, so an instance with a rule is never dated here - the test is
     * check_rule()'s own empty(). Every other method's rule is read in full by the batch.
     *
     * @param \stdClass $instance Enrol instance, as the batch read it.
     * @return bool True when nothing the batch dropped could refuse the viewer.
     */
    private static function batch_vouches(\stdClass $instance): bool {
        if ($instance->enrol === 'self') {
            $context = \core\context\course::instance((int) $instance->courseid, IGNORE_MISSING);
            return $context && has_capability('enrol/self:enrolself', $context);
        }
        if ($instance->enrol === 'autoenrol') {
            return empty($instance->customtext2);
        }
        return true;
    }

    /**
     * Why enrol_self refuses, from the instance, in the order its is_self_enrol_available() tests.
     *
     * @param \stdClass $instance Enrol instance of enrol_self.
     * @param int $now The time the window is judged against.
     * @param bool $holdsrow Whether the viewer holds a row on the instance, in any status.
     * @param int $taken The rows on the instance, every status and date, as enrol_self counts them.
     * @param bool $incohort Whether the instance admits the viewer by cohort: unrestricted, or a member.
     * @return string|null A BLOCKED_* reason, or null when none of these refuses.
     */
    private static function self_refusal(\stdClass $instance, int $now, bool $holdsrow, int $taken, bool $incohort): ?string {
        if (!self::inside_window($instance, $now)) {
            return self::BLOCKED_WINDOW;
        }
        if ((int) $instance->customint6 === 0) {
            return self::BLOCKED_OFF;
        }
        if ($holdsrow) {
            return self::BLOCKED_OWN_ROW;
        }
        $cap = (int) $instance->customint3;
        if ($cap > 0 && $taken >= $cap) {
            return self::BLOCKED_FULL;
        }
        if (!$incohort) {
            return self::BLOCKED_COHORT;
        }
        return null;
    }

    /**
     * Why enrol_apply's allow_apply() refuses, from the instance, in the order it tests.
     *
     * Its last check, an application held through a method whose role decides applications, is not
     * read here: a refusal that comes from it is explained by none of these. The viewer's own row
     * and the places limit are not allow_apply()'s and are tested around it.
     *
     * @param \stdClass $instance Enrol instance of enrol_apply.
     * @param int $now The time the window is judged against.
     * @param bool $incohort Whether the instance admits the viewer by cohort: unrestricted, or a member;
     *        false for the -1 restore sentinel, which enrol_apply refuses.
     * @return string|null A BLOCKED_* reason, or null when none of these refuses.
     */
    private static function apply_refusal(\stdClass $instance, int $now, bool $incohort): ?string {
        if ((int) $instance->customint6 === 0) {
            return self::BLOCKED_OFF;
        }
        if (!self::inside_window($instance, $now)) {
            return self::BLOCKED_WINDOW;
        }
        if (!$incohort) {
            return self::BLOCKED_COHORT;
        }
        return null;
    }

    /**
     * Why enrol_autoenrol's enrol_allowed() refuses, from the instance, in the order it tests.
     *
     * Its last check, the rule in customtext2, is judged per user by availability conditions and
     * is not read here: a refusal that comes from it is explained by none of these.
     *
     * @param \stdClass $instance Enrol instance of enrol_autoenrol.
     * @param int $now The time the window is judged against.
     * @param bool $holdsrow Whether the viewer holds a row on the instance.
     * @param bool $incourse Whether the viewer holds any enrolment in the course, in any status.
     * @param int $taken The rows on the instance, as the plugin counts them against customint5.
     * @return string|null A BLOCKED_* reason, or null when none of these refuses.
     */
    private static function autoenrol_refusal(
        \stdClass $instance,
        int $now,
        bool $holdsrow,
        bool $incourse,
        int $taken
    ): ?string {
        if ($holdsrow) {
            return self::BLOCKED_OWN_ROW;
        }
        // Customint8 off: the plugin does not enrol somebody already enrolled by another method.
        if ((int) $instance->customint8 === 0 && $incourse) {
            return self::BLOCKED_OWN_ROW;
        }
        if ((int) $instance->customint4 === 0) {
            return self::BLOCKED_OFF;
        }
        if (!self::inside_window($instance, $now)) {
            return self::BLOCKED_WINDOW;
        }
        $cap = (int) $instance->customint5;
        if ($cap > 0 && $taken >= $cap) {
            return self::BLOCKED_FULL;
        }
        return null;
    }

    /**
     * What an enrol_fee or enrol_paypal instance offers: the conditions their enrol_page_hook() tests.
     *
     * Shared by both paths, because every condition is read from the instance: no row of the
     * viewer's on it, the enrolment window open, and a cost.
     *
     * @param \stdClass $instance Enrol instance of enrol_fee or enrol_paypal.
     * @param \enrol_plugin $plugin The instance's plugin.
     * @param int $now The time the window is judged against.
     * @param bool $holdsrow Whether the viewer holds a row on the instance.
     * @return array The outcome ({@see outcome()}).
     */
    private static function payment_outcome(\stdClass $instance, \enrol_plugin $plugin, int $now, bool $holdsrow): array {
        if ($holdsrow) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OWN_ROW);
        }
        if (!self::inside_window($instance, $now)) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_WINDOW);
        }
        if (abs(self::payment_cost($instance, $plugin)) < 0.01) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OFF);
        }
        return self::outcome($instance, self::NEXT_OPEN);
    }

    /**
     * What an enabled guest instance offers: guest access, free or behind its key.
     *
     * @param \stdClass $instance Enrol instance of enrol_guest.
     * @return array The outcome ({@see outcome()}).
     */
    private static function guest_outcome(\stdClass $instance): array {
        $outcome = self::outcome($instance, self::NEXT_GUEST);
        $outcome['guest'] = ((string) $instance->password === '') ? self::GUEST_FREE : self::GUEST_KEY;
        return $outcome;
    }

    /**
     * What an enrol_coursecompleted instance offers a viewer working towards its prerequisite.
     *
     * It enrols nobody now; that viewer will be enrolled on completing the course it names, which
     * is reason enough to let them find this one. A row of theirs on the instance, or a shut
     * window, ends that.
     *
     * @param \stdClass $instance Enrol instance of enrol_coursecompleted.
     * @param int $now The time the window is judged against.
     * @param bool $holdsrow Whether the viewer holds a row on the instance.
     * @return array The outcome ({@see outcome()}).
     */
    private static function completed_outcome(\stdClass $instance, int $now, bool $holdsrow): array {
        if ($holdsrow) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OWN_ROW);
        }
        if (!self::inside_window($instance, $now)) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_WINDOW);
        }
        $outcome = self::outcome($instance, self::NEXT_CONDITIONAL);
        $outcome['prerequisiteid'] = (int) $instance->customint1;
        return $outcome;
    }

    /**
     * What an enrol_conditional instance offers the current user: the one rule every door asks.
     *
     * Copies enrol_conditional_plugin::can_self_enrol($instance, false) - its protected
     * get_self_enrol_status() and the get_instance_status() behind is_self_enrol_available() - check
     * for check and in its order: the instance enabled, inside its window, new enrolments on
     * (customint6), no row of the viewer's on it in any status, a place left under customint3, the
     * enrol/conditional:enrolself capability in the course, and the condition tree. There is no
     * cohort check: the method keeps its cohort as a condition, and customint5 means nothing to it.
     * The plugin is not called itself because it renders the reasons of a refusal through $OUTPUT
     * and reads its own row and count per instance, which a listing must not pay per course;
     * tests/access_conditional_test.php holds this copy to the plugin by a parity test on every
     * path and a fingerprint of the four methods.
     *
     * The capability and the conditions both refuse as off, on purpose: the reason does not tell
     * which of the two refused. The capability is asked first because it costs no statement (the
     * access data is loaded once per request, the course contexts are preloaded by the listing and
     * the batch); the order of the two is not observable. The conditions are evaluated through the
     * plugin's own evaluate_conditions(), read-only and without rendering, and admit only when it
     * answers null (no conditions) or a result whose is_met() is strictly true: an unknown result
     * (an invalid tree, a condition type not installed or disabled, a condition that threw) refuses,
     * as the plugin refuses a new enrolment on it. Each condition reads what it reads, per instance:
     * the engine has no bulk API.
     *
     * Callers ask only for a logged-in user who is not the guest account ({@see viewer_context()},
     * {@see refuses_viewer()}); the engine is never asked about a visitor or a guest, whom core's
     * write-capability rule refuses here as well.
     *
     * @param \stdClass $instance Enrol instance of enrol_conditional, the whole row: the conditions receive it.
     * @param \enrol_plugin $plugin The instance's plugin, which has evaluate_conditions().
     * @param int $now The time the window is judged against.
     * @param array|null $facts {holdsrow: bool, taken: int}, as {@see prime_probe()} and the batch read
     *        them in bulk; null to read each one here, only when the checks before it have passed.
     * @return array The outcome ({@see outcome()}).
     */
    private static function conditional_outcome(\stdClass $instance, \enrol_plugin $plugin, int $now, ?array $facts): array {
        global $USER;

        if ((int) $instance->status !== ENROL_INSTANCE_ENABLED) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OFF);
        }
        if (!self::inside_window($instance, $now)) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_WINDOW);
        }
        if ((int) $instance->customint6 === 0) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OFF);
        }
        $ownrow = $facts !== null ? $facts['holdsrow'] : self::holds_enrolment($instance);
        if ($ownrow) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OWN_ROW);
        }
        $places = (int) $instance->customint3;
        if ($places > 0) {
            $occupied = $facts !== null ? $facts['taken'] : self::places_taken($instance, $places);
            if ($occupied >= $places) {
                return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_FULL);
            }
        }
        $context = \core\context\course::instance((int) $instance->courseid, IGNORE_MISSING);
        if (!$context || !has_capability('enrol/conditional:enrolself', $context)) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OFF);
        }
        // Null, or an answer whose is_met() is strictly true; anything else a fork may return refuses.
        $result = $plugin->evaluate_conditions($instance, (int) $USER->id);
        if ($result !== null && (!is_object($result) || !is_callable([$result, 'is_met']) || $result->is_met() !== true)) {
            return self::outcome($instance, self::NEXT_BLOCKED, self::BLOCKED_OFF);
        }
        return self::outcome($instance, self::NEXT_OPEN);
    }

    /**
     * One instance's outcome: what it offers, and the facts the summary reads.
     *
     * @param \stdClass $instance Enrol instance.
     * @param string $type NEXT_OPEN, NEXT_GUEST, NEXT_CONDITIONAL or NEXT_BLOCKED.
     * @param string|null $blocked The BLOCKED_* reason of a refusal, when known.
     * @return array {type, kind: the plugin name, instanceid, guest: GUEST_*|null, prerequisiteid: int, blocked,
     *         opens: int|null, filled by the caller from {@see opening_date()}}.
     */
    private static function outcome(\stdClass $instance, string $type, ?string $blocked = null): array {
        return [
            'type' => $type,
            'kind' => (string) $instance->enrol,
            'instanceid' => (int) $instance->id,
            'guest' => null,
            'prerequisiteid' => 0,
            'blocked' => $blocked,
            'opens' => null,
        ];
    }

    /**
     * Sum the outcomes of a course's instances up into its next action.
     *
     * Open beats guest, guest beats conditional, conditional beats blocked; free guest access
     * beats guest access behind a key; the first conditional instance is the one reported; the
     * reason of a blocked summary is the most useful one any refusing instance gave, and its
     * opening date the earliest any refusing instance gave.
     *
     * @param array $outcomes The outcomes ({@see outcome()}), in the course's order of methods.
     * @return array The answer, shaped as {@see get_next_action()}'s.
     */
    private static function summarise(array $outcomes): array {
        $routes = [];
        $guest = null;
        $conditional = null;
        $blocked = null;
        $opens = null;
        $refused = false;
        foreach ($outcomes as $outcome) {
            if ($outcome['type'] === self::NEXT_OPEN) {
                $routes[] = ['kind' => $outcome['kind'], 'instanceid' => $outcome['instanceid']];
            } else if ($outcome['type'] === self::NEXT_GUEST) {
                if ($guest !== self::GUEST_FREE) {
                    $guest = $outcome['guest'];
                }
            } else if ($outcome['type'] === self::NEXT_CONDITIONAL) {
                if ($conditional === null) {
                    $conditional = ['prerequisiteid' => $outcome['prerequisiteid'], 'instanceid' => $outcome['instanceid']];
                }
            } else {
                $refused = true;
                $blocked = self::more_useful($blocked, $outcome['blocked']);
                if ($outcome['opens'] !== null && ($opens === null || $outcome['opens'] < $opens)) {
                    $opens = $outcome['opens'];
                }
            }
        }

        if ($routes) {
            $type = self::NEXT_OPEN;
        } else if ($guest !== null) {
            $type = self::NEXT_GUEST;
        } else if ($conditional !== null) {
            $type = self::NEXT_CONDITIONAL;
        } else if ($refused) {
            $type = self::NEXT_BLOCKED;
        } else {
            $type = self::NEXT_NONE;
        }

        return [
            'type' => $type,
            'routes' => $routes,
            'guest' => $guest,
            'conditional' => $conditional,
            'blocked' => $type === self::NEXT_BLOCKED ? $blocked : null,
            'opens' => $type === self::NEXT_BLOCKED ? $opens : null,
        ];
    }

    /**
     * The more useful of two refusal reasons, by {@see BLOCKED_PRIORITY}.
     *
     * @param string|null $current The reason so far, or null.
     * @param string|null $candidate The next refusal's reason, or null when it was not worked out.
     * @return string|null The more useful one.
     */
    private static function more_useful(?string $current, ?string $candidate): ?string {
        if ($candidate === null) {
            return $current;
        }
        if ($current === null) {
            return $candidate;
        }
        $order = array_flip(self::BLOCKED_PRIORITY);
        return $order[$candidate] < $order[$current] ? $candidate : $current;
    }

    /**
     * Whether can_self_enrol($instance, false) would answer true, from the facts {@see prime_probe()} read.
     *
     * Mirrors enrol_self_plugin::can_self_enrol() with $checkuserenrolment false and the
     * is_self_enrol_available() it calls, check for check and with their loose comparisons: the
     * instance enabled, inside its window, new enrolments on, no row of the viewer's on it, a
     * place left under customint3, the viewer in the customint5 cohort (a deleted cohort and a
     * non-member both refuse), and enrol/self:enrolself in the course. Each statement those
     * methods run is one of the facts, read in bulk from the same table: the own-row test, the
     * count of rows on the instance, the cohort membership. The parity and drift tests in
     * tests/access_probe_test.php hold the two together; a change to either core method reddens
     * them, and this copy is then brought back in step before anything else.
     *
     * @param \stdClass $instance Enrol instance of enrol_self.
     * @param array $facts {holdsrow: bool, taken: int, incohort: bool}, as {@see prime_probe()} stores them.
     * @return bool True when the viewer may self enrol now.
     */
    private static function self_enrol_admits(\stdClass $instance, array $facts): bool {
        $now = time();
        if ($instance->status != ENROL_INSTANCE_ENABLED) {
            return false;
        }
        if ($instance->enrolstartdate != 0 && $instance->enrolstartdate > $now) {
            return false;
        }
        if ($instance->enrolenddate != 0 && $instance->enrolenddate < $now) {
            return false;
        }
        if (!$instance->customint6) {
            return false;
        }
        if ($facts['holdsrow']) {
            return false;
        }
        if ($instance->customint3 > 0 && $facts['taken'] >= $instance->customint3) {
            return false;
        }
        if ($instance->customint5 && !$facts['incohort']) {
            return false;
        }
        return has_capability('enrol/self:enrolself', \core\context\course::instance((int) $instance->courseid));
    }

    /**
     * Whether the current user holds a user_enrolments row on this instance, in any status.
     *
     * @param \stdClass $instance Enrol instance.
     * @return bool True when a row exists.
     */
    private static function holds_enrolment(\stdClass $instance): bool {
        global $DB, $USER;

        return $DB->record_exists('user_enrolments', ['userid' => $USER->id, 'enrolid' => $instance->id]);
    }

    /**
     * How many rows an instance holds, every status and date, with no statement when it has no limit.
     *
     * The count enrol_self and enrol_autoenrol test their limit against.
     *
     * @param \stdClass $instance Enrol instance.
     * @param int $cap The instance's limit, from whichever field its plugin keeps it in; 0 or less is none.
     * @return int The rows, or 0 for an instance with no limit.
     */
    private static function places_taken(\stdClass $instance, int $cap): int {
        global $DB;

        if ($cap <= 0) {
            return 0;
        }
        return $DB->count_records('user_enrolments', ['enrolid' => $instance->id]);
    }

    /**
     * Whether an instance's cohort restriction admits the current user.
     *
     * @param int $cohortid The instance's cohort (customint5): 0 for none; a negative value is
     *        enrol_apply's restore sentinel, a restriction this site cannot honour.
     * @return bool True when unrestricted or a member.
     */
    private static function passes_cohort(int $cohortid): bool {
        global $CFG, $USER;

        if ($cohortid === 0) {
            return true;
        }
        if ($cohortid < 0) {
            return false;
        }
        require_once($CFG->dirroot . '/cohort/lib.php');
        return cohort_is_member($cohortid, $USER->id);
    }

    /**
     * Whether now is inside an instance's enrolment window, a bound of 0 meaning none.
     *
     * The window as enrol_self, enrol_apply, enrol_fee, enrol_paypal, enrol_autoenrol and
     * enrol_coursecompleted test it: the start date itself and the end date itself are both inside.
     *
     * @param \stdClass $instance Enrol instance carrying enrolstartdate and enrolenddate.
     * @param int $now The time to judge against.
     * @return bool True when the window is open.
     */
    private static function inside_window(\stdClass $instance, int $now): bool {
        $start = (int) $instance->enrolstartdate;
        $end = (int) $instance->enrolenddate;

        return ($start === 0 || $start <= $now) && ($end === 0 || $end >= $now);
    }

    /**
     * The price of a fee or paypal instance, falling back to the plugin's default.
     *
     * The same rule as both plugins' enrol_page_hook(): an instance cost of zero or less means
     * "use the site default", and a result under 0.01 means no price, on which the hook offers
     * no payment button.
     *
     * @param \stdClass $instance Enrol instance of enrol_fee or enrol_paypal.
     * @param \enrol_plugin $plugin The instance's plugin.
     * @return float The cost.
     */
    private static function payment_cost(\stdClass $instance, \enrol_plugin $plugin): float {
        if ((float) $instance->cost <= 0) {
            return (float) $plugin->get_config('cost');
        }
        return (float) $instance->cost;
    }

    /**
     * Whether an enrol_apply instance has no place left.
     *
     * Asks the plugin rather than re-deriving the answer, so this stays in step with
     * enrol_apply's own definition of full, which leaves expired enrolments out of the count.
     * A copy here would drift, and a course whose places had been freed by expiry would read
     * as closed on this surface while enrol_apply's own pages accepted the application.
     *
     * It goes through the plugin object and not \enrol_apply\local\capacity: enrol_apply is an
     * optional dependency here, so naming a class in its namespace is a reference the
     * autoloader would have to resolve on a site without the plugin. is_callable() on the
     * object is the same guard the allow_apply() call in {@see instance_outcome()} uses.
     *
     * The inline fallback is what an enrol_apply build without is_full() means by "full": on
     * such a build the unfiltered count is the plugin's own rule.
     *
     * @param \stdClass $instance Enrol instance belonging to the apply plugin.
     * @param \enrol_plugin $plugin The apply plugin instance.
     * @return bool True when the instance has no place left.
     */
    private static function apply_is_full(\stdClass $instance, \enrol_plugin $plugin): bool {
        global $DB;

        if (is_callable([$plugin, 'is_full'])) {
            return (bool) $plugin->is_full($instance);
        }

        $cap = (int) $instance->customint3;

        return $cap > 0 && $DB->count_records('user_enrolments', ['enrolid' => $instance->id]) >= $cap;
    }
}
