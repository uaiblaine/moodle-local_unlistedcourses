# Review context for local_unlistedcourses

`local_unlistedcourses` ("Course discoverability") owns one decision per course and per course
category: who may learn that it exists. There are three states: listed (the default, no row),
unlisted (named only to people entitled to it) and public (the page may be served to visitors
who are not logged in, on a site that keeps `forcelogin` on). It is an API plus the places that
write the state; **it renders nothing**: listings, the enrolment page and any public landing
page belong to a theme, which calls the predicates. `main` is the Moodle 5.3 line
(`MOODLE_503_STABLE`); `MOODLE_502_STABLE` carries the same code for Moodle 5.2. Maturity stable.
Two tables: `local_unlistedcourses_state` and `local_unlistedcourses_catstate`, a row only
for a non-default state, each recording `usermodified`.

## Who is trusted

- Site administrators are fully trusted.
- Three capabilities, all manager-only by default and declared without `clonepermissionsfrom`,
  so no upgrade back-fills them from an existing one. `local/unlistedcourses:publish` (course
  context, `RISK_SPAM | RISK_PERSONAL`) enters or leaves the public state of a course.
  `local/unlistedcourses:managecategorystate` (category context, no risk bitmask) sets any
  category state; it exists so a site can delegate "hide this programme from listings" without
  `moodle/category:manage`. `local/unlistedcourses:publishcategory` (category context,
  `RISK_SPAM`) enters or leaves the public state of a category.
- The delegation stops where listing would publish. A course or subcategory whose own state is
  public is held back, row intact, while an unlisted category is above it. Every transition out of
  unlisted (to listed or public) runs the relist check in `category_discoverability::set_state()`:
  `relist_activations()` predicts, by the same composition as `are_public()` and read again under
  the locks, the stored rows below that would become effectively public, and
  `require_relist_allowed()` asks `publish` at each such course's context and `publishcategory` at
  each such category's context. A transition that makes nothing public asks only the manage
  capability. Every category transition to a state other than unlisted runs under one site-wide
  lock taken before the row lock, so two relists of nested categories cannot both predict that the
  other still holds a course back. The form's freeze and the preview's counts mirror the check (UX).
- Setting a course to or from unlisted needs no capability of its own in `set_state()`: restore
  carries it the way core carries `visible`. The course form's hook (`courseform::save()`) ignores
  the element from a user who does not hold, or will not receive as creator,
  `moodle/course:visibility`, so a caller handing its own input to `create_course()` or
  `update_course()` cannot list or unlist for a user the form refuses.
- The viewer is untrusted. A viewer may discover an unlisted course only through a relationship
  with it (enrolled, also from a later date; application pending on an enabled `enrol_apply`
  instance, which reads a suspended approved learner of that plugin as pending too, as its own queue
  does; staff; able to enrol right now; or due to be enrolled on completing another course) and an unlisted
  category only through a cohort at that category, a role there or above, or
  `moodle/category:viewhiddencategories`.
- Anonymous visitors are untrusted and only ever meet `is_public()` / `are_public()` and
  `access::filter_courses_public()`, which read no viewer.

## Surfaces

- **No web service of its own** (no `db/services.php`), no scheduled task and no file
  serving. One adhoc task, `task\apply_default_state`, queued only from `applydefault.php`
  (`admin_externalpage_setup()` with `moodle/site:config`, then a POST with `require_sesskey()`):
  it gives the creation default to courses with no state row created before the default took
  effect, inserting the rows directly because listed to unlisted is a transition `set_state()`
  deliberately does not gate; it never overwrites a row and never touches the site course. Two admin settings, `defaultstate` and `restoredefaultstate`:
  the state a course created without the form's element, or restored as a new course from a
  backup without one, receives. Each is listed or unlisted, never public, and is applied
  through `set_state()`.
- One page script, `category.php`: `require_login()`, then `core_course_category::get($id,
  MUST_EXIST)`, then `category_access::require_discoverable()` (core's `unknowncategory` for an
  unlisted category the viewer may not discover, unless they hold `managecategorystate`), then
  `require_capability(managecategorystate)`; its form saves through
  `category_discoverability::set_state()`. A settings-navigation node leads to it for holders
  of the capability. One template, `category_preview.mustache`.
- A second page script, `program.php?courseid=N`, read-only (GET, no write, no session key):
  `require_login(null, false)` (a visitor is sent to the login page, never logged in as the guest
  account), the guest account redirected home, then `local\program_page::outcome()` decides from
  the viewer's own program entries (`access::get_program_courses()`): none redirects to
  `/course/view.php?id=N` without reading the course (a missing, an unlisted and an unrelated id
  answer alike), one to `tool_muprog`'s own `/admin/tool/muprog/my/program.php?id=P`, several are
  listed through `program_list.mustache` (names through `format_string(..., ['escape' => false])`
  in the program's context into a double stash). The course is never read or named there.
- `access::get_program_courses()` reads `tool_muprog`'s allocation, program and item tables and the
  viewer's `user_enrolments` (at most two statements per viewer and request); neither
  `tool_muprog` nor `enrol_muprog` is a dependency, and none of their classes is named. It answers
  `[]` for a visitor and the guest account, and while `enrol_muprog` is disabled or the tables are
  absent. A course the viewer is locked in by a live program of their own is a course relationship,
  asked only when their enrolment state there is `suspended` and they hold a row on an
  `enrol_muprog` instance of the course.
- Hooks: `after_form_definition` and `after_form_submission` (the course form's
  "Discoverability" select, also reached by the course web service and `tool_uploadcourse`
  because core dispatches the hook from `create_course()` and `update_course()`). One observer,
  `\core\event\course_deleted`, drops the course's row: on 5.3 a course may be deleted
  asynchronously, and the event fires when the deletion really happens, at cron time, where a
  request-time hook would run once too early. A second observer, `\core\event\course_category_deleted`,
  drops a category's row and, after a deletion with its contents moved, takes back to listed the
  public rows the move made effective (`local\delete_move_guard`); `lib.php`'s
  `pre_course_category_delete_move` callback only records them. Three events:
  `course_state_updated` and `category_state_updated` (writes), and
  `public_state_kept_after_move` (a read with no object, in the context of a course or category
  the deletion guard skipped because its lock was busy, `other`: `deletedcategoryid`, `kind`).
- Course backup carries the state for every course; restore writes it through `set_state()`
  with the restoring user, and skips the element for the site course, which has no state.
  Categories have no backup in core, so none here.
- Privacy provider: full (metadata, request, userlist). A deletion request detaches the user
  from `usermodified` and keeps the row, because deleting it would un-hide or un-publish
  something as a side effect of a person leaving.

## Facts that look like findings but are by design

- **The publish capability is checked in `discoverability::set_state()` and nowhere else.**
  The form is one of four writers; a check in the form would be routed around by the others.
  A call that changes nothing needs no capability, which lets the form re-submit a frozen
  "public" value for an editor who may not publish. The same holds for the category class,
  where the manage capability is also checked on every real transition, and the relist check on
  every transition out of unlisted.
- **Restore never clamps; it calls `set_state()` with the task's user.** A restorer who may not
  publish is refused inside the gate, the refusal is logged, and the target keeps its state.
- **A foreign backup's public state follows the restorer's `publish`.** A restorer who holds it
  keeps the backup's public state, from another site too. Core's same-site mark
  (`backup_is_samesite()`) is not used to refuse it: it is the hash of the site identifier, carried
  by every backup the site exports (`wwwroot` as fallback), so it tells an accident from nothing and
  would refuse a staging-to-production restore.
- **Moves and un-hiding are not observed.** A public row held back by an unlisted or hidden
  category, or by its own `visible = 0`, comes into effect when a move (outside a deletion) takes it
  under a path that serves it, or when the course or a category above it is shown; neither asks
  `publish`, and the plugin fires nothing. `publish` is asked at the course's current category, so a
  form save that sets Public and changes the category in one go ends where publishing then moving
  would. Documented in the README and the developer guide; only the relist and the deletion with a
  move are guarded.
- **A busy lock is not a retry.** A state write that waits five seconds for another writer throws
  `state_busy_exception` and writes nothing; the deletion guard skips such a row and logs
  `public_state_kept_after_move`, and the restore logs `restore_statebusy` and completes. The
  deletion guard settles under the site-wide relist lock, so a relist of a category above is read
  before or after it; when that lock is busy it demotes what is public now and logs each recorded
  row still held back. Inside the delegated transaction of `core_course_delete_categories` the locks
  are released before the commit, so a relist then still reads the tree before the move: a
  documented residual, not a finding. A first course insert that meets the row the default backfill
  inserted meanwhile (the backfill takes no lock, by design, and relies on the unique key) is
  refused as busy when that row is there, and rethrown as the database's error otherwise or inside
  an open transaction.
- **`unpublish_after_move()` on both state classes asks no capability.** It only takes a public
  row to listed, re-reads under the lock, and is called from `delete_move_guard` alone (its
  docblock says so in prose; an `@internal` tag would trip moodle-cs).
- **Unlisting is a listing rule, not a permission.** An unlisted course stays `visible` and
  works through a direct link; course web services, the mobile app, navigation blocks and the
  report builder name courses by their own routes. Do not read that as a leak in this plugin.
- **`is_public()` reproduces core's visibility answer instead of calling it**, because core's
  ends in a capability check that denies user id 0 under `forcelogin`. It is non-throwing and
  fails closed for a missing course or ancestor, and the viewer is not in its memo key.
- **The category term lives only in `access::filter_courses()`.** Moving it into
  `is_course_discoverable()` would turn a listing rule into an enrolment block, because the
  theme ghosts the enrolment and course info pages off that method.
- **`access` answers for the current user only and caches only within the request**, because
  bulk cohort writes fire no event a cache could be invalidated by.
- **The category page shows cohort names only with `moodle/cohort:view`**, while its counts
  are computed over every cohort at the category and deliberately not gated on it, so that
  "is anybody left" does not depend on who is reading.
- **`$PAGE->set_category_by_id()` checks nothing**, so the `get()` and the
  `require_discoverable()` ahead of it in `category.php` are the visibility gate. Reordering
  them is a finding.
- A public course or category is inert until a theme serves it; the plugin only says "may".

## De-emphasise

- `docs/**`, `mutations/**`, `lang/**` and `tests/**` carry no production behaviour.
- Wording and layout of `category_preview.mustache`, unless it shows names or counts to a
  reader who may not see them.
