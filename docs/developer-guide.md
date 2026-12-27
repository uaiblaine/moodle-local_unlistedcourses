# Developer guide

A technical guide for theme and plugin developers who integrate with **Course discoverability**
(`local_unlistedcourses`). It explains the data model, every public predicate with its contract,
the category semantics, how a theme puts the answers on screen, what the plugin deliberately does
not do, and how to test an integration.

The plugin **decides and renders nothing**. It answers one question per course and per course
category - *who may learn that this exists?* - and leaves every listing, page and image to the
site's theme and to the plugins that ask it. [`theme_dimensions`](#theme_dimensions) is the
reference implementation; [`block_compass`](#block_compass) and
[`local_dimensions`](#local_dimensions) consume the enrolment vocabulary.

The source of truth is always the class docblocks in `classes/`. This guide names them; when the
two disagree, the code and its tests win and this guide is wrong.

Paths into Moodle core below are relative to the `public/` directory of a Moodle 5.3 checkout.

## Contents

1. [The model](#1-the-model)
2. [Reading the state](#2-reading-the-state)
3. [Category semantics](#3-category-semantics)
4. [Integrating a theme](#4-integrating-a-theme)
5. [Worked examples](#5-worked-examples)
6. [The supported API and what a change breaks](#6-the-supported-api-and-what-a-change-breaks)
7. [What the plugin does not do](#7-what-the-plugin-does-not-do)
8. [Testing your integration](#8-testing-your-integration)

---

## 1. The model

### 1.1 Three states, two tables

Courses and course categories each carry one of three states.

| Constant | Value | Course | Category |
|---|---|---|---|
| `STATE_DEFAULT` | `0` | **Listed**: a course like any other. | **Listed**: a category like any other. |
| `STATE_UNLISTED` | `1` | Named only to viewers who have a relationship with the course, could join it now, or are its staff. Stays `visible = 1` and keeps working through a direct link. | Named only to viewers who hold a cohort at it, a role at it or above it, or `moodle/category:viewhiddencategories` there. Withholds its whole subtree from listings. |
| `STATE_PUBLIC` | `2` | Listed, and in addition its landing page may be served to visitors who are not logged in, on a site that keeps `forcelogin` on. | Listed, and in addition its page may be served to visitors who are not logged in; inside it, only courses whose **own** state is public. |

The constants exist on both state classes, `\local_unlistedcourses\discoverability` (courses) and
`\local_unlistedcourses\category_discoverability` (categories), with the same values.

| Table | Key | Columns |
|---|---|---|
| `local_unlistedcourses_state` | `courseid`, foreign-unique to `course` | `state`, `usermodified`, `timemodified` |
| `local_unlistedcourses_catstate` | `categoryid`, foreign-unique to `course_categories` | `state`, `usermodified`, `timemodified` |

**Only a non-default state has a row**; absence means listed. Setting a course or category back to
listed deletes its row. A stored value that is not one of the three constants is read as
**listed, never as public**, by `get_states()` on both classes and by the "current state" read
inside `set_state()`: the table is the gate for an anonymous page, so an unknown value must fail
closed. The site course and the category top level (id 0) have no state and are refused by
`set_state()`.

### 1.2 Who may write each transition

| Transition | Course: `discoverability::set_state()` | Category: `category_discoverability::set_state()` |
|---|---|---|
| no change (same state) | no capability, no write, no event | no capability, no write, no event |
| listed and unlisted, either way | no capability of its own (see below) | `local/unlistedcourses:managecategorystate`; leaving unlisted, also the relist check (below) |
| entering or leaving public | `local/unlistedcourses:publish` | `managecategorystate` **and** `local/unlistedcourses:publishcategory`, in that order; leaving unlisted, then the relist check |

The three capabilities (`db/access.php`):

| Capability | Context | Risk | Archetypes |
|---|---|---|---|
| `local/unlistedcourses:publish` | course | `RISK_SPAM \| RISK_PERSONAL` | manager |
| `local/unlistedcourses:managecategorystate` | category | none | manager |
| `local/unlistedcourses:publishcategory` | category | `RISK_SPAM` | manager |

None of them declares `clonepermissionsfrom`, on purpose: hiding your own course from listings is
an editing act, publishing it to the open web is not, and no upgrade may back-fill the larger power
from the smaller one. Un-publishing needs the same capability as publishing, because it is the same
decision reversed. The category manage capability exists so a site can delegate "hide this
programme from listings" without handing over `moodle/category:manage`, which carries `RISK_XSS`
and lets its holder rename, move and delete categories.

That delegation stops where listing would publish. A course or subcategory whose own row is public
is held back while an unlisted category is on its path, and keeps its row (a **retained** public
state); taking that category out of the unlisted state brings it into effect. So the **relist
check** (`category_discoverability::require_relist_allowed()`) runs on every transition that leaves
unlisted, for either destination: each course it would make public needs
`local/unlistedcourses:publish` at that course's own context, and each category it would make
public needs `publishcategory` at that category's own context, so an override at the row is
respected. A row still held back by something else asks nothing, and a transition that makes
nothing public asks nothing beyond the table above, so `managecategorystate` alone still lists and
unlists such a category. Listing a category again publishes nothing its lister could not publish.

Moving a course between listed and unlisted carries no gate in `set_state()` because every writer
already sits behind `moodle/course:update` or the restore capabilities, and core itself applies a
course's `visible` flag on restore without asking `moodle/course:visibility`. A second gate would
only ever refuse a restoring teacher, in the un-hiding direction.

**A call that changes nothing needs no capability.** That short circuit is load-bearing: it lets
the course form re-submit "public" from a frozen control when an editor who may not publish saves
an unrelated change (section 1.4).

### 1.3 `set_state()` is the single gate

```php
\local_unlistedcourses\discoverability::set_state(int $courseid, int $state, ?int $userid = null): void;
\local_unlistedcourses\category_discoverability::set_state(int $categoryid, int $state, ?int $userid = null): void;
```

- **The capability check lives here and nowhere else.** Every writer goes through it, so a check
  placed in a form would be a check the other writers route around. Pages and forms check the same
  capabilities only to avoid showing a control whose save would be refused; that is UX, not a
  boundary. The one exception is listed versus unlisted on a course, which `set_state()` leaves
  ungated so that restore carries it the way core carries `visible`: `courseform::save()`, the
  hook behind `create_course()` and `update_course()`, ignores the element from a user who does
  not hold (or, creating a course, will not receive) `moodle/course:visibility`, as the form does.
- `$userid` is the user the capability is checked against and who is recorded in
  `usermodified`; `null` means `$USER`. Restore passes the restoring user, which is not
  necessarily `$USER`.
- It throws `coding_exception` for an unknown state, the site course or the category top level,
  `required_capability_exception` when the user may not make the transition (on the category side,
  naming the first course or category of the relist check the user may not publish, at its
  context), and `\local_unlistedcourses\local\state_busy_exception` (a `moodle_exception`, error
  code `statebusy`) when another writer of the same course or category holds its lock past the wait
  (below), or, on the course side, wrote that course's first row meanwhile; nothing is written
  then. On the course form and the category page it reaches the person as core's error page carrying the message, which asks them to try again; on a course update core
  has already saved the course's custom fields and editor files by then (`update_course()` runs the
  hook after them), and nothing else. The restore catches it. The category method resolves the
  category context with `MUST_EXIST`, so an unknown category throws before anything is read or
  written.
- **A real change is read again, decided and written under a core lock** on that one course or
  category (`local\state_lock`: `lock_config::get_lock_factory('local_unlistedcourses')`,
  resources `course_<id>` and `category_<id>`, a five-second wait, released in a `finally`). Without
  it two writers interleave at READ COMMITTED: both read "no row" and the second insert breaks the
  unique key, or one removes a public row it read as unlisted, with the capability decided on a row
  that was no longer there. A call that changes nothing is answered from a lock-free read and takes
  no lock, which is what keeps a course form save that re-submits the stored state as cheap as it
  was; a real change costs the lock's acquire and release on top of its own statements (two more
  statements with the database's advisory locks). A caller inside a delegated transaction keeps its
  row uncommitted past the release, so for it the lock narrows the window rather than closing it;
  of core's writers only `core_course_create_courses` opens one, around a course nobody else can
  name yet. The backfill of section 1.4 inserts its rows itself and takes no lock, so its row can
  land between a `set_state()` that read "no row" under the lock and that call's own first insert.
  The unique key refuses the second insert; `write()` turns the refusal into `state_busy_exception`
  when the row is there (somebody else's state, set meanwhile, is never overwritten), and rethrows
  the database's error otherwise, and always inside an open transaction, which PostgreSQL has
  already aborted, so its owner sees the original error on every database family. The insert is
  the protected `discoverability::insert_row()`, a seam for the test that plays the first writer.
- **A category transition to any state but unlisted is also made under one site-wide lock**
  (`state_lock::category_relist()`, resource `category_relist`), taken before the row lock and
  released after it. The relist check reads the other unlisted categories on every path below the
  category, so two relists of nested unlisted categories, each under its own row lock only, could
  each predict that the other still holds a course back, and both write. Whether to take it
  depends on the requested state alone, known before either lock is taken, so the order is always
  the same and no two writers wait on each other. A transition to unlisted makes nothing public and takes only the
  row lock.
- **The relist check** (section 1.2) runs under both locks, after the manage and publish checks,
  on a prediction read again from the database: `set_state()` resets the request memos first, so a
  public answer memoised earlier in the request cannot hide a row from it.
- After a real change it resets every request memo that depends on the state
  (`access::reset_caches()`, which cascades to the category side) and fires an event (section
  1.5).

There is deliberately **no data generator** for either state: tests and Behat steps write through
`set_state()`, as an administrator would (section 8).

### 1.4 The writers

**Courses** have four writers that end in `discoverability::set_state()`, and one that does not:

1. **The course settings form.** `db/hooks.php` registers `\core_course\hook\after_form_definition`
   and `\core_course\hook\after_form_submission`; `classes/hook_callbacks.php` hands both to
   `classes/local/courseform.php`. The form gains a "Discoverability" select, inserted before the
   start date (right below core's "Course visibility"), offered to whoever holds
   `moodle/course:visibility`. For a course being created the context is the category's and the
   creator's role in the new course does not exist yet, so the form asks core's
   `guess_if_creator_will_have_course_capability()` - the call behind core's own visibility
   select - instead of `has_capability()`. The "Public" option appears only for a user who may
   publish now: that one is a plain `has_capability()` even on a new course, because
   `create_course()` writes the state before `course/edit.php` gives the creator
   `creatornewroleid`, so a publish capability reached only through that role would be refused
   after the course row exists. For the same reason `save()` gives a new course the creation
   default, not a refusal, when a public value comes from a user who may not publish yet. A course that is already public, edited by somebody who may not publish, shows the
   control frozen with `setPersistantFreeze(true)`, which renders a hidden input carrying the
   current value, so saving an unrelated change re-submits "public" and the no-change short circuit
   lets it through. (`hardFreeze()` turns persistence off and must not be used there.)
2. **The course web services and `tool_uploadcourse`**, and an approved course request. Core
   dispatches `after_form_submission` from `create_course()` (after the course row is inserted,
   with `isnewcourse = true`; `course/lib.php:1908-1910`) and from `update_course()` (before the
   row is updated; `course/lib.php:2027-2029`). `core_course_create_courses`,
   `core_course_update_courses`, `tool_uploadcourse` and `course_request::approve()` all call
   those functions, so they reach the same callback and the same capability check.
   `courseform::save()` applies the submitted element when it names a state; without it, a new
   course receives the site's creation default and an update leaves the state alone. An element
   that names no state counts as absent, by the restore's rule: an int is taken as it is, a string
   only when, trimmed, it is a whole number, and anything else (an empty or non-numeric string, a
   float, a boolean, an array), or a number that is not one of the three states, is no element. An
   int cast would read an empty value as listed over an unlisted creation default, and hand an
   unknown number to `set_state()`, which throws after `create_course()` has inserted the course.
3. **Course restore.** `backup/moodle2/backup_local_unlistedcourses_plugin.class.php` writes a
   `state` element for **every** course, a listed one included (`COALESCE(s.state, 0)`), because
   core processes `course.xml` only into a new course, with "overwrite course configuration" on, or
   for a `tool_uploadcourse` template restore, and then rewrites the course settings from the
   backup; an absent element would mean "keep whatever the target has". The restore plugin calls
   `set_state($courseid, $state, $restoringuserid)`. A restorer who may not publish cannot publish
   through a restore: the refusal is caught, logged as a restore warning, and the target keeps the
   state it already had. A write that finds the target course's state lock held by another writer
   past the wait (`local\state_busy_exception`, section 1.3) is caught the same way: the state is
   left as that writer leaves it, a restore warning says so (`restore_statebusy`), and the rest of
   the course restores. **A restorer who holds `local/unlistedcourses:publish` keeps the backup's
   public state**, with no prompt, exactly as they could set it by hand on the course form; that
   includes a backup from another site. This is an accepted limit: the restore asks the same
   capability the form asks, and the only trace is the `course_state_updated` event. Core's "same
   site" answer (`backup_general_helper::backup_is_samesite()`) is not used to refuse a foreign
   public state: it compares the hash of the site identifier, which every backup the site exports
   carries (with `wwwroot` as the fallback), so it tells an accident from nothing, and it would
   refuse the ordinary restore of a course built on a staging site into production. There is no
   clamp of an incoming public state to listed ahead of the call: on an overwrite restore into an
   unlisted course a clamp would turn a refusal into an un-hiding write. Course duplication goes
   through the same backup and restore. **The site course is skipped**:
   `process_local_unlistedcourses_state()` returns at once for it, before anything is asked or
   logged. The site home's backup carries the element like every other course's, core restores it
   over the site course with its configuration overwritten, and `set_state()` refuses the site
   course, so without the skip that restore would fail.
4. **Code** - your plugin, a test, a Behat step - calling `set_state()` directly.
5. **Applying the default to existing courses** (`applydefault.php`, `moodle/site:config`), which
   queues `task\apply_default_state`; the task calls `local\default_backfill::run()`. It gives the
   creation default to every course with **no row** that was **created before the default took its
   current value** (the latest `config_log` record of `defaultstate` when it holds the current value,
   otherwise the moment of queueing), the site course never. It inserts the rows directly rather than
   through `set_state()`: the only transition it makes is listed to unlisted, which `set_state()` does
   not gate, and the unique key on `courseid` is what stops it from overwriting a state somebody sets
   while it runs (a chunk whose transaction fails is rolled back and replayed course by course). The
   key holds the other direction too: a backfill row that lands first makes that `set_state()` call
   busy rather than overwrite it (section 1.3). It
   fires `course_state_updated` for each row, with the administrator who queued it as the user, so a
   consumer that listens for that event, as `block_compass` does, needs nothing else.

Two admin settings (`settings.php`, *Site administration > Plugins > Local plugins > Course
discoverability*) supply a state when nobody chose one. Both offer listed or unlisted, default to
listed, and never offer public, because publishing needs the publish capability of whoever creates
or restores the course and a web service call, an upload or a restore run by somebody without it
would be refused:

| Setting | Read by | Applies to |
|---|---|---|
| `local_unlistedcourses/defaultstate` | `discoverability::get_creation_default()` | the form's initial value for a new course, and every course created without the element |
| `local_unlistedcourses/restoredefaultstate` | `discoverability::get_restore_default()` | a backup restored **as a new course** whose state was not applied: no element (a backup from a site without this plugin), a value this version does not know, or a public value refused to the restorer |

The restore default is applied from `after_execute_course()`, which core runs after parsing
`course.xml` whether or not the element was there. A restore into an existing course never
receives it. A `tool_uploadcourse` template restore is `create_course()` followed by a restore into
the current course, so it gets the creation default. An unset or hand-written setting value outside
the two choices reads as listed.

**Categories** have one writer in the UI: `category.php`, reached from the category's settings
menu (the "More" menu of a category page). Core dispatches no hook from the category settings form
(`course/editcategory.php` and its form) and has no custom field handler for categories, so the
control is a page of this plugin's own. `local_unlistedcourses_extend_settings_navigation()` in
`lib.php` hangs it on core's `categorysettings` container, node key `unlistedcoursescatstate`, for a
viewer holding `managecategorystate` in that category. The page:

- refuses an id that names no category (0 or below) through
  `category_access::require_category_id()` with core's `unknowncategory`, before anything is read:
  `core_course_category::get(0)` hands the top level over to anybody who may browse the course
  list, and the category context of id 0 has no row, so the page would otherwise end on a database
  error (`require_discoverable()` asks the same first);
- calls `core_course_category::get($id, MUST_EXIST)` **before** `$PAGE->set_category_by_id()`,
  which reads the raw record and checks nothing, so a category the viewer may not see is never
  named;
- then `category_access::require_discoverable()`, which throws core's `unknowncategory` for an
  unlisted category the viewer may not discover, unless they hold `managecategorystate` there: an
  unlisted category keeps `visible = 1`, so `get()` hands it to anybody logged in, and the
  capability check alone would tell an unlisted id from a missing one;
- checks `managecategorystate` (UX only; the boundary is `set_state()`);
- writes through `categorystate::save()`, which refuses a submission that carries no state: the
  select is rebuilt on submit from the state stored now and keeps only a value among its options,
  so a form opened on a public category by somebody who may not publish, and saved after a
  publisher unlisted it, posts a value core drops. The page then writes nothing and redirects back
  with an error (`categorystate_stale`), where a cast would have read the absence as listed;
- offers "Public" only to a holder of `publishcategory`, and freezes an already public value with a
  persistent freeze, exactly as the course form does; freezes an unlisted value the same way for a
  viewer who may not pass the relist check (`category_discoverability::may_relist()`), so that a
  save never fails over a value the editor did not touch;
- renders `classes/output/category_preview.php`: for an unlisted (or about to be unlisted) category,
  the cohorts defined at it (names behind `moodle/cohort:view`, counts for everyone), the people
  holding a role at it or above, and how many people it stays visible to besides staff,
  intersected over every unlisted category above it, with a warning when that is nobody and when
  `$CFG->allowcategorythemes` is on; for an unlisted category, also how many public courses and
  subcategories listing it again would make public (counted for everybody from
  `relist_activations()`, read once by the form and handed to the preview), and, for a viewer the
  relist check refuses, that somebody who may publish them has to list it; for a public category,
  what a visitor will be served and a warning when an unlisted or hidden category on its path makes
  the public state inert.

There is no backup or restore of a category's state: Moodle has no category backup a plugin could
attach to.

### 1.5 Events

| Event | Fired by | Context | `objectid` / `objecttable` | `other` |
|---|---|---|---|---|
| `\local_unlistedcourses\event\course_state_updated` | `discoverability::set_state()` on a real change | course | course id / `course` | `oldstate`, `newstate` (ints) |
| `\local_unlistedcourses\event\category_state_updated` | `category_discoverability::set_state()` on a real change | category | category id / `course_categories` | `oldstate`, `newstate` (ints) |
| `\local_unlistedcourses\event\public_state_kept_after_move` | `local\delete_move_guard` when a row it should demote is skipped on a busy lock (section 1.6) | the course or category that kept its state | none | `deletedcategoryid` (int), `kind` (`course` or `category`, the context's level) |

The two state events are `crud = 'u'`, `edulevel = LEVEL_OTHER`, and carry the acting user
(`$userid` of `set_state()`) as `userid`. The third is a read (`crud = 'r'`, `LEVEL_OTHER`) with no
object, because nothing was written; its user is the one who deleted the category, and it is not
fired for a course or category whose context is gone by then. A no-change call fires nothing.
Deletion clean-up (below) fires nothing: core's own deletion is the audited act.

### 1.6 Deletion

- **Courses**: `db/events.php` observes `\core\event\course_deleted` and drops the row
  (`observer::course_deleted()` -> `discoverability::on_course_deleted()`). It is the event and not
  the `before_course_deleted` hook on purpose. With asynchronous course deletion
  (`moodlecourse/enablecourseasyncdeletion`) core runs the `pre_course_delete` callbacks and the
  hook when the deletion is requested, marks the course for deletion and hides it, and does not run
  them again when the adhoc task deletes it (`lib/moodlelib.php`, `delete_course()`). A row dropped
  at request time would leave a course that still exists - and may never finish deleting - without
  its state. `course_deleted` fires once, after the course is gone, in both modes. While the
  deletion is pending the course is hidden, so it is not public either.
- **Categories**: `db/events.php` observes `\core\event\course_category_deleted` and drops the
  row (`observer::course_category_deleted()` -> `category_discoverability::on_category_deleted()`),
  for the reason the course side gives: the `pre_course_category_delete` and
  `pre_course_category_delete_move` callbacks run first thing, and core can still abort after them.
  `delete_full()` throws when it meets a course `delete_course()` refuses (one with a backup or
  restore pending, for instance) and `delete_move()` returns false when it cannot move the courses;
  a row dropped from the callbacks would leave the surviving category, and with `delete_full()`
  every ancestor of the failure, without its state. The event fires once per category after its
  row and context are gone: from each recursive `delete_full()` of a descendant, and once for a
  `delete_move()`. Both observers are registered `internal`, so the row goes inside the deletion's
  transaction when the caller opened one (`core_course_delete_categories` does) and rolls back
  with it.
- **Moving contents out of a category.** `delete_move()` moves the children and courses under the
  new parent; the children keep their own rows, but the deleted category's own unlisted (or
  public) state stops applying to what it held, which follows the new parent's path from then on:
  under a listed parent it is listed.
- **A deletion with move publishes nothing** (`local\delete_move_guard`). A public row below an
  unlisted or hidden category is inert, and the move can make it effective without anybody
  holding a publish capability deciding it. `local_unlistedcourses_pre_course_category_delete_move()`
  only records, in two statements by `{course_categories}.path` and the public predicates, the
  course and category ids in the subtree whose own row is public and which are not public now; it
  writes nothing, because core can still abort. It resets the plugin's request memos first: one
  `core_course_delete_categories` call deletes several categories, and a `delete_move()` that
  aborted after moving children resets nothing, so a memo could still call a row public that is
  not, and the row would be dropped as effective and never demoted. A category with no path (only
  core's pseudo-category `top()`) records nothing, as its pattern would match every category. The `course_category_deleted` observer, after the
  category's row is dropped and the plugin's request caches are reset, asks `are_public()` again for those ids, and
  takes each one that is public now back to listed through `discoverability::unpublish_after_move()`
  / `category_discoverability::unpublish_after_move()`: `set_state()`'s own write under the state
  lock, firing `course_state_updated` / `category_state_updated` with the deleting user, and asking
  no capability (a restriction; core's `delete_move()` checks none itself, its callers have passed
  `can_move_content_to()`, and the guard asks nothing). Those two methods
  write nothing but public to listed, and are for the guard alone: public only so that it can call
  them, and no other caller, in this plugin or outside it, may. A row the move leaves inert and a row that was effective
  before the deletion are not touched. The record is per-request static state, from the callback to
  the event in the same request; an event without `contentmovedcategoryid` (`delete_full()`) drops
  it unread. The observer asks again under `state_lock::category_relist()`, the lock every
  transition out of unlisted takes, before the row locks of the demotions, and only when something
  was recorded: a relist of a category above that predicted on the path before the move (the
  deleted category still holding a row back) has either written already, and the demotion reads
  its write, or predicts after the move. Four limits, read against core's `delete_move()`
  (`course/classes/category.php`):
  1. A row whose lock another writer still holds after the five-second wait
     (`state_busy_exception`) is skipped: it stays public, and nothing retries, as the holder may be
     a publisher deciding that very row. The skip is logged on every site as
     `public_state_kept_after_move` (section 1.5), whatever the debugging level, and reported
     through `debugging()` at `DEBUG_NORMAL` as well, naming the row and the deleted category.
  2. On the management page (`course/management.php`) nothing wraps `delete_move()` in a
     transaction: core moves the courses, then the cohorts, grades and content bank contents, and
     only then deletes the category and fires the event. Between the move and the event a moved
     public course is already served under its new path. Inside `core_course_delete_categories`
     the whole call is one delegated transaction, so no other request sees that interval.
  3. Core moves the subcategories (`change_parent_raw()`) before the courses. When `move_courses()`
     returns false, `delete_move()` returns false without firing the event: the subcategories stay
     under the new parent, the category survives, and nothing is settled.
  4. The relist lock held past the five-second wait cannot abort core's deletion: what is public
     now is demoted all the same, and each recorded row still held back is logged as
     `public_state_kept_after_move` (and through `debugging()`), since the relist holding the lock
     may make it public when it writes. Inside the delegated transaction of
     `core_course_delete_categories` the locks are released before the commit, so a relist that
     takes the lock then still reads the tree as it was before the move: the lock narrows that
     window, it cannot close it.
- **Other moves are not observed.** A move of a course or a category by a holder of
  `moodle/category:manage` outside a deletion (the management page's bulk move, a change of
  parent) follows its new path, and a public row that was inert can start to apply:
  `managecategorystate` guards the state row, not the tree. Core's move events carry no previous
  category, so telling a row the move made effective from one that was effective before would
  need the path recorded on each public row; the owner chose to document it instead (README,
  "Moving a course or a category publishes what was held back", and the help of the category
  discoverability control). Two more routes of the same kind are documented, not gated:
  - **Publishing is decided at the course's current category.** `local/unlistedcourses:publish` is
    asked in the course context, which inherits from the category the course is in when the form is
    saved. On the course form, a holder of `publish` in category A who may also move the course
    into category B (`moodle/course:changecategory` there) can set "Public" and move it in one
    save: `update_course()` runs the hook before it moves the course. The end state is the one
    publishing and then moving reaches.
  - **Showing a hidden course or a hidden category re-arms a public state it held back**, and needs
    only core's visibility capability (`moodle/course:visibility`, or `moodle/category:manage` for a
    category), not `publish`. The plugin does not observe core's hide and show: a category's show
    cascades to its subtree without a per-course event.

  So a retained public row comes into effect in exactly four ways: listing the unlisted category
  again (the relist check of section 1.2), a deletion with its contents moved (taken back to listed
  by the guard above), a move (not observed), and showing a hidden course or category (not
  observed). The report builder's effect column (section 2.8) lists the held-back rows a site can
  check before the last two.

### 1.7 Privacy

Both tables record who last changed a state (`usermodified`), which is the only personal data the
plugin holds. A deletion request **detaches** the user (sets `usermodified` to 0) and leaves the
state in place: removing the row would un-hide or un-publish a course or category as a side effect
of somebody leaving the site. Each table is keyed to one context level, and the provider resolves
the table from the context it is handed.

---

## 2. Reading the state

### 2.1 Rules shared by every reader

- **Current user only.** Every per-viewer predicate answers for `$USER`. `enrol_self`'s
  `can_self_enrol()` and `enrol_apply`'s `allow_apply()` read `$USER` and take no user id, and a
  reimplementation for another user would fail open as soon as it drifted from the plugin it
  mirrors. To ask about somebody else in a test, `setUser()` first.
- **Request memos, keyed by the viewer.** Every per-viewer answer is memoised for the request under
  `"<userid>:<id>"`, because `setUser()` and "log in as" switch users inside one request. The
  anonymous answers (`is_public()`/`are_public()`) and the stored states are memoised by id alone:
  they have no viewer in them.
- **`access::reset_caches()` forgets everything** - its own memos, `discoverability`'s,
  `category_access`'s and `category_discoverability`'s. `set_state()` on either side calls it. Call
  it yourself when something the answers depend on changes inside one request: an enrolment you
  just wrote, a `visible` flag written straight to a table, a cohort membership.
- **Nothing is cached across requests**, on purpose (section 7.2).
- **A layer on top of core visibility, never a replacement.** The per-viewer predicates read no
  `visible` column and no `moodle/category:viewcourselist`: they answer `true` wholesale for a
  listed course, for a site admin, and for every category while nothing is unlisted. A course core
  hides still passes them. Ask core's own visibility question first (as core's listings already
  do) and this plugin's after it. The anonymous predicates are the exception: they reproduce the
  visibility half of core's answer because core's cannot run for user id 0 (section 2.4).
- **Answers are maps keyed by id**, deduplicated, in the order given. Ids are cast to `int`.

### 2.2 The stored state

| Method | Contract |
|---|---|
| `discoverability::get_states(array $courseids): array` | `courseid => STATE_*`. One query for every id not already known in the request, one per `local\id_chunks::SIZE` (20,000) ids past that; a missing row is listed. The right shape for a page of courses. |
| `discoverability::get_state(int)`, `is_unlisted(int)` | One course, through `get_states()`. The state only - not whether this viewer may still discover it. |
| `discoverability::state_sql(string $coursealias, string $alias = 'lus'): array` | `['join' => LEFT JOIN ..., 'column' => COALESCE(state, 0)]` for a statement of your own over `{course}`. **The way to read the state of a population**: `get_states()` ships every id as a bind parameter and pays a statement per 20,000 of them. No parameters. Both aliases must be plain lowercase identifiers and must differ, or it throws. Compare the column with `= STATE_PUBLIC` on an anonymous surface, never with `<> STATE_UNLISTED`, so an unknown stored value fails closed. |
| `discoverability::get_creation_default()`, `get_restore_default()` | The two settings, read as listed when unset or invalid. |
| `category_discoverability::get_states(array)`, `get_state(int)`, `is_unlisted(int)` | The category's **own** row only; an ancestor's state is not consulted here. |
| `category_discoverability::unlisted_ids(): int[]` | Every category whose own row is unlisted, ascending. One query per request. This is the empty-set fast path of the whole category predicate. |
| `category_discoverability::public_ids(): int[]` | Every category whose own row is public, ascending. Own state only; effective publicity is `is_public()`. |

### 2.3 Per-viewer predicates for courses (`\local_unlistedcourses\access`)

| Method | Contract |
|---|---|
| `is_course_discoverable(int $courseid): bool` | Whether `$USER` may learn that this course exists, from **the course's own state only**. An id with no row - including one that does not exist - answers `true`: existence and visibility are core's question. |
| `are_courses_discoverable(array $courseids): array` | The same for many: one statement for the states, then the eligibility rule below **only for the unlisted ones**. |
| `filter_courses(array $courses): array` | The listing filter. Accepts anything with `->id` (records, `core_course_list_element`), preserves keys. Applies the course rule **and the category term** (section 3.3). Reads `->category` off the item when present, one query for the rest, so an item's `->category` must come from a record read in the current request: one kept across a move answers for the old category. `filter_courses_public()` reads nothing off the item, for that reason. |
| `filter_courses_public(array $courses): array` | The **only** filter an anonymous page may use: keeps a course when `discoverability::are_public()` says so, reads no `$USER`, and ignores any `->category` or `->visible` the item carries (those are what a stale or hand-built list element gets wrong). Fails closed on an id it got no answer for. |
| `prime_relationships(array $enrolled, array $pending = [], array $scheduled = []): void` | Vouches, for this request and this viewer, that `$USER` holds a relationship with these courses (section 2.3.2). |
| `get_program_courses(?array $courseids = null): array` | The courses `$USER` waits for, or has opened, in a live program of theirs (`enrol_muprog`), and which are locked (section 2.3.3). |
| `program_page_url(int $courseid): \core\url` | The plugin's page that sends `$USER` to their program for a course (section 2.3.3). |
| `reset_caches(): void` | Forgets every memo of the plugin (section 2.1). |

#### 2.3.1 Who may discover an unlisted course

An unlisted course is discoverable by `$USER` when **any** of these holds (`eligible()` and
`compute_course_relationship()`):

1. **A relationship with the course** (`has_course_relationship()`):
   - the course is the site course (everybody participates on the front page);
   - staff (`is_staff()`, the one definition both the per-course path and `prime_probe()` call):
     `is_viewing()` (`moodle/course:view`, held by managers), or
     `moodle/course:viewhiddencourses` (teacher, editing teacher, course creator, manager) unless
     the viewer's own enrolment in the course is suspended, ended, or on a disabled method
     (`enrolment_has_lapsed()`: the viewer holds at least one row and the strongest state is
     `suspended`, `expired` or `none`; a role with no row at all is not lapsed) and the capability
     does not also reach them from the category context above the course. Core keeps the role an
     enrolment gave after the enrolment is suspended or ends, so without that exception a teacher
     the course has let go would keep it while a student in the same state loses it; such a
     teacher is then judged like anybody else in that state. Asked first, and the capability terms
     first within it (`staff_without_enrolment()`): they read the access data loaded once per
     request, so a manager or a teacher of the category pays no enrolment read. Only a viewer
     holding the capability through a role in the course alone needs their enrolment state, the
     same memoised read the allow-list below makes, and in a listing the probe's one bulk read of
     the viewer's rows;
   - a relationship from the **allow-list** `enrolled`, `scheduled`, `pending`, `waitlisted`
     (section 2.5). `suspended` and `expired` keep nothing by themselves; a relationship type added
     later stays out until it is put on the list on purpose;
   - locked in a live program of theirs: when the strongest state is `suspended` and the viewer
     holds a row on an `enrol_muprog` instance of the course, and only then, `get_program_courses()`
     is asked and its per-course `locked` keeps the course (section 2.3.3). A locked program row is
     always such a row and always suspended, so nobody else, a learner suspended by another method
     included, pays the program's statements;
   - an active enrolment, as `is_enrolled($context, $USER, '', true)` reads it. Every row it counts
     is one the allow-list already keeps as `enrolled`, so it is asked only when core's own memo
     (`$USER->enrol['enrolled']`) holds the course, the one answer it can add.
2. **Could join right now**: the next action (section 2.6) is `open`, `guest` or `conditional`,
   evaluated per course by asking each enrol plugin, without working out refusal reasons.

A visitor who is not logged in and the guest account are refused before any enrol plugin is asked
(`enrol_apply`'s `allow_apply()` checks neither guest status nor a capability). The rule depends on
time: the enrolment methods enforce their windows and places limits, so an unlisted course leaves
the listing of somebody who could otherwise join it while its window is shut or once it is full -
the same answer core's own enrolment icons give.

#### 2.3.2 Cost, and `prime_relationships()`

The stored states cost one statement per request. Eligibility is the expensive half - the enrolment
rows, `enrol_get_instances()` and the per-instance checks, none cached by core - and runs only for
unlisted courses and, in `filter_courses()`, for courses an unlisted category withholds. Before the
rule runs, `prime_probe()` reads what it would read course by course, for all of them at once, in at
most four statements: the course contexts and the category context above each, with every enabled
instance (the rows of `enrol_get_instances($courseid, true)`, in its order and with its filter),
every row the viewer holds, the viewer's cohorts (only when a self enrolment instance restricts by
one) and one grouped count of the rows on every capped self enrolment or `enrol_conditional`
instance. Staff by `moodle/course:view` or by the capability held above the course skip the last
three; a viewer holding it through a role in the course alone reads their rows (their enrolment
state decides whether they are staff) and, unless that enrolment has lapsed, skips the last two; and
a course the enrolment state keeps skips the last two. The rule then decides every course from those memos,
in the same order and by the same terms; enrol_self's `can_self_enrol($instance, false)` is answered
by `self_enrol_admits()`, a check-for-check copy of it and `is_self_enrol_available()` over the same
facts, held to the core methods by a parity test over every check and a fingerprint of their source
(`tests/access_probe_test.php`). An `enrol_conditional` instance is decided the same way by
`conditional_outcome()` (section 2.6.1): its own row and its count come from those statements, and
only its condition tree is still evaluated per instance, at whatever its conditions read. The other
enrol methods are still asked per instance, as their own rules read; a listing whose unlisted
courses use them pays those plugins' statements.

A caller that has already read the viewer's whole `{user_enrolments}` in one statement knows the
answer for those courses. `prime_relationships()` hands it over: it writes **true** into the
relationship memo for each id, for the current viewer, and is consumed by both the course rule and
the category term. Rules:

- **A visitor and the guest account are ignored**, as by every other entry point: the memo is read
  before the guard in `viewer_context()`, so the primer carries the guard itself.
- **Only true is ever written.** The caller vouches for a relationship it read; it is not
  authoritative about the absence of one, because being staff of a course is a relationship too and
  no enrolment table carries it. An unprimed course is computed as usual.
- **Prime before you ask.** It does not clear answers already memoised for the request.
- `$pending` includes waiting-list rows. Keyed by the viewer; `reset_caches()` drops it.

`tests/access_test.php` holds that a primed course answers without the enrolment statements, and
`tests/access_probe_test.php` that a listing costs the same for 2 unlisted courses and for 200.

#### 2.3.3 Programs (`enrol_muprog`)

Allocating a user to a program of `tool_muprog` gives them, at once, a **suspended** row on the
program's `enrol_muprog` instance of every course in it (`enrol.customint1` names the program); the
program's own sync activates a row once the allocation has started and the previous item is
complete, and suspends it again when the allocation is archived or ends; archiving the program
disables its instances. A suspended row alone cannot tell "waiting to open" from "ended": only the
allocation can, so `get_program_courses()` reads it. Neither plugin is a dependency, and none of
their classes is named: their tables are read as their own sync reads them.

A program counts for a course when **all** of these hold: the viewer holds a row (any status) on an
enabled `enrol_muprog` instance of the course; the viewer's own allocation to that program is not
archived and its end date is unset or ahead; the program is neither archived nor a draft; the
program still holds the course as an item; and the row's own end date is unset or ahead.
`tool_muprog` writes no dates on its rows and its sync never rewrites one, so a past end put there
by other code stays, core grants nothing through that row, and it is no entry.

```text
courseid => [
    'locked'   => bool,
    'programs' => list of ['programid' => int, 'name' => string (stored full name, unformatted),
                           'locked' => bool, 'opensat' => int],
]
```

**`name` is raw**: what a manager typed, neither formatted nor escaped. A consumer passes it
through `format_string()` with the program's context (`tool_muprog_program.contextid`, system when
that context is gone) and escapes it for its sink, as `output\program_list` does (plain spelling,
`['escape' => false]`, into a double-stash in `program_list.mustache`). Never print it as given.

- Per program, `locked` is the row not being active; `opensat` is the allocation's start date when
  the entry is locked and that date is ahead, else 0 (waiting for the previous step, or not locked).
- Per course, `locked` is true when the strongest relationship over **all** the viewer's rows in the
  course is `suspended` **and** an entry is locked: an enrolment that is active, starts later or
  awaits a decision, by any method, wins. Read `locked`; never re-derive it.
- Programs are ordered by `opensat` (0 first), then name, then id. `$courseids = null` answers every
  program course; a course with no entry is absent from the answer.
- `[]` for a visitor or the guest account (no statement), and while `enrol_muprog` is disabled, any
  of the `tool_muprog` tables the rule reads (`allocation`, `program`, `item`) is absent
  (`enrol_muprog` installs and enables itself without them), or the program table has no `draft`
  column (a `tool_muprog` older than that column).
- At most two statements per viewer per request, both driven by the user id, with no list of
  courses: the program rows, then, only when there is one, every row the viewer holds. Memoised per
  viewer for the whole set and dropped by `reset_caches()`. Never cached across requests: an
  allocation that ends changes no `user_enrolments` row.
- Not an entry: a self-allocation the viewer could still make, and a request awaiting approval.

`program_page_url($courseid)` is `/local/unlistedcourses/program.php?courseid=N`, a read-only page
for a logged-in user (the guest account is sent home, a visitor to the login page). It decides from
the viewer's own entries for the course, locked or not: none goes to `/course/view.php?id=N` without
reading the course, so a missing, an unlisted and an unrelated course answer alike; one goes to
`/admin/tool/muprog/my/program.php?id=P`; several are listed, each linking to its program page with
its state line ("Opens on DATE", "Opens after the previous step", "Available"), the course itself
neither read nor named. `tests/access_program_test.php` and `tests/local/program_page_test.php` hold
the rule and the page against `tool_muprog`'s own generator and sync, and skip where it is absent;
`mutations/muprog.conf` holds every term. `tests/behat/programs.feature` opens the page in a request;
its two scenarios that need `tool_muprog` skip where it is absent.

### 2.4 Anonymous predicates

| Method | Contract |
|---|---|
| `discoverability::is_public(int $courseid): bool` | Whether the course's landing page may be served to a visitor who is not logged in. |
| `discoverability::are_public(array $courseids): array` | The batched form; `is_public()` delegates to it so the two can never disagree. |
| `category_discoverability::is_public(int)`, `are_public(array)` | The same for a category's page. |
| `access::filter_courses_public(array)` | A listing filter over `discoverability::are_public()` (section 2.3). |
| `discoverability::would_be_public(array $courseids, int $relisted): array` | `courseid => bool`: the composition of `are_public()` with that one category read as not unlisted and nothing else changed. Read from the database and memoised nowhere, because it answers for a state that is not stored. |
| `category_discoverability::relist_activations(int $categoryid): array` | `['courses' => int[], 'categories' => int[]]`, each ascending: the courses (in the category or below it) and the categories below it whose own row is stored and which taking this category out of the unlisted state would make public, by the same composition (`would_be_public()`, and its category twin) rather than a copy of it. A row still held back by something else - hidden itself, under a hidden category, under another unlisted category, not public itself - is not named. Empty for a category whose own row is not unlisted. About the rows, not a viewer. A constant number of statements whatever the number of rows, the contexts preloaded. |
| `category_discoverability::may_relist(int $categoryid, int $userid, ?array $activations = null): bool` | Whether the user may publish every row `relist_activations()` names (true when there is none); the non-throwing twin of the next one, for a form and a preview. Pass the activations when you hold them already. The manage and publish checks of the category itself are not repeated here. |
| `category_discoverability::require_relist_allowed(int $categoryid, int $userid): void` | The relist check `set_state()` applies on every transition out of unlisted: `required_capability_exception` naming the first course (`publish`, at its context) or category (`publishcategory`, at its context) the user may not publish. |

A **course** is public when all of these hold:

- its own state is `STATE_PUBLIC`;
- the course row exists and is `visible`;
- every category on its path exists and is `visible`;
- no category on its path is unlisted (its own category included).

A **category** is public when its own state is `STATE_PUBLIC`, its own row exists and is
`visible`, every ancestor exists and is `visible`, and no ancestor is unlisted. **Ancestors need not
be public** - the same composition the course side uses; a strict chain would force a site to
publish its root to publish one programme area. The most specific state decides what is inside: an
unlisted course in a public category is never public, and neither is an unlisted subcategory. A
course's publicity does **not** require its category to be public: a public course in a listed
category is public. Whether a category page lists it is the page's decision (section 4.3).

Why these predicates live on the **state** classes and not on `access`/`category_access`:
everything in the access classes is an answer about a viewer (a cohort, a role, a capability), and
"public" is a property of the thing, composed from the stored state and from rows of the course and
category tables with **no capability involved**. That is necessary: core's own answer to "may this
visitor see the course", `core_course_category::can_view_course_info()`
(`course/classes/category.php:704-717`), ends in `has_capability('moodle/category:viewcourselist')`,
and `has_capability()` returns false for user id 0 whenever `forcelogin` is on
(`lib/accesslib.php:475-477`). So the visibility half of core's answer is reproduced from the rows.
An unlisted category on the path refuses for the same reason: an anonymous visitor can hold none of
the three terms that open it.

Contract:

- **Viewer-independent**: the same answer for a visitor, an administrator and a crawler. Memoised
  per id for the request, with no viewer in the key.
- **Fail-closed and non-throwing**: the ids come from an anonymous request, so a missing course,
  a missing category, a missing ancestor or an empty path is an answer, `false`, never an
  exception. No read uses `MUST_EXIST`.
- **Flat**: four statements whatever the number of ids, every `IN` list bounded by the ids asked
  about or the paths they carry, never by a population. For courses: the states, the candidates'
  own rows, the paths of their distinct categories, the visibility of every category on those
  paths, plus `unlisted_ids()` once per request. For categories: the states, the candidates' own
  rows, the visibility of their ancestors, plus `unlisted_ids()`. `tests/discoverability_test.php`,
  `tests/category_discoverability_test.php` and `tests/access_test.php` compare the reads of a call
  over 200 ids with the same call over 2.

### 2.5 The relationship vocabulary

Two public methods turn enrolment rows into a relationship with a course:

```php
access::classify_enrolment(\stdClass $row, int $now): array;   // Pure: no database, no $USER.
access::get_enrolment_state(int $courseid): array;             // $USER, one statement, memoised.
```

Both return `['type' => RELATIONSHIP_*, 'startsat' => int, 'endsat' => int]`, the dates being the
row's own `timestart` and `timeend` (0 when unset, and for `none`). `classify_enrolment()` takes a
`user_enrolments` row joined with its instance, carrying `status`, `timestart`, `timeend`, `enrol`
(the plugin name) and `instancestatus`. It is the single owner of the per-row rule: a caller that
already holds rows (a listing, a card, a cache) calls it rather than re-deriving the rule.

| Constant | Value | Rule, in the order the branches are tried |
|---|---|---|
| `RELATIONSHIP_NONE` | `none` | A row on a disabled instance, whatever its plugin and status: core's `is_enrolled()` reads none either. Tried first. |
| `RELATIONSHIP_PENDING` | `pending` | An `enrol_apply` row on an enabled instance that is not active and whose end date is unset or ahead: an application awaiting a decision, whatever its start date - that is `enrol_apply`'s own queue rule. That plugin writes an awaiting application with the suspended status, so an approved learner suspended with no end date or one ahead reads pending too, as in its queue. |
| `RELATIONSHIP_WAITLISTED` | `waitlisted` | The same, on the waiting list (`status = 2`). |
| `RELATIONSHIP_NONE` | `none` | A row whose end date precedes its start date. Also: no row at all. |
| `RELATIONSHIP_EXPIRED` | `expired` | Any row whose end date has passed, whatever its status - an ended enrolment, an approved application the expiry sweep suspended, a waiting-list row the queue no longer counts. |
| `RELATIONSHIP_SUSPENDED` | `suspended` | A row that is not active and has not ended. |
| `RELATIONSHIP_SCHEDULED` | `scheduled` | An active row whose start date is still ahead. Core does not call this user enrolled yet. |
| `RELATIONSHIP_ENROLLED` | `enrolled` | An active row, inside its window. |

`get_enrolment_state()` reads every row the viewer holds in the course in one statement and keeps
the strongest by rank: **enrolled > scheduled > pending > waitlisted > suspended > expired > none**.
Between two scheduled rows the earlier start wins (the date the user waits for); between two expired
rows the later end wins (when access ended). A visitor, the guest account and the site course answer
`none` without a statement. Staff status and "could enrol" are not enrolments and are not reported
here.

### 2.6 The next action

```php
access::get_next_action(int $courseid): array;          // Asks each enrol plugin; memoised per viewer.
access::get_next_actions(array $courseids): array;      // A page of courses (up to 20,000 ids) in at most four statements, enrol_conditional and enrol_apply aside (2.6.3).
```

What `$USER` may do now to join the course, **independent of the relationship**: a viewer who is
scheduled, has applied or is suspended may still be offered another route in. The answer:

```php
[
    'type'        => NEXT_OPEN | NEXT_GUEST | NEXT_CONDITIONAL | NEXT_BLOCKED | NEXT_NONE,
    'routes'      => [['kind' => 'self'|'apply'|'fee'|'paypal'|'autoenrol'|'conditional', 'instanceid' => int], ...],
    'guest'       => GUEST_FREE | GUEST_KEY | null,
    'conditional' => ['prerequisiteid' => int, 'instanceid' => int] | null,
    'blocked'     => BLOCKED_* | null,
    'opens'       => int | null,   // a timestamp
]
```

| `type` | Meaning |
|---|---|
| `open` | At least one route would take the viewer now; `routes` lists every one, in the course's own order of methods. |
| `guest` | No route, but an enabled guest instance; `guest` is `free` when one asks for no key (free beats key). |
| `conditional` | No route, no guest access, but an `enrol_coursecompleted` instance will enrol the viewer on completing the course it names; the first such instance is reported. |
| `blocked` | Nothing on offer, but a method that exists for the viewer refuses them now; `blocked` carries the most useful reason. |
| `none` | Nothing on offer. A visitor, the guest account, a missing course and the site course answer `none` without asking any plugin. |

A route's `kind` is the enrol plugin's name, so `enrol_conditional`'s route reads `conditional`: it
shares only its spelling with the `conditional` type and key, which stay `enrol_coursecompleted`'s
promise.

`guest` and `conditional` are filled whenever such an offer exists, whatever the summary; `blocked`
and `opens` only when the summary is `blocked`. When several methods refuse, the reason is the most
useful one by `BLOCKED_PRIORITY`: `window` > `full` > `cohort` > `own_row` > `off`.

| `BLOCKED_*` | Value | Meaning |
|---|---|---|
| `BLOCKED_WINDOW` | `window` | The enrolment window has not opened yet, or has closed. |
| `BLOCKED_FULL` | `full` | No place left. |
| `BLOCKED_COHORT` | `cohort` | Restricted to a cohort the viewer is not in. |
| `BLOCKED_OWN_ROW` | `own_row` | The viewer's own enrolment stands in the way: a row on that instance, or one in the course. |
| `BLOCKED_OFF` | `off` | No new enrolments, no price, or a refusal the instance fields do not explain (the self enrolment capability, an autoenrol rule, `enrol_conditional`'s capability or condition tree). |

#### 2.6.1 What each enrolment method is asked

Each method is asked the question its own enrolment page asks. Methods other than these (manual,
cohort sync, meta link, ...) offer a learner nothing to act on and are ignored.

| Method | Offers | Asked | Reasons when it refuses, in its own order |
|---|---|---|---|
| `enrol_self` | route `self` | `can_self_enrol($instance, false) === true` (strictly: it can return `null` when its cohort was deleted) | `window`, `off` (new enrolments off), `own_row`, `full`, `cohort`; otherwise `off` |
| `enrol_apply` | route `apply` | `allow_apply()` and the places limit (`is_full()` when the plugin has it), on an instance where the viewer holds no row; only for a build that provides `allow_apply()` | `own_row` first; then `off`, `window`, `cohort` (also for the `-1` restore sentinel); then `off` again for a viewer who applied to the course through another method whose role decides applications; then `full` |
| `enrol_fee`, `enrol_paypal` | route `fee` / `paypal` | what their `enrol_page_hook()` tests before offering the payment button: no row of the viewer's on the instance, the window open, a cost of at least 0.01 (the plugin default when the instance cost is zero or less) | `own_row`, `window`, `off` |
| `enrol_guest` | `guest` | any enabled instance; a key, when set, is asked for on entry | - |
| `enrol_autoenrol` | route `autoenrol` | the plugin's own `enrol_allowed()`; only for a build that provides it | `own_row` (a row on the instance, or any row in the course when the instance does not enrol people already enrolled), `off`, `window`, `full`; a refusal by its rule reads `off` |
| `enrol_coursecompleted` | `conditional` | only for a viewer **actively enrolled in the prerequisite** course the instance names; anybody else is offered nothing by it, not even a refusal, because naming the course to them would defeat the unlisting | `own_row`, `window` |
| `enrol_conditional` | route `conditional` | `conditional_outcome()`, a check-for-check copy of the plugin's `can_self_enrol($instance, false)` (instance enabled, window, new enrolments, own row in any status, places limit, `enrol/conditional:enrolself`) with the condition tree evaluated by the plugin's own `evaluate_conditions()`; admitted only when that answers `null` (no conditions) or a result whose `is_met()` is strictly true, so an **unknown** result (invalid tree, uninstalled or disabled condition type, a condition that threw) refuses; there is no cohort check (`customint5` is never read: the cohort is a condition); only for a build that provides `evaluate_conditions()` | `window`, `off` (new enrolments off), `own_row`, `full`; the capability and the conditions both read `off`, on purpose |

The methods outside core are optional: `allow_apply()`, `enrol_allowed()` and
`evaluate_conditions()` are called through the plugin object behind `is_callable()`, never by
naming a class of theirs (nor of `local_enrolconditions`, `enrol_conditional`'s engine). A build
without the method offers nothing.

`enrol_conditional` is the second method decided by a copy rather than by calling the plugin,
because its `can_self_enrol()` renders the reasons of a refusal through `$OUTPUT` and reads its own
row and count per instance, which a listing must not pay per course. Every door - the per-course
answer, unprimed or primed by a listing, and the batch, and through them `opens` - calls the one
rule; `tests/access_conditional_test.php` holds it to the plugin on all three paths and by a
fingerprint of the plugin's four methods (`can_self_enrol()`, `get_self_enrol_status()`,
`is_self_enrol_available()`, `get_instance_status()`). After enrolment the engine may suspend a
row, remove it or only log: a row it suspended is `suspended` (section 2.5) and keeps no unlisted
course, and it bars the viewer from the instance as their own row (`own_row`).

#### 2.6.2 The `opens` contract

`opens` says when a refused route would take the viewer: the earliest enrolment start date still
ahead among the instances whose **only** refusal is that their window has not opened yet. Each
such instance is asked again by the same rule with its start date cleared, and counts when it then
offers a route (`self`, `apply`, `fee`, `paypal`, `autoenrol`, `conditional`). An instance that
would still refuse (full, cohort, own row, new enrolments off, the self enrolment capability, an
autoenrol rule, an `enrol_conditional` tree the viewer does not meet now) gives no date; neither
does a window that has closed, one that ends before it starts, nor `enrol_coursecompleted`, which
offers no route. A `date` condition inside an `enrol_conditional` tree gives no date either: the
engine has no API that says when a tree will be met, so only the instance's own window is dated.

`blocked` stays the most useful reason across the instances, so it reads `window` unless another
instance's refusal outranks it. **A surface that shows when enrolment opens reads `opens`, never
`blocked`, and never works a date out itself.** Like an open route, a date says when the
instance's own rule admits the viewer, not that a key, a payment or another method will not stand
in the way.

#### 2.6.3 Per course or batch

| | `get_next_action()` | `get_next_actions()` |
|---|---|---|
| Asks | each enrol plugin, per instance | the same rules, read from at most four bulk statements: the enabled instances (whole rows, because the conditions of `enrol_conditional` and `allow_apply()` receive the instance, with course contexts preloaded), every row the viewer holds, the viewer's cohorts (only when an instance restricts by one), one grouped count per capped instance (only when one is capped); plus, per `enrol_conditional` instance that passes every other check, whatever its conditions read (the engine has no bulk API), and, in a course where the viewer holds a row on another `enrol_apply` instance, whatever `allow_apply()` reads |
| Drops | nothing | `enrol/self:enrolself` and the autoenrol rule, which SQL cannot read; nothing of `enrol_conditional`, whose capability and conditions it asks through the same rule as the per-course form, so the two answer alike for that method; nothing of `enrol_apply`, asked itself where the viewer applied through another method of the course |
| May differ | - | may answer `open` where the per-course form answers `blocked`, **never the reverse** |
| `opens` | as above | checks the self enrolment capability before dating and never dates an autoenrol instance with a rule, so it may answer `null` where the per-course form dates, **never the reverse** |
| Input | one course | a **page** of courses: up to 20,000 ids go into one `IN` list; a longer list stays correct and pays statements 1 and 4 once per 20,000 |

Two rules follow:

- **Neither decides whether a course may be named.** A caller that prints a next action for a course
  in a listing must already have filtered the listing with `filter_courses()`. The batch errs towards
  open by design, so wiring it into a discoverability decision would name unlisted courses to people
  the enrol plugins refuse.
- The discoverability rule itself uses the per-course evaluation **without reasons**: a listing that
  probes unrelated unlisted courses must not pay statements to explain refusals nobody reads.

### 2.7 At a glance

| Method | Viewer | Memo key | Cost |
|---|---|---|---|
| `discoverability::get_states()` | none | course | 1 per request for unknown ids (up to 20,000 ids; one more statement per chunk beyond it) |
| `discoverability::state_sql()` | none | - | 0: a join in your statement |
| `discoverability::are_public()` / `is_public()` | none | course | 4 + `unlisted_ids()` |
| `category_discoverability::are_public()` / `is_public()` | none | category | 4 including `unlisted_ids()` |
| `discoverability::would_be_public()` | none | - | as `are_public()`, never memoised |
| `category_discoverability::relist_activations()` / `may_relist()` | none / the given user | - | constant: the state, the path, one statement per kind of row, both compositions; `may_relist()` reads no context more when handed the activations |
| `access::filter_courses_public()` | none | course | as `are_public()` |
| `access::are_courses_discoverable()` / `is_course_discoverable()` | `$USER` | viewer:course | 1 for states + at most 4 for the probe of the unlisted ones (1 for a manager or a teacher of the category, 2 for a teacher by a role in the course, 0 for a visitor); plus what enrol methods other than self, guest and manual ask per instance |
| `access::filter_courses()` | `$USER` | viewer:course | the above, with the courses under an unlisted category in the same probe, + the category predicate |
| `category_access::are_categories_discoverable()` / `filter_categories()` | `$USER` | viewer:category | at most 4 per request; 1 when nothing is unlisted |
| `access::get_enrolment_state()` | `$USER` | viewer:course | 1 per course |
| `access::get_next_action()` | `$USER` | viewer:course | statements per instance |
| `access::get_next_actions()` | `$USER` | - | at most 4 per call, plus what `enrol_conditional` and `enrol_apply` read where section 2.6.3 says they are asked, up to 20,000 ids (one more set of statements per chunk beyond it); 0 for a visitor |
| `access::get_program_courses()` | `$USER` | viewer | at most 2 per request whatever is asked (1 when the viewer holds no program row); 0 for a visitor, the guest account, or a site without programs |

---

### 2.8 Custom reports

`classes/reportbuilder/` exposes both tables to the report builder: the entities
`course_state` and `category_state` (columns and filters `state`, `effect`, `timemodified`) and
the data sources `datasource\courses` and `datasource\categories`, which join core's course,
category and user entities. Another plugin's data source can add either entity: hand it the
aliases of `{course}` and `{course_categories}` with `set_table_alias()` and add the join
`get_state_join()` returns.

The `effect` column is the anonymous predicate of section 2.4 written as SQL
(`reportbuilder\local\helpers\public_effect`), so that a report can filter, sort and count by
it; `is_public()` and `are_public()` remain the answer a page asks. The expression reads "every
category of the path exists and is visible" as "as many visible rows match the path as
`course_categories.depth` says", and its tests hold it to `are_public()` over every way a public
state is held back. A change to that composition is a change to both.

The data sources apply no per-viewer rule: a report lists every course to its audience, as
core's Courses data source does (section 7.3).

## 3. Category semantics

### 3.1 State is a property of the path

`\local_unlistedcourses\category_access` answers the per-viewer question:

| Method | Contract |
|---|---|
| `is_category_discoverable(int $categoryid): bool` | Whether `$USER` may learn that this category exists. |
| `are_categories_discoverable(array $categoryids): array` | The same for many. |
| `filter_categories(array $categories): array` | Accepts `core_course_category` objects, `course_categories` records and bare ids in one array, preserves keys. An item that carries its own `path` costs nothing to resolve, so that `path` must come from a record read in the current request: one kept across a move answers for the old path. `access::filter_courses_public()` is the stricter rule, reading nothing off the item. |

A category is **effectively unlisted** when it or any ancestor carries the unlisted row, read from
`course_categories.path`. One row withholds a whole subtree, and clearing a child's own row cannot
un-hide it. The quantifier over the path is **AND**: for **every** effectively unlisted category U
on the path, the viewer must satisfy one of three terms. Two nested unlisted categories need
eligibility for both; the inner one is not a way out of the outer one.

### 3.2 The three terms

For each unlisted category U on the path:

1. **Cohort**: the viewer belongs to a cohort whose context is **U's own** context. Not an
   ancestor's and not the system one: a system cohort is how most sites hold their whole student
   body, and treating it as a relationship with one category would admit everybody. Membership is
   read from `{cohort_members}` directly, never through `cohort_get_user_cohorts()`, which filters
   `visible = 1` (`cohort/lib.php`): an invisible cohort is a normal way to run an automatic
   membership rule, and it still grants.
2. **Role**: any role assignment in U's context **or an ancestor category context** of U - the
   path prefix up to and including U. A role at a category below U, or at a course inside it, is a
   relationship with something U contains, not with U, and grants nothing. System-context
   assignments are not read: a role held site-wide says nothing about one category.
3. **Staff**: `has_capability('moodle/category:viewhiddencategories', U)`, core's own idiom for
   "may see a hidden category" (course creator and manager by archetype). This is what admits a
   manager or course creator assigned at the system context.

Further rules:

- **Site admins** discover everything, decided before any term is read.
- **Visitors and the guest account** discover nothing that is effectively unlisted, and the cohort
  and role queries are skipped for them.
- **The empty-set fast path**: when `unlisted_ids()` is empty, every category answers `true` for one
  statement, for everybody. This is what makes it affordable to ask on every listing, and it is held
  by its own mutation gate.
- A category that does not exist answers `false` while anything is unlisted. Category id 0, the top
  level, is not a category: it answers `true` only while nothing is unlisted, so do not ask about it.
- **Role switching does not change a category answer.** The role term is a raw read of
  `{role_assignments}`, which no switch touches, and `has_capability()` at a category context ignores
  a switch made in a course. A manager who switches to student inside a course keeps the category
  tree they administer.

The budget is at most four statements per request whatever the size of the listing: the unlisted
ids, the paths the caller did not carry, the viewer's cohorts at unlisted categories, and the
viewer's category role assignments; context instances come from accesslib's cache on top of that.
It holds for `filter_categories()` and `are_categories_discoverable()`, and for single calls on
categories a filter has already answered in the request. A cold single call,
`is_category_discoverable()` on a category nothing has asked about yet, costs one statement for its
path, so a caller walking many categories one at a time pays one statement per category: ask for
them in one batch call instead.

Who discovers an unlisted category C, and the courses inside it, in listings:

| Viewer | C in `filter_categories()` | A listed course inside C in `filter_courses()` |
|---|---|---|
| Site admin | yes | yes |
| Holds `moodle/category:viewhiddencategories` at C (manager or course creator, at C, above it or at system) | yes | yes |
| Any role assignment at C or an ancestor category | yes | yes |
| Member of a cohort defined at C | yes | yes |
| Member of a system cohort only; a role at system only without the capability | no | only courses they have a relationship with |
| Editing teacher of a course inside C, enrolled student, applicant | no | their own course only |
| Somebody who merely could self-enrol | no | no (in listings; see 3.3) |
| Visitor or guest | no | no |

### 3.3 The category term applies to listings only

`access::filter_courses()` drops a course whose category is effectively unlisted for this viewer
**unless** the viewer has a relationship with the course: enrolled (or scheduled), an application
pending or on its waiting list, or staff of it. Being able to enrol right now does **not** rescue it:
an open self enrolment instance is the normal case inside an unlisted category, so honouring it would
leave the category rule withholding nothing.

`is_course_discoverable()` and `are_courses_discoverable()` never read the category. Pages reached
by a link - `enrol/index.php`, `course/info.php`, a theme's landing page - are gated on those
methods, and a listing rule placed there would become an enrolment block: somebody handed the link
to a course inside an unlisted category, who may enrol in it, must still be able to. **Never move the
category term into `is_course_discoverable()`.**

The anonymous side is consistent with this: `discoverability::is_public()` refuses a course with an
unlisted category anywhere on its path.

### 3.4 Public categories

| Arrangement | `category_discoverability::is_public()` |
|---|---|
| Public, visible, every ancestor exists and is visible, none unlisted | `true` |
| Public under an unlisted ancestor | `false` |
| Public, but hidden itself or under a hidden ancestor | `false` |
| Listed or unlisted, however visible | `false` |
| An id that does not exist, or a state row whose category is gone | `false`, no exception |

A public category is meant to be named, so none of the surfaces in section 7.3 is a leak for it.
What a visitor is served inside a public category is the theme's decision; the plugin's answer for
the courses is `filter_courses_public()`, which keeps only courses whose **own** state is public. A
category-level act never writes the state of the courses inside it.

It can still stop holding one back, and that is gated. A course or subcategory whose own row is public stays public in its
row while an unlisted category above it holds it back, and taking that category out of the unlisted
state, to listed or to public, brings it into effect: `set_state()` then asks the publish capability
of each such row at its own context (the relist check, section 1.2), and the category page freezes
the control and says so for a viewer who may not. `relist_activations()` (section 2.4) is the
prediction; a theme or tool that offers the same transition can show it with `may_relist()`.

---

## 4. Integrating a theme

### 4.1 Why a theme, and not this plugin

Overriding a core renderer is a theme privilege. `theme_config::renderer_prefixes()`
(`lib/classes/output/theme_config.php:656-666`) returns only `theme_<name>` prefixes, for the theme
and its parents, and Moodle has no `db/renderers.php` mechanism for plugins (a theme's own
`renderers.php` file is loaded for that theme only). A local plugin cannot substitute
`core_course_renderer`. So the **decision** lives here and the **rendering** lives in the site's
theme, which calls the predicates.

### 4.2 Listings

Override the course renderer methods that **produce both the rows and the count**, and filter
there:

- Filter course rows with `access::filter_courses()` where they are fetched, then paginate and count
  what is left. A paging bar or a "N results" line counted before the filter leaks the withheld
  courses (an empty second page, a count larger than the list).
- Filter category nodes with `category_access::filter_categories()` or
  `is_category_discoverable()`, including the expand affordance: an arrow that opens onto nothing is
  an existence signal of its own.
- Keep a net in the method most listings funnel through (`coursecat_courses()`), for surfaces you
  did not enumerate, but do not rely on it alone: the `$totalcount` it receives was counted by
  somebody else.
- Any line that prints a course's category name ("Category: ...", a card badge) must ask
  `is_category_discoverable()` too.

### 4.3 Pages reached by a link

A withheld course or category can still be reached by a guessed or shared URL. Gate those pages on
the per-viewer predicates, early - before core's page code redirects on its own:

- `enrol/index.php?id=N` and `course/info.php?id=N` (which also accepts `?name=<shortname>`) on
  `access::is_course_discoverable()`;
- `course/index.php?categoryid=N` on `category_access::is_category_discoverable()`.

A hook on `\core\hook\after_config` is early enough; skip CLI, AJAX and web service requests and
install or upgrade. Answer a refusal with the same page whatever the reason, so a guessed id learns
nothing. Two recommendations from the reference implementation:

- **Do not ghost visitors.** For somebody who is not logged in the predicate can only answer "no",
  and ghosting would strand a user who would be eligible the moment they sign in. Let core send them
  to the login page; the decision is taken again on the way back.
- **Fail open on a missing dependency** for this per-viewer ghost (nobody is ghosted), but **fail
  closed** for the anonymous gate in 4.4. One withholds a page from somebody who may be entitled to
  it, the other withholds a page from the internet. Pin both with tests that hand the adapter a class
  that does not exist.

### 4.4 Anonymous visitors on a `forcelogin` site

`forcelogin` is not an ambient gate: core reads `$CFG->forcelogin` explicitly in a number of places
(`require_login()` among them), and a page that never calls `require_login()` - as
`login/index.php` does not - is reachable anonymously with `forcelogin` left on. A public landing
page is built that way:

1. **Run `discoverability::is_public()` first**, before the course is looked up, and answer every
   non-public course - unlisted, hidden, listed, or not there at all - with the same refusal (the
   login page), so an anonymous client cannot tell which ids exist.
2. **Do not call core's `can_view_course_info()` for a visitor.** It ends in a capability check, and
   capabilities are hard-denied to user id 0 under `forcelogin`; its visibility half is already
   inside `is_public()`.
3. **List with `access::filter_courses_public()`**, or, for a statement of your own over a whole
   subtree, with `discoverability::state_sql()` compared `= STATE_PUBLIC` together with
   `c.visible = 1`, followed by `are_public()` on the page slice for the category path. Never with a
   per-viewer predicate.
4. A category's anonymous page asks `category_discoverability::is_public()` the same way, before
   anything else. A theme that renders it through `core_course_category::get($id, ..., true)`
   (`alwaysreturnhidden`) must run the predicate first and refuse on `false`; the ordering is the
   whole safety of it.

### 4.5 Files for anonymous pages

Core requires login for a course's `summary` and `overviewfiles` areas under `forcelogin`
(`lib/filelib.php:4964-4967`), so the course image and images embedded in the summary answer a
visitor with a redirect to login. A plugin component's own file areas, on the other hand, are
dispatched by `file_pluginfile()` to `<component>_pluginfile()` with no login check of its own (the
generic branch at the end of `file_pluginfile()`). That is what makes an anonymous image route
possible: serve the files through a pluginfile callback of the **theme's** component and, inside it,

- re-run `discoverability::is_public()` from scratch on every request (the page that minted the URL
  is not trusted);
- check that the course id in the path is the context's own instance;
- serve images only, so an uploaded `.html` cannot become same-origin script for every visitor;
- decide cacheability yourself (`private` keeps a shared proxy from serving an un-published image).

Boost Union's flavour files are not reachable this way: its
`theme_boost_union_flavours_require_login_for_file()` calls `require_login()` whenever `forcelogin` is
on, so a flavour's logo or background answers a visitor with the login page.

### 4.6 Telling a course's managers that it is public

A course can become public without anybody choosing it on the course form: a restore by somebody
who holds `local/unlistedcourses:publish` keeps the backup's public state with no prompt, from
another site's backup too (section 1.4, item 3), and the only trace is the `course_state_updated`
event. A retained public state also comes into effect, with no event of this plugin's, when the
course is moved or a hidden course or category above it is shown (section 1.6). The plugin renders nothing, so
whoever draws the course pages should say so to the people who manage the course:

- show a notice on the course page to the holders of `discoverability::CAPABILITY_PUBLISH` in the
  course context, the people who could undo it;
- read the stored state with `discoverability::get_state($courseid)` and show the notice when it
  is `discoverability::STATE_PUBLIC`;
- tell them as well whether visitors are really served the course, with
  `discoverability::is_public($courseid)`: a public state on a hidden course, or under a hidden or
  unlisted category, is inert, and the notice is more useful when it says which.

Both are memoised for the request: `get_state()` costs one statement, `is_public()` four plus the
unlisted category ids (section 2.7).

---

## 5. Worked examples

### theme_dimensions

The reference implementation: a Moodle 5.3 community theme, child of Boost Union, with a hard
dependency on this plugin (`$plugin->dependencies`). It consumes `access`, `discoverability`,
`category_access` and `category_discoverability`.

| Concern | Theme class | What it calls, and why |
|---|---|---|
| Listings | `theme_dimensions\output\core\course_renderer` (extends Boost Union's) | `access::filter_courses()` in `coursecat_courses()` (the net), and in `coursecat_category_content()`, `search_courses()`, `frontpage_available_courses()` and `tagged_courses()`, which fetch, filter and only then paginate; `category_access::filter_categories()` / `is_category_discoverable()` in `coursecat_category()`, `coursecat_tree()`, `coursecat_subcategories()`, `coursecat_category_content()` (the AJAX expander enters there with an id from the request), `course_category()`, `course_category_name()` and `coursecat_coursebox_content()` (Boost Union's card badge names the category through its own helper). |
| Ghosting by link | `local\hook\after_config`, `local\landing\redirector` | `is_ghosted()` over `access::is_course_discoverable()` for `enrol/index.php` and `course/info.php`; `is_category_ghosted()` over `category_access::is_category_discoverable()` for `course/index.php?categoryid=N`. Visitors are not ghosted; both fail open when the plugin is missing. |
| Course landing page | `landing.php`, `local\landing\request` | No `require_login()`. `request::handle()` refuses a visitor unless `local\landing\publicaccess::is_public()` (a fail-closed adapter over `discoverability::is_public()`), then ghosts a logged-in user through `redirector::is_ghosted()`, then mirrors the guards of `enrol/index.php`, skipping the category capability check for a visitor. |
| What the landing page offers | `local\landing\resolver`, `output\landing_page` | `access::get_enrolment_state()` and `get_next_action()` for the viewer's relationship and the route to offer. The resolver keeps its own per-method rules. For the `conditional` route (`enrol_conditional`) it lists the method where the method's `is_self_enrol_available()` holds and the viewer has `enrol/conditional:enrolself`, and never evaluates the condition tree: the method's own panel shows the enrol button or the conditions still missing. So it can list the method for a viewer `get_next_action()` answers `blocked` for. |
| Anonymous files | `theme_dimensions_pluginfile()`, `local\landing\publicfiles` | `resolve()` re-checks `publicaccess::is_public()` per request; `viewer_may_see_many()` uses `access::are_courses_discoverable()` for a logged-in reader's cards. |
| Category showcase | `local\category\population`, `guard`, `cards`, `classifier`, `enrichment` | Core visibility first, then `category_access::filter_categories()` and `access::filter_courses()`; `access::prime_relationships()` from the viewer's enrolment rows, read in one statement; `discoverability::state_sql()` to read each course's state inside the subtree statement (`= STATE_PUBLIC` for the anonymous shell); `filter_courses_public()` and `category_discoverability::are_public()` for the anonymous page; `classify_enrolment()`, `get_enrolment_state()` and `get_next_actions()` for the cards and their opening dates. Unrelated unlisted courses are probed per course up to a cap and the rest withheld (fail closed). Its `classifier` keeps its own per-method rules and errs towards open: a `conditional` instance (`enrol_conditional`) reads open from its window, its new-enrolments switch and its places, with no capability and no condition tree, so a card can read open where `get_next_actions()` answers `blocked`; the landing page judges. |
| Anonymous category page | `local\category\publicaccess` | A fail-closed adapter over `category_discoverability::is_public()`, with the theme's own on/off switches folded in, asked by the page, the forward from `course/index.php`, the image route and the Open Graph tags. |
| Tests | `tests/behat/behat_theme_dimensions.php` | A step `the course "X" is "listed\|unlisted\|public" for discoverability` writing through `discoverability::set_state()` as the site administrator. |

### block_compass

A "My courses" block with a **hard dependency** on this plugin. It owns no rule about what an
enrolment row means:

- `block_compass\local\relationship` is its one door to `access::classify_enrolment()`, called once
  per cached inventory row.
- It shows four relationships - `enrolled`, `scheduled`, `pending`, `waitlisted` - and compares
  against the `RELATIONSHIP_*` constants in `explore`, `cards`, `inventory` and `attention`.
- Its `relationship::SHOWN` order mirrors this plugin's rank, and its `relationship_test` holds that
  order against `get_enrolment_state()` over the same rows.
- Its `catalogue::ROUTE_METHODS` keeps its own list of enrolment methods for the shared,
  viewer-independent prefilter of the open-courses line, the `conditional` route
  (`enrol_conditional`) among them. Which of those courses a viewer is offered is this plugin's
  answer: `news` keeps a course only where `get_next_actions()` says `open`, so the condition tree
  is evaluated here, once per viewer and cached by the block for 30 minutes.

### local_dimensions

A learning-plan plugin for which this one is **optional**. `enrolment_provider::get()` selects
`enrolment_provider_unlisted` only when its `useunlistedcourses` setting is stored as `'1'` and
`unlisted_available()` finds `get_enrolment_state()`, `get_next_action()` and `get_next_actions()`
on `local_unlistedcourses\access`; otherwise it falls back to its own core-only rule.

- Per course it calls `get_enrolment_state()` and `get_next_action()`; for a list, `get_next_actions()`
  once and `get_enrolment_state()` per course.
- It maps the answers from **string literals**, not this plugin's constants, so it never names a class
  of this plugin outside the provider; its `enrolment_provider_unlisted_test` holds the literals
  against the constants wherever this plugin is installed.
- It reads `opens` for the "Enrolment opens on" chip, `startsat`/`endsat` for scheduled and expired
  cards, `guest` (`key` versus free) and `conditional.prerequisiteid`.

---

## 6. The supported API and what a change breaks

The supported API is what this guide documents as public: the methods in sections 2 and 3, the
`STATE_*`, `RELATIONSHIP_*`, `NEXT_*`, `BLOCKED_*` and `GUEST_*` constants **and their string or
integer values**, the array shapes they return, the capabilities, the events and the two settings.
Everything private in `classes/` may change.

A change of meaning is a change to the consumers too:

| Change | Breaks |
|---|---|
| A `RELATIONSHIP_*` value, the rank order, or the row fields `classify_enrolment()` reads | block_compass (`relationship`, `relationship_test`), local_dimensions (literal map and its test), theme_dimensions (`classifier`, cards) |
| A `NEXT_*`, `GUEST_*` or `BLOCKED_*` value, a key of the next-action shape, or the `opens` rule | local_dimensions (`translate()`, the opening-date chip), theme_dimensions (landing page offer, showcase cards) |
| Removing or renaming `get_enrolment_state()`, `get_next_action()` or `get_next_actions()` | local_dimensions silently falls back to its own rule (`unlisted_available()` answers false) |
| The meaning of `is_course_discoverable()` or `filter_courses()` | theme_dimensions listings, the ghost of `enrol/index.php` / `course/info.php`, the landing page and its tests |
| The meaning of `is_category_discoverable()` or `filter_categories()` | theme_dimensions listings, the category ghost and the showcase |
| The composition of `is_public()` / `are_public()` on either class, or `state_sql()` | theme_dimensions anonymous landing page, image route, public category page |
| `set_state()` signature or gate | every Behat step and PHPUnit fixture that writes a state (here and in theme_dimensions) |
| The shape or the `locked` rule of `get_program_courses()`, or `program_page_url()` | theme_dimensions and block_compass, once they read `locked` to badge a course and link it to the program page |

---

## 7. What the plugin does not do

### 7.1 It renders nothing

No listing, landing page, enrolment page, Open Graph tag or image route lives here (section 4.1).
A public course or category is **armed but inert** until the site's theme serves it: the plugin
only says "may be served anonymously".

### 7.2 It caches nothing beyond the request

The per-viewer answers depend on cohort membership, and cohort membership can change without an
event: `tool_dynamic_cohorts`, for one, writes `cohort_members` in bulk without firing
`cohort_member_added` or `cohort_member_removed`. A cache invalidated by those events would keep
showing a course to somebody just removed from the cohort that gated it. The answers also depend on
`time()`, through the enrolment windows. Request-scoped memos only; a cross-request cache of the
stored state alone would buy nothing and add a second place to keep coherent.

### 7.3 It does not cover every surface

**Unlisting is a listing rule, not a permission.** The predicates are consulted only where
something calls them. Surfaces that reach course or category names by their own route, and so
still name unlisted ones, include:

| Surface | Notes |
|---|---|
| Web services: `core_course_search_courses`, `core_course_get_courses_by_field`, `core_course_get_categories` | They ask core's visibility only. `core_course_search_courses` is `ajax => true` (`lib/db/services.php`), callable from any logged-in browser session. Remove the services from the site when the mobile app is not used. (`core_course_get_courses` and `core_enrol_get_users_courses` refuse or skip a course the caller cannot enter.) |
| The Moodle App | Uses the web services above. |
| Navigation tree, course index drawer, `block_navigation`, the breadcrumb of a course page inside an unlisted category | Node builders run at page initialisation. |
| `block_course_list` | Prints category names without a renderer call, and course names too, to a viewer with no courses of their own, on a site with one top category and at most 200 courses (the front page counts as one); do not place it. |
| Boost Union smart menus listing courses | Cached per user; avoid course-listing smart menus over unlisted courses or categories. |
| Report builder: core's course and category entities and data sources, and this plugin's own (section 2.8) | A report lists every course and category to its audience. Keep reports that name them to an audience of staff. |
| `course/request.php` | Names the requested category; keep course requests off, or the category listed. |
| `block_myoverview` and other "my courses" surfaces | Name the category of the viewer's own courses, which they already keep. |
| Course files through `pluginfile.php`, badge pages and the badge web services (`core_badges_get_badge`, `core_badges_get_user_badges`, `core_badges_get_user_badge_by_hash`) | Reach course names and files by their own route: a course badge names its course, and the page of a badge earned by completing courses names each of them. The badge pages (`badges/badge.php`, `badges/badgeclass.php`) ask for no login, and neither does the badge's data page (`badges/json/badge.php`), whose criteria name the courses they require. Award no badge from an unlisted course to be seen outside it, nor a site badge that requires completing one. Turning badges off (`enablebadges`) closes the services, not these three pages. |
| Course completion that requires another course: the "Course completion status" block's details page and the service `core_completion_get_course_completion_status` | Name the required course, with a link, to every learner tracked in the course that requires it. Do not require an unlisted course from a course with other learners. |
| The user profile page (`user/profile.php`): its "Course details" node | `lib/myprofilelib.php` lists the courses in which the profile's user has an active enrolment, by name and with a link, to anybody core lets view that profile; it skips only a hidden course the viewer may not see. A classmate of an enrolled user learns the name of an unlisted course. Core gives a plugin no way to change the node. Four services return the list as `enrolledcourses`, hidden courses included where the profile's user may see them. `core_user_get_course_user_profiles` returns it for any user of the site, enrolled in the course it is asked about or not, to whoever can enter that course and see user details there, which core allows students and guests; `core_enrol_get_enrolled_users` to a classmate; `core_enrol_get_enrolled_users_with_capability` to whoever may view the participants and review roles in the course; and `mod_assign_list_participants` (`ajax => true`) to whoever may view the assignment's grades. (`core_user_get_users_by_field`, `core_user_get_users` and `mod_assign_get_participant` do not: their declared return has no such field, so Moodle drops it. `core_enrol_get_users_courses` leaves out each course the caller cannot enter.) Adding `mycourses` to `hiddenuserfields` (*Site administration > Users > Permissions > User policies*) removes the list, listed courses included, from the page for everyone without `moodle/user:viewhiddendetails` (its owner still sees it; on `user/view.php`, the profile inside a course, that capability is read in the course, where teachers have it) and from the services for everyone without `moodle/course:viewhiddenuserfields` in the course; a theme can override the profile renderer instead, which leaves the services. |
| Global search, three areas: courses (`core_course\search\course`), course custom fields (`core_course\search\customfield`) and course teachers (`core_user\search\course_teacher`) | The first two ask `core_course_category::can_view_course_info()` only, the third only whether the viewer may see the teacher's profile, and every result carries the course's name and link. Courses outside the viewer's own are searched only with *Include all visible courses* (`searchincludeallcourses`) on, or, for the courses they can access without an enrolment, with *Searchable courses* (`searchallavailablecourses`) set to all of them; both are off by default. On a site that unlists courses, leave them off or disable all three areas (*Site administration > Plugins > Search > Search areas*): disabling the course area alone leaves the other two. |
| Courses linked to a competency: the service `tool_lp_list_courses_using_competency`, the "Find courses" link of a learning plan, and core's competency and plan template pages that list the linked courses | `core_competency\api::list_courses_using_competency()` checks that the course is visible and `moodle/competency:coursecompetencyview`, which core gives to every logged-in user. The service is `ajax => true` and returns the name, the summary and the link of every such course. Do not link an unlisted course to a competency people outside it can reach, or let the theme filter the answer with `access::filter_courses()`. |
| Blog entries associated with a course | `blog/locallib.php` reads the course's short name with no check and prints it, with a link, to everybody who may read the entry. Turn off *Enable blog associations* (`useblogassociations`, on by default) on a site that unlists courses. |
| Theme switches: `allowcategorythemes`, `allowcohortthemes`, `allowuserthemes`, `allowcoursethemes`, `allowthemechangeonurl` | Leaving the enforcing theme leaves its listings behind. The category page warns about the first. |

Enforcing at the capability layer instead - writing `CAP_PREVENT` on `moodle/category:viewcourselist`
in the category context - would reach web services, the app and the navigation, and is not done.
`moodle/category:viewcourselist` is granted by archetype to `guest` and `user` only
(`lib/db/access.php`), so managers and teachers would go dark unless re-granted; the per-session
`coursecat` cache (`lib/db/caches.php`, TTL 600 s) is invalidated by course and category change
events, not by role or capability writes; and cohort membership would have to be materialised into
role assignments, which is the cross-request state section 7.2 rules out.

### 7.4 It answers for the current user only

There is no `is_course_discoverable($courseid, $userid)`. See section 2.1.

---

## 8. Testing your integration

### 8.1 PHPUnit

- **Write the state through the gate**, as somebody allowed to make the transition:

  ```php
  $this->setAdminUser();
  \local_unlistedcourses\discoverability::set_state((int) $course->id, \local_unlistedcourses\discoverability::STATE_UNLISTED);
  \local_unlistedcourses\category_discoverability::set_state((int) $category->id, \local_unlistedcourses\category_discoverability::STATE_PUBLIC);
  ```

  or pass the acting user's id as the third argument. A refusal is a `required_capability_exception`;
  a test of a refusal should also show the same call succeeding for somebody who may make it.
- **Switch viewers with `setUser()`**; the memos are keyed by viewer, but call
  `\local_unlistedcourses\access::reset_caches()` whenever you change what an answer depends on in the
  same request: an enrolment, a cohort membership, a role assignment, or a `visible` flag or path
  written straight to a table (the anonymous memos would otherwise answer from before the write).
- **Ask anonymous questions as user 0** (`$this->setUser(0)`) and set `forcelogin` when the test is
  about it; the public predicates do not read the viewer, but your page code will.
- **Measure statements with `$DB->perf_get_reads()`** around the call, and compare a small input with
  a large one spread over many categories, as this plugin's budget tests do.
- **`enrol_apply` is absent from a fresh test site's `enrol_plugins_enabled`**: enable it before
  creating an instance, or `enrol_get_instances($id, true)` filters the instance out and the predicate
  answers "cannot enrol" for an unrelated reason. The same holds for `enrol_conditional`
  (`\core\plugininfo\enrol::enable_plugin('conditional', true)`). Tests that need `enrol_apply`,
  `enrol_autoenrol`, `enrol_coursecompleted` or `enrol_conditional` should skip when the plugin or
  its method is missing.
- **Asynchronous course deletion** (Moodle 5.3): enable `moodlecourse/enablecourseasyncdeletion`,
  call `delete_course($id, false)`, and run the adhoc tasks. Until then the course exists, hidden,
  with its state row; afterwards the row is gone. `tests/course_deletion_test.php` (on the 5.3 line only: 5.2 has no
  asynchronous deletion) runs that real path and is a template for a consumer that keeps rows of its own per course.

### 8.2 Behat

This plugin's context, `tests/behat/behat_local_unlistedcourses.php`, provides one step:

```gherkin
Given the category "CAT1" is "unlisted" for discoverability
```

The category is named by its `idnumber`; the state is `listed`, `unlisted` or `public`; the step
calls `category_discoverability::set_state()` as the site administrator. There is no course step
here; write one in your own context the way theme_dimensions does:

```php
/**
 * Put a course into a discoverability state, as the site administrator.
 *
 * @Given /^the course "(?P<shortname>(?:[^"]|\\")*)" is "(?P<state>listed|unlisted|public)" for discoverability$/
 * @param string $shortname The course shortname.
 * @param string $state One of listed, unlisted, public.
 * @return void
 */
public function the_course_is_for_discoverability(string $shortname, string $state): void {
    global $DB;

    $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
    $states = [
        'listed' => \local_unlistedcourses\discoverability::STATE_DEFAULT,
        'unlisted' => \local_unlistedcourses\discoverability::STATE_UNLISTED,
        'public' => \local_unlistedcourses\discoverability::STATE_PUBLIC,
    ];
    \local_unlistedcourses\discoverability::set_state($courseid, $states[$state], (int) get_admin()->id);
}
```

Core's Behat cohort generator can place a cohort in a category context through its
`contextlevel | reference` columns, which is what the cohort term needs. Keep `forcelogin` on in
scenarios about anonymous pages: the point is that they work with it on. A Behat context file must
not carry a `MOODLE_INTERNAL` guard.

### 8.3 This plugin's own suite

| Test | Holds |
|---|---|
| `tests/access_test.php` | the course rule, the category term, `filter_courses_public()`, `prime_relationships()`, viewer-keyed memos |
| `tests/access_probe_test.php` | the listing probe's statement budget, its verdicts for every viewer kind, the self enrolment copy against enrol_self |
| `tests/next_action_test.php` | the relationship vocabulary, the next action per method, batch parity, `opens`, statement counts |
| `tests/category_access_test.php` | the three terms, AND over the path, the fast path |
| `tests/discoverability_test.php`, `tests/category_discoverability_test.php` | the gates, the public composition and its budget, unknown stored values, `state_sql()` |
| `tests/category_relist_test.php` | the relist check: each retained public course and subcategory asks its capability at its own context, what something else still holds back asks nothing, the prediction read again rather than from the memos and equal to what the transition makes public |
| `tests/local/courseform_test.php` | the hook wiring, through `create_course()` and `update_course()`; an element that names no state counts as absent |
| `tests/local/state_lock_test.php` | the core lock around a state write: taken and released, refused with `statebusy` when another writer holds it, the decision made on the row read under it; the site-wide relist lock; a first insert that meets the backfill's row (busy, or the database's error inside a transaction) |
| `tests/local/delete_move_guard_test.php` | a category deleted with its contents moved publishes nothing: what is demoted, what is left alone, an aborted deletion, a row skipped on a busy lock and its `public_state_kept_after_move` event, a stale memo, a category with no path |
| `tests/local/id_chunks_test.php` | the reads of long id lists in chunks of 20,000, with 70,000 ids and real rows in the first and last chunk |
| `tests/local/form/categorystate_test.php` | the markup of the category discoverability form, each assertion scoped to its element, the freeze for a viewer the relist check refuses |
| `tests/output/category_preview_test.php` | the "who sees this category" preview on the editing page, and what listing it again would make public |
| `tests/reportbuilder/datasource/courses_test.php` | the courses data source, its public effect column held to `discoverability::are_public()` |
| `tests/reportbuilder/datasource/categories_test.php` | the categories data source, its public effect column held to `category_discoverability::is_public()` |
| `tests/backup_restore_test.php` | backup of every course, the restore gate, the restore default, restore into an existing course, restore over the site home |
| `tests/course_deletion_test.php` | the `course_deleted` observer on the asynchronous path (5.3 line only) |
| `tests/privacy/provider_test.php` | the privacy provider |
| `tests/behat/*.feature` | the course form control and the category page |

`mutations/*.conf` lists the guards of the production code, each with the test that must redden
when the guard is removed.
