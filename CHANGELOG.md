# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

Version `2026100521`: what the backport to Moodle 5.2 found that this line lacked. Texts, documentation and tests only;
no change of behaviour and no database changes.

### Changed

- The help texts of the course's and the category's discoverability, the preview's warning about a category nobody
  would see, and the registry listing say that unlisting acts only where the site's theme or a plugin asks for it:
  under a theme that does not, such as Boost, Moodle's own course index and search keep naming the course or category.
- The developer guide and the README name more places where core still names an unlisted course, each one read in the
  code of Moodle 5.3: the user, enrolment and assignment web services that return a user's courses, course badges and
  the badges earned by completing courses, a course that another one requires for its completion, and the course list
  block on a site with one top category. They also say which two web services do not, and that hiding *My courses*
  still leaves the list to whoever may see hidden user details.
- They say that `access::get_next_actions()` costs at most four statements plus what `enrol_conditional` and
  `enrol_apply` read.

### Added

- Tests: the batch hands `enrol_apply` the whole instance row; a listing pays nothing for an enrolment window that has
  not opened, measured with a paid method, since the earlier measure passed with its guard removed; the category page
  checks before it names the category and the menu entry is added after its check; and the scan of string helpers in
  templates reads the spelling with spaces inside the tag.

Version `2026100520`. No database changes.

### Fixed

- `access::get_next_actions()` no longer answers that a course is open, nor dates its opening, through an
  `enrol_apply` method that refuses the viewer because they applied to the same course through a method whose
  role decides applications. Where the viewer holds an application in the course, the batch asks the
  plugin itself, as `get_next_action()` does; other courses cost no statement more.

### Changed

- The help texts of the course's and the category's discoverability say when to use each state, with an example.
- The developer guide and the README name the other places where core still names an unlisted course to anybody
  logged in: the global search's course custom field and course teacher areas (disabling the course area alone
  leaves both), the courses linked to a competency, and blog entries associated with a course.

### Added

- Two tests that read the tree: every page, form and task of the plugin has its login and permission check stated and
  found in the code, and every core search area is either documented as naming an unlisted course or known to ask
  for access to the course.

Version `2026100519`: cohort and program names are plain text on a site that has switched off "Remove HTML tags
from all activity names" (`formatstringstriptags`), where `format_string()` returns HTML even with escaping off and
"R&D" was drawn as "R&amp;D". They are formatted by the new `local\plaintext` helper, held by a test that scans the
plugin. Nothing changes with the setting on. No database changes.

Version `2026100518`: the figures the category preview states (members of a cohort, cohorts not shown, role
holders, people who still see the category, and the courses and categories a relist would make public) are built
by the preview's export and printed escaped once, not handed to the `{{#str}}` helper (D200, K41). No visible
change; a new test scans every template for a string helper that takes a variable, and another renders each
sentence. No database changes.

Version `2026100517`: courses a learner waits for in a program (`enrol_muprog`). No database changes.

### Added

- On a site with `tool_muprog` and `enrol_muprog`, a course a learner is allocated to in a live
  program and that is still locked for them (waiting for the previous step, or for the program to
  start) stays discoverable to them while unlisted, and is let through by an unlisted category.
  It stops being so when their allocation is archived or ends, the program is archived or is a
  draft, the course leaves the program, their program enrolment in the course carries a passed end
  date (`tool_muprog` sets none and its sync never rewrites one), or `enrol_muprog` is disabled.
  Another enrolment of theirs
  in the course that is active, starts later or awaits a decision wins over the program.
- `access::get_program_courses()`: the current user's program courses, whether each is locked, and
  per program whether it is locked and when it opens; at most two statements per request. A
  program's `name` is the stored full name: whoever prints it formats and escapes it.
- `program.php?courseid=N` and `access::program_page_url()`: sends a logged-in user to the course
  page, to their one program, or to a list of their programs for that course. It never reads the
  course.

Version `2026100516`: the fixes of the 2026-12-04 external audit and of its re-audit of 2026-12-05.
No database changes.

### Security

- Deleting a category with its contents moved now settles under the site-wide lock that taking a
  category out of the unlisted state takes. A category above being listed again at the same moment
  could predict that the deleted category still held a public course back, while the deletion read
  the category above as still unlisted: each left the course alone, and it became public with
  nobody asked to publish it. When that lock is busy, the deletion takes back what is public now and
  logs each public row the move left held back.
- An `enrol_apply` application or waiting-list row on a disabled instance no longer names an
  unlisted course to its holder, nor keeps a teacher whose only enrolment it is staff of the
  course: a disabled method ties nobody to the course, as in Moodle's own `is_enrolled()`. The
  README says how to take an unlisted course away from a learner of an `enrol_apply` instance,
  since suspending one puts them back in that plugin's queue.
- Restoring a backup without the plugin's element into a new course no longer fails the whole
  restore when the course's state is busy while the restore default is written: the restore
  completes and logs it, as it already did for a state carried by the backup.
- "Apply the default to existing courses" queues one task when two administrators confirm at once,
  refuses a cutoff at or before the epoch, and a task whose administrator was deleted before the
  cron ran records the rows as written by nobody. The backfill refuses a chunk size below one.
- A call that changes no state, reading a state another request wrote, resets this request's
  answers composed from the old one. The listing probe ignores empty entries of the enabled
  enrolment methods setting and compares plugin names strictly, and an `enrol_conditional` answer
  that is neither empty nor a condition result refuses the route instead of failing the listing.
- That reset now also follows a category that this request only knew from the list of unlisted or
  public categories: a listing that had read the list before another request listed or unlisted
  the category kept answering from the old list after a call that changed nothing.
- The backfill task records the rows as written by nobody when the administrator it names is no
  user at all, not only when they were deleted.

### Changed

- Release zips and GitHub downloads now carry `lang/pt_br`, with every other language in the
  repository: many sites install straight from GitHub. The package for the Moodle plugins
  directory stays English-only and is built apart.

Version `2026100514`: a teacher whose own enrolment has lapsed is no longer staff of the course. No
database changes.

Version `2026100513`: the fixes of the 2026-11-25 external audit, with a new event (the bump makes
core register it). No database changes.

### Security

- A teacher whose own enrolment in a course is suspended, has ended, or is on a disabled enrolment
  method, and who holds no role above the course, is no longer named the course when it is unlisted, nor a course of an unlisted
  category, in listings. Moodle keeps the role an enrolment gave after the enrolment is suspended
  or ends, and "staff of the course" (`moodle/course:viewhiddencourses`) read that role, so such a
  teacher kept the course while a student in the same state lost it. They are now judged like that
  student: an enrolment method that would still take them, or another enrolment of theirs that is
  active, starts later or awaits a decision, still names it to them. A role in the course with no
  enrolment at all, the capability held at a category or the whole site, and `moodle/course:view`
  (managers) keep counting as staff whatever the person's enrolments say.
  **Behaviour change to announce:** a teacher whose own enrolment is suspended, has ended, or is on
  a disabled enrolment method, and who holds no role above the course, stops seeing the unlisted
  course in listings; reactivating the enrolment (or its method) or a category or system role
  restores it. A listing now reads the enrolments of a
  teacher by a role in the course in its one bulk read (one statement more for such a teacher, none
  per course); a manager or a teacher of the category still costs none.

- Taking a category out of the unlisted state (listing it again, or making it public) needs the
  right to publish what that makes public. A course or subcategory whose own state is public stays
  public while an unlisted category above it holds it back, and listing that category again served
  it to visitors at once, though `local/unlistedcourses:managecategorystate` alone allowed it.
  Now each public course and subcategory the change would bring into effect needs
  `local/unlistedcourses:publish` (course) or `local/unlistedcourses:publishcategory` (category)
  at its own context; one that something else still holds back (hidden, under a hidden category,
  under another unlisted category, unlisted itself) asks nothing, and a change that makes nothing
  public is unchanged, so the delegated capability still lists and unlists such a category alone.
  The category page counts the public courses and subcategories listing would make public and,
  for somebody who may not publish all of them, shows the control frozen and says that somebody
  who may has to do it. Such changes are made one at a time across the site, so two people listing
  nested categories at the same moment cannot each count on the other one still holding a course
  back.
- A category deletion with its contents moved that skips a public course or category, because
  somebody else was changing its state for the whole five-second wait, now writes "Public
  discoverability state kept after a category deletion" to the site log (context: the course or
  category that kept its state), whatever the site's debugging level; it was reported only to the
  debugging output. The guard also forgets the public answers memoised earlier in the same
  request before it records, so a deletion of several categories in one call demotes every row it
  should.
- Restoring the site home's backup over the site home with "Overwrite course configuration" no
  longer fails: the site home has no discoverability state, and the restore now skips the element
  for it.
- The course form's hook treats a discoverability value that names no state (empty, not a whole
  number, or a number that is not one of the three states) as absent: a new course gets the
  default for new courses, and an update keeps the course's state. An empty value from a caller of
  `create_course()` or `update_course()` was read as listed, and an unknown number failed after the
  course was created. A number with surrounding spaces still counts, as on restore.
- A first change of a course's state that meets the row the task applying the default inserted a
  moment before (that task takes no lock, on purpose) is refused as busy, with the usual message
  asking to try again, instead of ending on a database error over the unique key; inside a
  caller's database transaction the original error goes back to that caller.

### Documentation

- The README and the developer guide list everything that brings a held-back public state into
  effect: listing the unlisted category again (now gated), a deletion with its contents moved
  (taken back to listed), a plain move and showing a hidden course or category (neither observed,
  and neither asks the publish capability). Publishing is decided at the course's current category,
  so somebody who may publish there and move the course elsewhere can do both in one save. Both say
  why a restorer who may publish keeps a public state from another site's backup: core's "same
  site" mark travels in every backup the site exports, so it tells no accident apart and would
  refuse a staging-to-production restore.

### Added

- `enrol_conditional` is a route in. An unlisted course whose self-service method is an
  `enrol_conditional` instance is now discoverable to a viewer that instance would enrol, and
  `get_next_action()` and `get_next_actions()` answer `open` with a route of kind `conditional`
  (the plugin name; unrelated to the `conditional` next action of `enrol_coursecompleted`). The
  rule copies the plugin's own self enrolment checks - window, new enrolments, the viewer's own
  row, places, the `enrol/conditional:enrolself` capability - and has the plugin evaluate the
  condition tree; a tree the engine cannot judge refuses. The per-course answer, the listing
  probe and the batch ask the same rule, so the batch answers exactly what the per-course form
  answers for this method; its first statement now reads whole instance rows, and it pays
  whatever the conditions of each such instance read. `opens` dates such an instance only when
  the viewer meets its conditions now; a date condition inside the tree gives no date. Optional:
  nothing changes on a site without `enrol_conditional` or with a build that lacks
  `evaluate_conditions()`.

## v5.3-r5 (2026100512) - 2026-11-15

Report builder data sources for the discoverability states, a deletion with its contents moved
that publishes nothing, a core lock around state writes, id lists read in chunks, and a button on
the settings page. No database changes.

Versions `2026100511` and `2026100512`: report builder data sources and the settings page's apply
button; no database changes.

### Added

- Two data sources for custom reports, "Courses and their discoverability" and "Course
  categories and their discoverability". Each lists every course (the site home aside) or every
  category with its state, the effect of a public state (in effect, or held back by a hidden
  course or category, an unlisted category above it or a hidden category above it), the user who
  last changed the state and when; the course one also carries the state of the course's
  category. The effect is the answer of `is_public()`, computed in SQL so a report can filter
  and sort by it, which gives managers a way to follow public states that a category above holds
  back. The data sources list what core's Courses data source lists, to the report's audience,
  and add no capability.

Versions `2026100509` and `2026100510`: the fixes of the 2026-11-13 audit (`db/events.php` gains
an observer) and the notes the 2026-11-04 security review left open (`lib.php` drops the
`pre_course_category_delete` callback, and `pre_course_category_delete_move` now only records);
no database changes.

### Security

- Deleting a category with its contents moved publishes nothing. A course or category whose own
  state is public but which an unlisted or hidden category above it held back was served to
  visitors as soon as the move put it under a path that serves it, though nobody who may publish
  decided that. The plugin now records, before core moves the contents and without writing, which
  public states below the category are held back, and once the category is deleted takes back to
  listed each of them the move made effective, logging the usual state-changed event under the
  deleting user. States that were effective before, and those the move leaves held back, are
  untouched; a deletion core aborts changes nothing. A row whose lock another writer still holds
  after the five-second wait is skipped, stays public, and the skip is reported through
  `debugging()`. Any other move is still not observed.
- `category.php?id=0` (and any id below 1) is refused as an unknown category before anything is
  read. Core hands id 0 over as the top level, and the page then ended on a database error over
  the missing category context instead of its own refusal; `category_access::require_discoverable()`
  refuses such an id the same way.
- The alias check of `discoverability::state_sql()` anchors the end with `\z`: `$` also matched
  before a final newline, so an alias ending in one passed the identifier test.
- A list of course or category ids longer than a database driver takes (PostgreSQL refuses more
  than 65,535 bind parameters in one statement) is read in chunks of 20,000 ids
  (`local\id_chunks`) by `get_states()`, `are_public()`, `filter_courses()`,
  `filter_courses_public()`, `filter_categories()`, `are_categories_discoverable()` and
  `get_next_actions()`, where it failed, and by the cohort lookup over the site's unlisted
  categories inside `category_access`. A list up to that size costs exactly the statements it
  cost before.

### Fixed

- A category's discoverability state is dropped when core fires `course_category_deleted`, after
  the category is gone, instead of from the `pre_course_category_delete` and
  `pre_course_category_delete_move` callbacks, which core runs before the deletion can still fail.
  A deletion core aborted (for instance on a course with a backup pending) left the surviving
  categories without their state, so an unlisted category listed itself and its courses again.
- The category discoverability page writes nothing when the submitted state is not one of the
  choices the form offers now (the category was changed by somebody else since the page was
  shown), and says so. The missing value was read as listed, so a stale form un-hid a category
  nobody chose to un-hide.
- `discoverability::set_state()` and `category_discoverability::set_state()` read, decide and
  write a real change under a core lock per course or category, so two people saving the same one
  at once no longer meet a database error on the unique key, and the capability decision is made
  on the row that is then written. A call that changes nothing takes no lock. A writer still
  waiting after five seconds is refused with a message (`statebusy`) and writes nothing; a restore
  that meets it keeps the course's state, logs a warning (`restore_statebusy`) and completes.
- An `enrol_coursecompleted` instance whose prerequisite is the site home promises the course to
  nobody: the per-course next action answered "conditional" for every logged-in user, where the
  batch answered nothing.

### Changed

- On the settings page, "Apply the default to existing courses" is a button to the confirmation
  page, under two short paragraphs that say what the default does not reach and what the next page
  shows, with a note to save first; it was a link inside a paragraph. The rows of the page are
  padded and separated by a hairline (a new `styles.css`, scoped to the page's body id).
- The help of the category discoverability control says that a public course held back by the
  category is taken back to listed, not made public again, when the category is deleted with its
  contents moved.
- The README ("Moving a course or a category publishes what was held back") and the help of the
  category discoverability control say plainly that a plain move is not observed: a public state
  held back by an unlisted or hidden category applies again once the course or category is moved
  to a path that serves it.
- The category discoverability page counts who still sees the category in the database: the
  people holding a role on the path and the people the category stays visible to are each one
  `COUNT(DISTINCT)` statement, the second one testing each unlisted category above in SQL, where the
  page loaded every member of every cohort and every role holder into memory and paid two
  statements more per unlisted ancestor. The figures it shows are unchanged.
- `tests/marketplace_readiness_test.php` is the fleet template again, which adds the check of the
  licence block of every shipped Mustache template.
- The README and the developer guide name core's user profile page and the global search's course
  area among the surfaces that still name an unlisted course, say that the contents of a category
  deleted with its contents moved follow their new parent, state that a restorer who may publish
  keeps a backup's public state (and how a theme can tell a course's managers that it is public),
  and qualify the category predicate's statement budget for single calls.

## v5.3-r4 (2026100508) - 2026-11-05

Version `2026100508`: three security fixes from a review, and a way to give the default to the
courses that predate it. No database changes.

### Security

- A course creator who would hold `local/unlistedcourses:publish` only through the role given to
  new course creators (`creatornewroleid`) is no longer offered *Public* when creating a course.
  The state is written before core gives the creator that role, so the offered choice was refused
  after the course had been inserted, leaving it listed whatever the creation default and its
  creator unenrolled. A *Public* value on a new course from anybody who may not publish yet now
  gives the course the creation default instead of failing.
- `access::prime_relationships()` ignores a visitor and the guest account, as every other entry
  point of `access` does: a caller that primed the guest's enrolments could otherwise name
  unlisted courses to the guest account.
- A backup whose state element is empty or not a number is skipped like an unknown value, so a
  new course gets the restore default; before, the value was read as listed.

### Added

- *Apply the default to existing courses*, linked from the plugin's settings page: gives the
  default for new courses (`local_unlistedcourses/defaultstate`) to every course created before
  the default took its current value that has no discoverability state of its own, so a site that
  has just installed the plugin, or just chosen unlisted as the default, can bring its existing
  courses into line. Site administrators only, after a confirmation that says how many courses it
  will change; the page queues an adhoc task and writes nothing itself. The task writes in chunks,
  never overwrites a stored state, never touches the site home, fires `course_state_updated` for
  each course it changes, and changes nothing when run again. Privacy is unaffected: the rows it
  writes are the existing table's, with the administrator in `usermodified`.

## v5.3-r3 (2026100507) - 2026-10-30

Version `2026100507`: two security fixes from an external audit and a listing probe that reads in
bulk. No database changes.

### Security

- The category discoverability page answers an unlisted category the viewer may not discover with
  core's "unknown category", the answer for an id that does not exist. It answered "no permission",
  so a logged-in user could tell which category ids were unlisted.
- The course form's hook ignores the discoverability element from a user who does not hold, or will
  not receive as the course's creator, `moodle/course:visibility`, as the form itself does. A plugin
  that copied its own input into `create_course()` or `update_course()` could otherwise list or
  unlist a course for such a user. Core's own callers never carry the element.

### Changed

- `dist/`, where release zips are built, is ignored by git.
- A listing's discoverability probe reads in bulk. `access::filter_courses()` and
  `are_courses_discoverable()` read, for every unlisted or category-withheld course at once, the
  contexts with the enabled enrol instances, the viewer's enrolment rows, their cohorts and the
  counts on capped self enrolment instances: at most four statements for any number of courses,
  where the per-course probe paid about four per course. Measured on a 5,000-course catalogue's
  root: 141 statements to 35 for a student, 95 to 37 for a manager. No verdict changed; the rule
  still decides each course in the same order and by the same terms.
- Staff of a course are recognised before any enrolment read, so a manager's probe costs one
  statement. `is_enrolled()` is asked only when core's own enrolment memo holds the course, the
  one answer it can add to the enrolment state.
- Self enrolment is judged by a check-for-check copy of `enrol_self`'s `can_self_enrol()` over
  the facts read in bulk; a parity test over every check and a fingerprint of the two core
  methods hold the copy to core.
- The plugins directory readiness test splits a stylesheet's selector lists only at top-level
  commas, so a comma inside `:not()`, `:is()`, `:where()` or `:has()` no longer reads as an
  unscoped selector.

## v5.3-r2 (2026100506) - 2026-10-22

Version `2026100506`: the plugins directory's submission guidelines, applied after a directory
review of a sibling plugin found four defects no CI gate read. No code path of the plugin changed.

### Added

- A `LICENSE` file beside `COPYING.txt`, both the GPL v3 text: the plugins directory requires a
  licence file in the package, and the MAH completeness check still requires `COPYING.txt`.
- `tests/marketplace_readiness_test.php`, the fleet's file-reading test of the directory
  requirements: both licence files ship, only English strings ship, language files are data
  only, the README names every table, capability and dependency, settings are stored as
  `local_unlistedcourses/<name>`, every source file carries the boilerplate, and core rows
  stamped with the component are covered by the privacy provider (the plugin stamps none).

### Changed

- `lang/pt_br` is left out of the release package (`export-ignore`). It stays in this repository
  in step with `lang/en` and reaches sites through AMOS, as the directory accepts only English
  strings in a package.

### Documentation

- The README names both tables and gains *Settings*, *Capabilities*, *Data stored* and
  *Translations* sections: what each table keeps, how long, what removes it, and what a data
  request exports and a deletion does. It no longer claims a Brazilian Portuguese language pack in
  the package.

## v5.3-r1 (2026100505) - 2026-10-15

Version `2026100505`, `MATURITY_STABLE`: the Moodle 5.3 branch (`MOODLE_503_STABLE`), numbered in
the 5.3 namespace (`20261005XX`, the core version 5.3.0 shipped with). It is the 5.2 code with its
own `version.php`, the single CI job against core `MOODLE_503_STABLE` and the README compatibility
line. The asynchronous-deletion gap that kept it alpha is closed by the course-deletion change
below, and a test that runs the real asynchronous path pins it. The opening-date entry below is
`2026100505`, the two default-discoverability settings `2026100504`; the relationship, allow-list
and next-action entries are `2026100503`, the enrolment fixes and the new routes `2026100502`, and
the rest was `2026100501`. From this release `main` is the 5.3 line and equals
`MOODLE_503_STABLE`; the 5.2 line continues on `MOODLE_502_STABLE` with the same code.

### Documentation

- **A developer guide, and no site of origin.** `docs/developer-guide.md` replaces the
  implementation brief under `docs/discoverability/`: the state model, every predicate and its
  contract, the relationship and next-action vocabulary, the category path rule, how a theme wires
  listings, the enrolment page and an anonymous landing page, and what each first consumer
  (`theme_dimensions`, `block_compass`, `local_dimensions`) calls. The README, the code comments
  and the review context name no site or theme of origin; `theme_dimensions` is the reference
  theme. No code path changed, so the version number did not either.

### Added

- **The next action dates the opening of a window: `opens`.** `get_next_action()` and
  `get_next_actions()` gain a key `opens`, a timestamp or null: when the summary is `blocked`, the
  earliest enrolment start date still ahead among the instances whose only refusal is that their
  window has not opened yet - each asked again, by the same rule, as if its window were open, and
  counted when it then offers a route (`self`, `apply`, `fee`, `paypal`, `autoenrol`). A closed
  window, a window that ends before it starts, an instance that would still refuse (full, cohort,
  own row, new enrolments off, the self enrolment capability) and `enrol_coursecompleted` give no
  date. Every other key keeps its meaning. The batch stays within its statements: the first one
  now carries the course contexts and the autoenrol rule, so it checks the self enrolment
  capability before it dates an instance and never dates one behind an autoenrol rule; it may give
  no date where the per-course form gives one, never the reverse. Learning-plan cards print it
  ("Enrolment opens on ..."); consumers read it here and never work it out themselves.
- **Default discoverability for new courses** (`local_unlistedcourses/defaultstate`, listed or
  unlisted, default listed). A course created without the Discoverability field - through
  `core_course_create_courses`, `tool_uploadcourse`, an approved course request or `create_course()`
  from code - receives it, and the course form starts at it for a new course. A value chosen on
  the form always wins, and an update never applies it: `create_course()` dispatches the same
  `after_form_submission` hook as `update_course()`, and the hook's `isnewcourse` flag tells them
  apart. Public is not a choice, because a creator without `local/unlistedcourses:publish` would be
  refused.
- **Discoverability of a restored course whose backup has none**
  (`local_unlistedcourses/restoredefaultstate`, listed or unlisted, default listed). Applied only
  when a backup without this plugin's element - one taken on a site without the plugin - is
  restored as a new course, from the restore plugin's `after_execute_course()`. A backup whose
  value is applied keeps it (an unknown value, or a public one refused to the restorer, gets the
  default, which is never public), and a restore into an existing course never receives it.
- A settings page for the plugin, under *Site administration > Plugins > Local plugins*.

- **Three more relationships: waitlisted, suspended and expired.** `access::classify_enrolment()`
  now tells an `enrol_apply` waiting-list row (status 2) that has not ended (`waitlisted`) from a
  fresh application (`pending`), a suspended row that has not ended (`suspended`), and a row whose
  end date has passed, whatever its status (`expired`), from no relationship at all. A row on a
  disabled instance, and one that ends before it starts, are still `none`; an application or a
  waiting-list row awaiting a decision is still judged by `enrol_apply`'s queue, whatever the
  instance says. `get_enrolment_state()` ranks them enrolled, scheduled, pending, waitlisted,
  suspended, expired, none, with the winning row's start and end dates (of two expired rows, the
  later end), so a surface can say when an enrolment starts or ended. A waiting-list row whose end
  date has passed is `expired`.
- **`access::get_next_action($courseid)`: what the current user may do now to join a course**,
  whatever their relationship with it: `open` with its routes (`self`, `apply`, `fee`, `paypal`,
  `autoenrol`), `guest` (`free`, or behind a `key`), `conditional` (an `enrol_coursecompleted`
  instance, for a viewer actively enrolled in its prerequisite), `blocked` with the most useful
  reason (`window`, `full`, `cohort`, `own_row`, `off`), or `none`. Each method is asked its own
  question, as `can_enrol()` did; public constants name every value. A visitor, the guest account
  and the site course are offered nothing. With `get_enrolment_state()`, `get_next_actions()` and
  `classify_enrolment()` it is the supported API other plugins read enrolment state through.
- **`access::get_next_actions($courseids)`: the same answer for a page of courses in at most four
  statements**, whatever the page holds, ported from the theme's listing classifier. It drops the
  two checks SQL cannot read, the self enrolment capability and `enrol_autoenrol`'s rule, so it may
  answer open where the per-course form answers blocked, never the reverse; it is never used to
  decide whether a course may be named.

### Changed

- **The relationships that keep an unlisted course discoverable are an explicit list**: enrolled,
  scheduled, pending and waitlisted. The rule used to be "anything but none", which would have
  opened unlisted courses to every suspended or expired viewer the moment those types existed. No
  listing changes: a waiting-list row was pending before, and suspended and expired rows were none.
- `can_enrol()` is now "the next action is open, guest or conditional", with the per-method rules
  unchanged. It does not work out why a method refuses, so a listing pays nothing for that.
- The help of the course and category discoverability settings names the waiting list, and says
  that a suspended or ended enrolment does not count.

### Fixed

- **An application whose end date has passed is no longer pending.** A row of an `enrol_apply`
  instance that is not active now counts as an application awaiting a decision only while its end
  date is unset or still ahead, which is `enrol_apply`'s own queue rule. An approved enrolment
  that the expiry sweep suspended after its end date read like a fresh application: it kept an
  unlisted course discoverable and the theme's course card said it was under review. It now
  keeps nothing (it is `expired`, see above). A row on the waiting list still keeps the course.
- **An `enrol_apply` instance on which the viewer already holds a row is no longer a way in.**
  `enrol_apply` takes no second application on that instance, so a learner whose approved
  enrolment had ended kept an unlisted course discoverable through an application they could not
  make.
- The help of the course and category discoverability settings names an enrolment that starts
  later as one of the relationships that keep an unlisted course visible.

### Changed

- **More enrolment methods are a way into an unlisted course.** Besides self enrolment and
  `enrol_apply`, an unlisted course is now discoverable to a logged-in user who could pay for it
  (`enrol_fee` and `enrol_paypal`: the enrolment window open, a price, no row of theirs on the
  instance), enter it as a guest (an enabled guest instance, with or without a key), be enrolled
  by `enrol_autoenrol` (the plugin's own `enrol_allowed()` rule), or who will be enrolled by
  `enrol_coursecompleted` once they complete another course (an instance inside its enrolment
  window, no row of theirs on it, and an active enrolment of theirs in the prerequisite course it
  names; anyone else has no tie to that course and does not find this one). These courses used to be hidden from exactly the people they
  were open to.
- **An enrolment that starts later is a relationship with the course.** A user enrolled with a
  start date still ahead (a manual enrolment scheduled by an administrator, say) is not "enrolled"
  to core until that date, which used to ghost an unlisted course for exactly the people who were
  told they belong to it. The relationship term now also counts an active row on an enabled
  instance whose `timestart` is ahead. A suspended future row, one on a disabled instance and an
  expired row still count for nothing.
- **`access::classify_enrolment()` and `access::get_enrolment_state()`** give a caller the rule
  and the dates: the type (`enrolled`, `scheduled`, `pending`, `none`) and the row's start and end
  dates. A theme that reads the enrolment rows itself calls the pure function on them, so the
  rule has one owner; `get_enrolment_state($courseid)` is the one-statement form for a page that
  holds no rows. `prime_relationships()` takes a third argument for scheduled courses.
- **A course's state row is dropped when core has deleted the course, not when the deletion is
  requested.** The `before_course_deleted` hook is replaced by an observer of
  `\core\event\course_deleted` (`db/events.php`). Core runs the hook once, when a deletion is
  requested, and does not run it again when the cron performs an asynchronous deletion, so a
  course whose deletion was queued lost its state at once and kept it lost if the deletion never
  finished.

## v5.2-r1, first cut (2026042000) - 2026-10-02

First published release, for Moodle 5.2 only (`MATURITY_STABLE`). The plugin now numbers its
versions in the Moodle 5.2 namespace (`20260420XX`), as the fleet rule for one branch per Moodle
version requires, so the earlier date-based numbers and the releases `v5.2-r3` and `v5.2-r4`
(`2026090200` to `2026091301`) are gone: they were never published. Release notes below cover
everything built before the renumbering.

Removed: the upgrade steps and the migration of the retired "unlisted" course custom field into
the plugin's own table. A site that ran a pre-release build has to treat this as a fresh
install, and set its stored plugin version back to `2026042000` before upgrading.

Also in this release, from the review of the comments and tests before publication:

- **Only an enrol_apply application counts as pending.** The relationship term that keeps an
  unlisted course visible to someone who applied now matches inactive rows of `enrol_apply`
  instances only. A suspended manual or self enrolment no longer keeps the course visible: it is
  a decision already taken, not an application.
- The category preview says "visible to N people while it is unlisted" instead of "currently
  visible", because for a listed category the count is what would stay visible.
- Tests: the guest guard of `access::viewer_context()` is pinned without `enrol_apply`, the
  privacy userlist tests tell a detached row from a deleted one, the query-budget test measures a
  cold call as well as a warm one, the page-size test reads `category_preview::PERPAGE`, and the
  markup helper has a negative control.


### Added

- **A bulk statement can read every course's own state in its own SELECT** (version
  `2026091301`, release `v5.2-r4`): `discoverability::state_sql($coursealias)` returns the
  `LEFT JOIN` on the state table and a `COALESCE`d column for the caller to select and compare
  against the `STATE_*` constants. It exists because `get_states()` hands the ids it is asked
  about to the database as one `IN` list, which is the right shape for a page and the wrong one
  for a category subtree of thousands of courses - `get_in_or_equal()` never chunks - and the
  theme's category listing runs one statement over `{course}` anyway. Two rules travel with the
  helper and its test pins both: a course without a row reads as listed, and an unknown value in
  the table must be read as listed and never as public, so an anonymous caller compares
  `= STATE_PUBLIC` and never `<> STATE_UNLISTED`. Both aliases are checked against the shape of an
  identifier before they are interpolated.

- **Course categories have a third discoverability state: public** (version `2026091300`,
  release `v5.2-r3`). A public category's page may be served to visitors who are not logged
  in, and inside it **only the courses whose own state is Public are served to them** - an
  unlisted course and an unlisted subcategory stay withheld, and a listed course is not
  offered to a visitor at all, because a course reaches the internet when, and only when,
  somebody said so about that course. Entering or leaving the state needs a capability of its
  own, **`local/unlistedcourses:publishcategory`** (coursecat context, `RISK_SPAM`, manager by
  default, deliberately without `clonepermissionsfrom`), checked in
  `category_discoverability::set_state()` on top of the manage capability that already gates
  every real transition: hiding a category from listings is an editing act, publishing it to
  the open web is not, and folding the second into the first would grant the larger power
  through a rename. A save that changes nothing still needs neither.
- **The predicate that decides it**, `category_discoverability::is_public()` and its batched
  twin `are_public()`: own state public, own row visible, every category on the path existing
  and visible, no category on the path unlisted. **Ancestors need not be public** - the same
  composition `discoverability::is_public()` has always used for courses, so a site does not
  have to publish its whole root to publish one programme area. Viewer-independent,
  fail-closed, and non-throwing for an id that does not exist, because the ids reach it from
  an anonymous surface. `discoverability` gains the same batched twin, `are_public()`, and
  `is_public()` now delegates to it so the two can never disagree. Both cost four statements
  for any number of ids, measured by a test comparing 200 against 2.
- **`access::filter_courses_public()`**, the one predicate the anonymous surface may use: it
  keeps a course when `discoverability::are_public()` says so, preserves the caller's keys,
  and consults no viewer at all - the same answer for a visitor, an administrator and a
  crawler.
- **`access::prime_relationships()`**, a request-scoped primer for the relationship memo. A
  caller that has already read the viewer's `{user_enrolments}` in one statement hands the
  course ids over, and `filter_courses()` stops probing the enrolment tables one course at a
  time - the only part of a listing that was not flat, measured at 105 probed courses for 113
  statements. It writes **only** true, because the caller is vouching for a relationship it
  read and is not authoritative about the absence of one; it is keyed by the viewer, and
  `reset_caches()` drops it.
- **The editing page offers the third option**, gated on the new capability, and freezes the
  control persistently when the category is already public and the editor may not publish - so
  the value still submits and an unrelated save never un-publishes a category. Its preview
  panel gains a public branch: what a visitor is served, plus a warning when an unlisted
  ancestor or a hidden category on the path makes the public state inert. The privacy provider
  labels the new state, and the Behat generator step accepts `"public"`.

- **Course categories have a discoverability state of their own: listed or unlisted.** Stored
  in a second table, `local_unlistedcourses_catstate`, a row only for an unlisted category;
  read through `\local_unlistedcourses\category_discoverability` (`get_states()`,
  `get_state()`, `is_unlisted()`, `unlisted_ids()`) and written through its `set_state()`,
  **the one place the new capability `local/unlistedcourses:managecategorystate` is checked**
  (manager by default; deliberately not `moodle/category:manage`, which lets its holder
  rename, move and delete categories). A call that changes nothing needs no capability and
  fires nothing; every change fires `category_state_updated`. The row follows the category:
  core's `pre_course_category_delete` and `pre_course_category_delete_move` callbacks in
  `lib.php` drop it. The privacy provider covers the new table the way it covers the course
  one - a deletion request detaches the user, never the state. What an unlisted category
  withholds, and from whom, is the predicate and the theme-side filtering of the next stages;
  this stage is the state alone.
- **Who an unlisted category is named to, and what that withholds from a listing.**
  `\local_unlistedcourses\category_access` (`is_category_discoverable()`,
  `are_categories_discoverable()`, `filter_categories()`) answers per viewer, and the state is
  a property of the PATH: a category is effectively unlisted when it or any ancestor carries
  the row, and the viewer must satisfy EVERY unlisted category on that path, not just one of
  them. Satisfying one means belonging to a cohort whose context is that category's own,
  holding any role in its context or in an ancestor CATEGORY context, or holding
  `moodle/category:viewhiddencategories` there - core's own idiom for staff, which is what
  admits a manager or a course creator assigned at the system context. Cohort membership is
  read straight from `{cohort_members}`, never through `cohort_get_user_cohorts()`, so an
  invisible cohort still grants; a cohort at the system context grants nothing, and neither
  does a role at a course inside the category or at a category below it. Site admins discover
  everything, visitors and guests discover nothing unlisted, and with no category unlisted the
  whole predicate costs one query and answers yes. **The category term applies to LISTINGS
  only**: `access::filter_courses()` now also drops a course whose category is effectively
  unlisted, unless the viewer is enrolled in it, has an application pending, or is staff of
  it - being able to self-enrol right now does not rescue it, which is the whole point, since
  an open self-enrolment instance is the normal case inside such a category.
  `access::is_course_discoverable()` keeps its present meaning on purpose: it gates the
  enrolment page, the course info page and the public landing page, and a listing rule must
  not become an enrolment block. `discoverability::is_public()` does clamp, because an
  anonymous visitor can satisfy none of the three terms, so a public course inside an unlisted
  category has nobody it could be served to.
- **A page to set a category's state, and a preview of who that leaves it visible to.**
  `local/unlistedcourses/category.php`, reached from **Discoverability** in the category's
  own settings menu - core dispatches no hook on `course/editcategory.php` and categories
  have no custom field handler, so the control is a page of the plugin's own, hung on the
  `categorysettings` container that core sweeps into the category page's "More" menu
  (`local_unlistedcourses_extend_settings_navigation()` in `lib.php`, guarded on the context
  class, then the manage capability, then the container, in that order because it runs on
  every page of the site). The page carries what a field on the core form never could:
  `\local_unlistedcourses\output\category_preview` names the cohorts defined **at this
  category** with their member counts, counts the people holding a role here or in a category
  above, and states how many distinct people besides staff the category stays visible to -
  intersected with the eligible set of every unlisted category above it, because the predicate
  ANDs over the path and a cohort defined here admits nobody an ancestor withholds. It warns
  when an ancestor is already unlisted (the rules compound), when the category has no
  cohort of its own (a site-level cohort and an enrolment method's cohort restriction both
  grant nothing here - the mistake the string exists to pre-empt), when unlisting would leave
  the category visible to **nobody**, and when `allowcategorythemes` is on, since a theme set
  on the category would switch its pages away from the theme that withholds it. Cohort names
  are read only by a viewer holding `moodle/cohort:view`; the counts, which are a fact about
  the site rather than about the reader, are not gated on it. `category_state_updated` now
  links to this page instead of the category listing. **The capability check stays where it
  was**: `category_discoverability::set_state()` is the boundary, and the page checks the same
  capability only so that nobody is shown a form their save will refuse. Second version bump
  of this branch, deliberately - `get_plugin_list_with_function()` caches the callback list
  against the site's versions hash, so without it the navigation callback is simply not found.

### Changed

- **The discoverability state moves out of the course custom field and into the plugin's
  own table**, `local_unlistedcourses_state`, with three states: listed (the default, no
  row), unlisted, and public. A custom field cannot hold the public state safely
  (`customfield_select` stores the option's position, so reordering options reassigns every
  stored value, and the accident points toward publishing) and cannot enforce a capability
  on every write path. The upgrade copies every ticked "unlisted" checkbox into the table
  and retires the field and its category.
- User-facing strings now talk about discoverability rather than unlisted courses; the
  component name stays, because renaming a Moodle component means losing the data.
- `access` reads the state through `discoverability::get_states()`; its per-viewer
  predicate is otherwise unchanged.

### Added

- `\local_unlistedcourses\discoverability`: `get_states()`, `get_state()`, `is_unlisted()`,
  `is_public()` and `set_state()`. **The publish capability is checked inside
  `set_state()`**, the one place every writer goes through - the course form, the course
  web service, `tool_uploadcourse` and course restore. Entering or leaving the public state
  requires it; a call that changes nothing needs nothing. `is_public()` also requires the
  course and every category on its path to be visible, because it is the gate for a page
  served to visitors who are not logged in.
- Capability `local/unlistedcourses:publish` - course context, manager only, `RISK_SPAM |
  RISK_PERSONAL`, and no `clonepermissionsfrom`, so nothing back-fills it from
  `moodle/course:update`.
- A "Discoverability" select in the course settings form, right after "Course visibility".
  "Public" is offered only to a user who may publish; a course that is already public shows
  the control frozen with its value still submitting, so saving an unrelated change never
  un-publishes it.
- Event `\local_unlistedcourses\event\course_state_updated`, fired on every change with the
  old and new states.
- Course backup and restore of the state, written for every course so that a restore which
  overwrites course configuration resets it the way core resets every other setting. The
  restore writes through `set_state()`: a restoring user who may not publish is refused
  there, the refusal is logged, and the target keeps the state it had. Course duplicate
  carries the state.
- A full privacy provider: the table records who last changed each state, and a deletion
  request detaches the user rather than removing the state.
- Ten more mutations in `mutations/gates.conf`, one per new guard; the existing
  `unlisted_lookup` mutation targets the new lookup.
- A Behat feature for the form control: what a teacher and a manager are offered, and that
  a teacher saving an unrelated change leaves a public course public.

### Removed

- The `unlisted` course custom field and the class that provisioned it. The upgrade
  carries its ticked rows over and deletes the definition; nothing else reads it.

### Fixed

- **Retiring the `unlisted` custom field left the files of its description behind.** The upgrade
  deleted the field with plain deletes and skipped the cleanup core does for a field's description
  file area, so any file embedded in that description stayed orphaned. The upgrade now deletes that
  file area before the field.

- **A course whose enrolment places had been freed by expiry still showed as closed.** The check
  for "this course is full" was re-implemented here rather than asked of `enrol_apply`, and that
  copy counted enrolments whose period had already run out. Since the plugin changed its own
  answer, the two disagreed: `enrol_apply` offered the button and accepted the application while
  this surface went on treating the course as full. The question is now put to the plugin, so the
  two cannot drift again.

### Added

- First release. Provisions the `unlisted` course custom field and exposes
  `local_unlistedcourses\access`, the predicate that answers whether the current user may
  discover a given course: enrolled, awaiting a decision on an application, able to enrol,
  or staff. A course that does not carry the flag is always discoverable, so the plugin is
  inert until an author marks something.
- The field is provisioned with `NOTVISIBLE` visibility, so it never appears on a course
  card — printing "Unlisted course: Yes" would announce exactly what the flag withholds.
- A mutation spec under `mutations/` (not shipped in the release zip). `mdl mutate
  moodle-local_unlistedcourses mutations/gates.conf` breaks each guard in turn and reports
  which tests go red; every guard is currently held by at least one test.
