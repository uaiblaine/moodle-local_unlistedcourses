# Claude instructions for `local_unlistedcourses`

Fleet-wide standards are in `~/dev/CLAUDE.md` (auto-loaded) — coding style, CI gates,
lang-string rules, the `mdl` environment, git rules. This file keeps only what is true
for this plugin.

A **local plugin** that owns one decision per course: who may learn that it exists —
listed, unlisted, or public (served to visitors who are not logged in, under
`forcelogin = 1`) — and **the same three states per course category**. Two
tables (`local_unlistedcourses_state`, `local_unlistedcourses_catstate`, a row only for
non-default states), **three capabilities** (`local/unlistedcourses:publish`,
`local/unlistedcourses:managecategorystate`, `local/unlistedcourses:publishcategory`), three
events (`course_state_updated`, `category_state_updated`, `public_state_kept_after_move`), two settings (the default state of a new course and of a course restored from a
backup without one, listed or unlisted, never public), three pages
(`category.php`, the category's editing surface, with one template for its preview,
`program.php`, which sends a learner to their program for a course, and
`applydefault.php`, which queues the adhoc task `task\apply_default_state` that gives the
creation default to the courses that predate it, `local\default_backfill`). **The
component name is narrower than its scope** — it was born as "unlisted courses" and now
owns "public" and categories too; renaming a component means uninstall + reinstall, so the
name stays and the strings talk about discoverability. The technical guide for theme and
plugin developers - the model, every predicate's contract, the category semantics, theme
integration and the surfaces the plugin does not cover - is `docs/developer-guide.md`
(export-ignored); keep it in step with the code it describes. This checkout is the Moodle
**5.3** line (`$plugin->supported = [503, 503]`); one CI job in `.github/workflows/ci.yml` —
update it when the range changes. Mounted on m503 and m503b at `local/unlistedcourses`.

```sh
mdl phpunit m503 local_unlistedcourses
mdl behat m503 @local_unlistedcourses
mdl ci moodle-local_unlistedcourses-503 --matrix
mdl mutate moodle-local_unlistedcourses-503 \
  /Users/uaiblaine/dev/moodle-local_unlistedcourses-503/mutations/gates.conf --stack m503
mdl mutate moodle-local_unlistedcourses-503 \
  /Users/uaiblaine/dev/moodle-local_unlistedcourses-503/mutations/category_relist.conf --fast --db pgsql
mdl mutate moodle-local_unlistedcourses-503 \
  /Users/uaiblaine/dev/moodle-local_unlistedcourses-503/mutations/muprog.conf --fast --db pgsql
```

## Agent orchestration budget (fleet rule, repeated here on purpose)

Section 6 of `~/dev/CLAUDE.md` (`moodle-dev/CLAUDE.fleet.md`) is the authority and says why.
This short copy reaches sessions that do not load that file: cloud sessions and checkouts
outside `~/dev`. Every subagent gets the model and effort of its role from its agent
definition, and none runs on the session model.

| Role | model | effort | agent |
|---|---|---|---|
| Mechanical sweeps, greps, renames, counts, log reading | `haiku` | `medium` | `fleet-sweeper` |
| Checklists against evidence (handoff counts, spec lines against a sweep log, lang lockstep) | `haiku` | `high` | `fleet-checker` |
| Readers, measurers, graders | `sonnet` | `medium` | `fleet-reader` |
| Refuters and verifiers of a blocking finding | `sonnet` | `high` | `fleet-verifier` |
| Well-scoped implementation (established cause, settled design, written recipe) | `sonnet` | `medium` | `fleet-fixer` |
| Non-trivial implementation (open design, several files, long tasks) | `opus` | `medium`, `high` for tier 3 | `fleet-implementer` |
| Consolidators, critics, estimators, ADR and documentation drafters | `opus` | `medium` | `fleet-synthesist` |

- Launch the `Agent` tool with `subagent_type: "fleet-*"`; the definition carries the role's
  model and effort (`mdl claude-setup` installs them). Where they are not installed, pass
  `model` and `effort`. Aliases only; never `fable`; raise an implementer to `high` for a tier-3
  change (SQL, upgrade steps, privacy, web services, authentication, capabilities, file serving),
  to `xhigh` only for a long-horizon task whose prompt says why; never `xhigh`/`max` on Sonnet or
  Haiku.
- No long command inside a subagent: `mdl ci --matrix`, `mdl mutate` and Behat run from the
  main session in a background Bash command; a subagent runs the fast gate its prompt names and
  reports the command with its counts.
- Workflows only on the user's opt-in, every `agent()` with `agentType: 'fleet-*'`, under 10
  agents. Advisor off by default.
- Check once, in proportion: the tests of what you changed once, the tier's gate once on the
  final head, no benchmark or re-run of a passing test unless asked. Checks a rule requires
  (refusal tests, mutation sweep) stay, and a tier-3 change or a bug that is hard to reproduce
  gets as much checking as it needs.
- Do what was asked; list other work worth doing at the end and leave it alone. The same defect
  at a sibling is part of the fix.
- Think independently: another agent's finding or objection is a claim to check against the
  source, not an order, and only the owner authorises a commit, a push or a merge.

## Versions

`main` now equals `MOODLE_503_STABLE`, the 5.3 line (`supported = [503, 503]`,
`MATURITY_STABLE`, release `v5.3-r5`), numbered in the 5.3 namespace `20261005XX` from its
`$plugin->requires`, `2026100500`; every later change that needs a bump adds 1 to that counter.
`MOODLE_502_STABLE` carries 5.2 (`supported = [502, 502]`) in the 5.2 namespace `20260420XX`:
its first release, `v5.2-r1`, is `2026042000` (its `$plugin->requires`), and it counts on its
own. 4.5 and 5.1 are not supported. Upgrade steps stay inside the namespace of the branch they live on. The earlier
date-based numbers (`2026090200` to `2026091301`, releases `v5.2-r3` and `r4`) were never
published and no longer exist; a stack or site that ran them needs its stored version set back
before `mdl upgrade` (`php admin/cli/cfg.php --component=local_unlistedcourses --name=version
--set=2026042000`). The rule is in the fleet file, "Versioning / upgrade discipline".

## Architecture gotchas

- **`is_public()` and `are_public()` live on the STATE classes, never on `access` or
  `category_access`.** Everything in those two predicates is an answer about a viewer — a
  cohort membership, a role assignment, a capability — and "public" is a property of the
  thing, composed from the stored state and from rows of the course and category tables with
  no capability involved (`accesslib.php:475-477` hard-denies every capability for user id 0
  under `forcelogin`). Putting the anonymous answer beside the per-viewer one invites a
  viewer term into an answer that must not have one. `access::filter_courses_public()` is the
  single exception and proves the rule: a listing filter that asks the state class and reads
  no `$USER` at all — it is the ONLY predicate the anonymous shell may use.
- **A category has three states too, and the second capability is what makes the third one
  safe.** `category_discoverability::set_state()` checks `CAPABILITY_MANAGE` on every real
  transition AND `CAPABILITY_PUBLISH` on every transition that enters or leaves PUBLIC, in
  that order. A category is effectively public when its own state says so, it is visible,
  every ancestor exists and is visible, and no ancestor is unlisted — ancestors need NOT be
  public. The most-specific rule decides the rest: an UNLISTED course inside a PUBLIC
  category is never public, and neither is an UNLISTED subcategory. **Leaving UNLISTED is a third
  check** (`require_relist_allowed()`): `publish` / `publishcategory` at the context of each row
  `relist_activations()` would make public, predicted by `would_be_public()` / `compose()` — the
  same composition as `are_public()`, never a copy, read again with the memos reset — because
  listing must not publish what its lister could not. Every transition to a state other than
  unlisted takes the site-wide `state_lock::category_relist()` before the row lock, or two relists
  of nested categories each predict that the other still holds a course back.
- **`are_public()` is four statements for any N, and `is_public()` delegates to it** on both
  classes, so the two can never disagree. It is memoised per id for the request with NO
  viewer in the key, and it is **non-throwing**: the ids reach it from an anonymous surface,
  so a missing course or category is an answer (false) and never an exception — every read
  is a plain one, no `MUST_EXIST` anywhere. Because it is memoised, a test that writes
  `visible` straight to a table must reset the caches before it re-reads.
- **`access::prime_relationships()` only ever writes TRUE.** A caller that has read the
  viewer's whole `{user_enrolments}` in one statement hands the course ids over and
  `has_course_relationship()` answers from memory, skipping even the probe's bulk reads. The
  caller is vouching for a relationship it read; it is NOT authoritative about the absence of
  one, because being staff of a course is a relationship too and no enrolment table carries
  it (though a lapsed enrolment can take it away, next bullet). Viewer-keyed, dropped by `reset_caches()`. It ignores a visitor and the guest account
  itself, because `has_course_relationship()` reads the memo before `viewer_context()`.
- **The listing probe is primed in bulk and decided per course.** `access::prime_probe()` reads,
  for every unlisted or category-withheld course of a listing at once, what the per-course rule
  would read: contexts (with the category context above each) and the enabled instances, the
  viewer's rows, their cohorts, the counts on capped self instances (at most four statements; one
  for a manager or a teacher of the category, two for a teacher by a role in the course, none for a
  visitor). It only fills memos with what the replaced statement reads from the same rows; the
  verdict stays in `compute_course_relationship()` and `eligible()`. Staff is asked first, then the
  enrolment state, then `is_enrolled()` only when core's `$USER->enrol['enrolled']` memo holds the
  course: every row `is_enrolled()` counts is one `classify_enrolment()` calls enrolled.
- **Staff is one function, `is_staff()`, and a lapsed enrolment ends it** (owner, 2026-11-26).
  `moodle/course:view` (`is_viewing()`) is staff whatever the rows say; `moodle/course:viewhiddencourses`
  is staff unless the viewer's own enrolment in the course is suspended, ended, or on a disabled
  method (`enrolment_has_lapsed()`: they hold a row and the strongest state is suspended, expired or
  none; no row at all is not lapsed) and the capability does not also hold at the category context
  above, because core keeps the role a lapsed enrolment gave. The row fact is its own memo,
  `$holdsrow`, written with `$enrolmentstate` at both places a state is memoised. `staff_without_enrolment()` answers the capability terms with no row read (null when only
  the state can decide); `prime_probe()` calls it to keep such courses in statement 2 and then asks
  `is_staff()` itself from the state that statement primed, so the two paths share the rule and the
  memo. `access_probe_test::test_the_staff_answer_is_the_same_per_course_and_in_bulk` holds them
  together.
- **`self_enrol_admits()` copies enrol_self's `can_self_enrol($instance, false)`** and its
  `is_self_enrol_available()`, check for check, over the primed facts. It is the one place the
  discoverability rule does not ask the plugin itself. `access_probe_test` holds it to core by a
  parity test over every check and by a fingerprint of both methods' source: when that reddens
  on a core update, bring the copy in step before touching the fingerprint, because a check the
  copy lacks would name an unlisted course to somebody enrol_self refuses.
- **`conditional_outcome()` is the same kind of copy, for `enrol_conditional`**, and the one rule
  every door asks about that method: the per-course path (unprimed, or primed by `prime_probe()`,
  which reads its own row and count in statements 2 and 4), the batch, and through them `opens`.
  It copies `can_self_enrol($instance, false)` (on the fleet branch, the protected
  `get_self_enrol_status()` and `get_instance_status()` behind it) and has the plugin's
  `evaluate_conditions()` judge the tree, admitting only `null` or a strictly true `is_met()`:
  unknown refuses. The batch evaluates, it does not drop, so `batch_vouches()` has no case for it.
  `access_conditional_test` holds it to the plugin on all three paths and fingerprints the four
  methods; when that reddens, bring the copy in step first. Never read `customint5` for this
  method (its cohort is a condition), and never name a class of `enrol_conditional` or
  `local_enrolconditions` (optional plugins: `is_callable()` on the plugin object). The route's
  kind `conditional` is the plugin name and has nothing to do with `NEXT_CONDITIONAL`.
- **Programs (`enrol_muprog`) are read from `tool_muprog`'s tables, never through a class of either
  plugin** (both optional, 5.3 only). Allocation makes a suspended row on every program course at
  once, so a suspended state cannot tell "waiting to open" from "ended": `get_program_courses()`
  reads the viewer's own allocation (not archived, end unset or ahead), the program (not archived,
  not draft), the item, the instance (enabled, `enrol = 'muprog'`, `customint1` = program) and the
  row's own end (unset or ahead: muprog sets none and its sync never rewrites one). `programs_available()` asks
  for every muprog table the statement reads, one condition and one gate each. The entry's `name`
  is raw: every consumer formats and escapes it.
  Per-course `locked` = strongest state over ALL rows is suspended AND an entry is locked, so any
  other enrolment wins; `compute_course_relationship()` asks it only on a suspended state with a
  row on an `enrol_muprog` instance (`holds_program_row()`, memoised with the state as `$holdsrow`
  is), so the probe counts of a learner suspended by another method do not move. Two statements
  per viewer and request, memoised per viewer (not `memo_key()`: the whole set is one
  answer), never across requests. `program.php` never reads the course. `access_program_test` and
  `program_page_test` drive muprog's generator and sync; `.mdl-ci.yml` installs `tool_muprog` on
  the 5.3 legs (its dependencies come through its version.php), and `mutations/muprog.conf` holds
  every term. muprog's `active` config only says "a live program exists": the rule never reads it.
- **The capability check lives in `discoverability::set_state()` and nowhere else.** The
  course form is one of four writers — the web service and `tool_uploadcourse` dispatch the
  same `after_form_submission` hook (`create_course()` dispatches it after the course row is
  inserted, `update_course()` before the row is updated), and restore calls the class directly. A check in the form is a
  check three of them route around. Only transitions that enter or leave PUBLIC are gated,
  and both directions need the same capability: un-publishing is the publishing decision
  reversed. Listed↔unlisted is deliberately ungated here — every caller is already behind
  `moodle/course:update` or the restore capabilities, and core itself applies `visible` on
  restore without asking `moodle/course:visibility`; a second gate would only ever refuse a
  restoring teacher, in the un-hiding direction.
- **`courseform::save()` ignores the element from a user the form would not offer it to.**
  This is not a second gate in `set_state()`: restore never reaches `save()`, and the web
  service and `tool_uploadcourse` never carry the element (core's WS rejects unknown keys).
  It closes the one route left, a caller that copies its own input into the object it hands
  `create_course()`/`update_course()`, by asking what `extend()` asks
  (`moodle/course:visibility`, guessed for the creator on a new course). It drops the element
  rather than throwing because `create_course()` runs the hook after the insert, with no
  transaction: a refusal would leave the new course listed, the very change refused. For the same
  reason a value that names no state (`named_state()`: an int, or a trimmed whole-number string,
  among `states()`) is no element at all — never an int cast, which reads `''` as listed.
- **A call that changes nothing needs no capability.** That is what lets the course form
  re-submit "public" from a frozen control when an editor who may not publish saves an
  unrelated change. Remove the short circuit and that save throws.
- **A real change is read again, decided and written under a core lock** (`local\state_lock`,
  one resource per course or category), so the capability decision is made on the row that is
  then written and two first writers never break the unique key. The short circuit above runs
  twice: once lock-free, so a save that changes nothing takes no lock, and once under the lock;
  the `noop_transition` gates disable both copies. `state_lock_test` plays the other writer
  through a fixture lock factory (`$CFG->lock_factory`): the database factories grant a second
  instance in the same process the lock the first one holds. The backfill inserts without the lock
  on purpose, so a course's first insert can still collide: `write()` answers busy when the row is
  there and rethrows otherwise or inside a transaction (PostgreSQL has aborted it); its test plays
  the first writer through the protected `insert_row()` seam (`tests/fixtures/first_writer_discoverability.php`).
- **The frozen control must persist.** `$mform->freeze()` on its own exports the element's
  DEFAULT, not its value (`formslib.php:2410`). Both forms set that default to the current
  state, so a plain freeze would resubmit the same state, but the persistent freeze makes the
  submitted value explicit: `setPersistantFreeze(true)` before the freeze renders a hidden
  input carrying the current value. `hardFreeze()` sets persistence
  off explicitly and must not be used here.
- **`is_public()` reproduces core's visibility answer instead of calling it.**
  `core_course_category::can_view_course_info()` ends in `has_capability()`, and
  `accesslib.php:475-477` hard-denies every capability for user id 0 while `forcelogin` is
  on. So the course row and the whole category path are checked directly, with no
  capability involved. A missing ancestor fails closed. It is a property of the course, not
  the viewer, unlike everything in `access`.
- **The report builder's effect column is `are_public()` written as SQL**
  (`reportbuilder\local\helpers\public_effect`), because a custom report filters and sorts in the
  database. It reads "every category on the path exists and is visible" as "as many visible rows
  match the path as `depth` says", with no bind parameter (a column's SQL is repeated in GROUP BY).
  `tests/reportbuilder/` holds it to both `are_public()` methods case by case and
  `mutations/reportbuilder.conf` holds its terms; change the composition in both places. The data
  sources list core's population (every course but the site course) to the report's audience and
  apply no rule of `access`.
  Never build its path match with `sql_like()`: it wants a bound pattern and raises a debugging
  notice over an expression, which only the stress tests (always on here, unlike core's) showed.
- **`access` still reads the state through `discoverability::get_states()`**, one query per
  request; `access::reset_caches()` resets both caches, and `set_state()` calls it.
- **Restore goes through `set_state()` and nothing else — no clamp ahead of it.** The
  write is `set_state($courseid, $state, $userid)` with the task's user, not `$USER`, so a
  restorer who may not publish is refused inside the gate; the refusal is caught and logged
  (`restore_publicclamped` when the backup was public, `restore_statenotapplied` otherwise),
  and the target keeps the state it already had — listed for a new course, unchanged for an
  overwrite. The first draft clamped an incoming PUBLIC to listed before calling
  `set_state()`; the adversarial review showed that on an overwrite restore into an UNLISTED
  course by a non-publisher the clamp turned a refusal into an un-hiding write (DEFAULT from
  UNLISTED passes the gate), and that on a new course it was untestable because `set_state()`
  refuses the same way. Removed.
- **The backup writes the element for EVERY course, listed included** (`set_source_sql` with
  `COALESCE(s.state, 0)`). Core processes `course.xml` only into a new course, when
  "overwrite course configuration" is on, or on a `tool_uploadcourse` template restore
  (`restore_course_task::build()`), and then rewrites the course settings from the backup; an
  absent element would mean "keep the target's state", so a listed backup restored over an
  unlisted course would leave the stale state behind. With the element always present the state
  follows core's rule for `visible`, with one difference: a template restore keeps a `visible`
  column given in the CSV over the template's, and no CSV column does the same for this state. Course
  duplicate (`MODE_SAMESITE`, new course) carries it too.
- **The two defaults ride on seams core already calls; neither has a hook of its own.** Creation:
  `create_course()` dispatches `after_form_submission` with `isnewcourse = true`
  (`course/lib.php:1908-1910` on 5.3), `update_course()` without it, so `courseform::save()` gives a
  new course without the element `defaultstate` and leaves an update alone; a form value always
  wins because it is the same call. Restore: core inserts the course row itself, so no creation
  hook fires; `after_execute_course()` runs after course.xml is parsed whether or not the element
  was in it (`restore_structure_step::execute()` -> `launch_after_execute_methods()`), and
  `process_local_unlistedcourses_state()` records that it ran. Only an absent element on
  `TARGET_NEW_COURSE` gets `restoredefaultstate`. A `tool_uploadcourse` template restore is
  `create_course()` then `TARGET_CURRENT_ADDING`, so it gets the creation default.
- **Applying the default to existing courses reads "nobody chose this" from two facts**: no row,
  and a `timecreated` before the default took its current value, read from `config_log` (core logs
  every settings-page write, install defaults included; `set_config()` and the CLI log nothing, and
  then the cutoff is the moment of queueing). No row alone is not enough: listed is the absence of a
  row, so every course created since the default took effect without a row was given listed on
  purpose. The writes are direct inserts, not `set_state()`, because the unique key on `courseid` is
  what keeps a state set while the task runs (listed to unlisted is ungated anyway); a failed chunk
  is rolled back and replayed course by course, and every row fires `course_state_updated`, which
  block_compass's catalogue cache is purged by. `mutations/apply_default.conf` holds its gates.
- **On a new course the form asks what the creator WILL hold**, through core's own
  `guess_if_creator_will_have_course_capability()` (the call behind the core visibility
  select): the category context is all there is, the creator's role in the course does not
  exist yet, and a course creator gains `moodle/course:visibility` only through
  `creatornewroleid`. A plain `has_capability()` hid the control from course creators.
  **Publish is the exception: it is asked of what the creator holds NOW.** `set_state()` runs
  inside `create_course()`, before `course/edit.php` gives `creatornewroleid`, so a guessed
  publish was refused after the insert and left the course listed. `save()` drops a public value
  on a new course from a user who may not publish to the creation default for the same reason.
- **The site course has no state.** `set_state()` refuses it; the form skips it; the restore
  returns before asking for it (core restores the site home's backup, element included, over it); a row
  written by hand for it is what the SITEID exemption in `access::compute_course_relationship()`
  exists for, and its test writes exactly that row.
- **An unknown stored value reads as listed, never as public.** Both `get_states()` and
  `set_state()`'s "current" read normalise it; the restore skips it.
- **Between deploying the code and running the upgrade, every course form is a 500.** The
  hook calls `has_capability('local/unlistedcourses:publish')`, the capability is not
  installed yet, `debugging()` fires, and Whoops turns it into an exception. Not a bug to
  fix in the plugin — it is the standard "upgrade pending" window — but it is what a 500 on
  `course/edit.php` means on a stack whose mounted code is newer than its site.
- **Never cache the answer across requests.** `tool_dynamic_cohorts` writes
  `cohort_members` in bulk without firing `cohort_member_added`/`removed`. Request scope
  only. The rule is about a viewer's answer, which depends on cohort membership. The PUBLIC
  answer (`discoverability::are_public()`, `category_discoverability::public_ids()`) has no
  viewer and no cohort term: the owner allowed a consumer to cache it (2026-11-21, theme_dimensions'
  public calendar, `local\calendar\publiccache`), invalidated by this plugin's
  `course_state_updated` and `category_state_updated` and core's course and category events.
  So every write that changes a public answer must keep firing one of those events: a state
  written without its event (a direct insert, a bulk path) leaves a public cache stale until
  its rotation.
- The `access` predicate gotchas that predate the state table — `can_self_enrol()` is not
  generic, `=== true` never `!== false`, the applicant cap lives outside `allow_apply()`, a
  pending application is not an enrolment, staff must never lose a course (staff whose own
  enrolment lapsed are not staff: see `is_staff()` above),
  `is_enrolled()` is unconditionally true on SITEID — are documented in that class's
  docblocks and held by `tests/access_test.php`.
- **The relationships that keep an unlisted course are an allow-list**
  (`access::DISCOVERABLE_RELATIONSHIPS`: enrolled, scheduled, pending, waitlisted), never
  "anything but none". A relationship type added later stays hidden until it is put there on
  purpose; suspended and expired are deliberately out. `next_action_test` runs every row shape
  through both halves of the rule (the unlisted predicate and the category-term escape).
- **The next action has two implementations, and only one of them may decide
  discoverability.** `get_next_action()` asks each enrol plugin; `get_next_actions()` reads
  the same rules from at most four bulk statements and drops what SQL cannot read (the self
  enrolment capability, autoenrol's rule), so it errs towards open by design. `enrol_apply`'s last
  refusal (an application held through a method whose role decides applications) is not dropped: the
  batch asks `allow_apply()` itself, only where the viewer holds another apply row in the course, and
  never copies the rule, which reads role capabilities and recorded role assignments. Wiring the batch
  into `eligible()` or `filter_courses()` would name unlisted courses to people the plugins
  refuse. Its statement-count and parity tests are in `next_action_test`. **The opening date
  (`opens`) errs the other way, towards null**, because a card prints it as a promise: the batch
  checks the self enrolment capability (course contexts preloaded by its first statement) and
  never dates an autoenrol instance with a rule.
- **`can_enrol()` evaluates without reasons** (`evaluate_next_action($courseid, false)`): a
  listing probes unrelated unlisted courses, every one refused by something, and must not pay
  statements to explain refusals nobody reads. `test_the_listing_does_not_pay_for_the_reason_of_a_refusal`
  holds it.
- **The lapsed waiting-list branch of `classify_enrolment()` returns what the end-date test
  after it would** (expired, the owner's decision of 2026-10-06). It is kept so the waiting
  list's rule reads in one place; its gate flips it to waitlisted rather than deleting it,
  because deleting it reddens nothing.
- **`get_enrolment_state()`, `get_next_action()`, `get_next_actions()` and
  `classify_enrolment()` are the supported API** (the class docblock says so): the theme, Compass
  (a hard dependency) and `local_dimensions` (behind its optional provider switch) read enrolment
  state through them. Their shapes and constant values are a contract; change them only with
  those consumers.

## Testing notes

- **Every refusal has a control**: the same call succeeds for somebody who may make it, in
  the same test. Every "still in state X" assertion follows a refused attempt to leave it.
- **The hook wiring is tested through core**: `courseform_test` calls `create_course()` and
  `update_course()` with the element set and asserts the state — that is what proves
  `db/hooks.php` is registered, not the unit tests of `courseform` itself.
- **Backup/restore tests mirror core's helper** (`moodle2_test::backup_and_restore()`): an
  import-mode backup is not zipped, and a general-mode restore into a new course runs
  `restore_check::check_security()` for the given user. A restoring teacher gets
  `editingteacher` **at the category**, which grants the restore capabilities in the new
  course too; a manager role there would also grant publish and void the test that a restorer who
  may not publish is refused.
- **`enrol_apply` is absent from a fresh test site's `enrol_plugins_enabled`** —
  `add_apply_enrol()` in `access_test` enables it first.
- **Run the mutation sweep, not just the suite.** `mutations/gates.conf` holds two hundred and
  twenty-four guards, and each must redden a test; the relist check, its prediction, preview, form and
  site-wide lock have their own spec, `mutations/category_relist.conf` (twenty-five), swept with
  `--fast` on both database families. The apply, autoenrol and coursecompleted gates
  are held by `mdl ci` and `mdl mutate --fast` through `.mdl-ci.yml` (export-ignored, never read
  by GitHub, whose CI skips those tests), which names their three checkouts as local-only extras
  on the 5.3 legs. The conditional gates are held the same way: it names the
  `moodle-enrol_conditional` checkout
  as a local-only extra on the 5.3 legs, its HEAD containing the commit the fingerprints were
  taken at (`593b83c`, in the fork's `main`); its engine local_enrolconditions arrives through its
  dependencies. So `mdl ci` and `--fast` run `access_conditional_test` on both database families,
  and a leg that reports those tests skipped did not install the method. A fresh test site does
  not enable it: `\core\plugininfo\enrol::enable_plugin('conditional', true)`. Adding a
  guard without a mutation is how untested ones get in. The first sweep found one that reddened nothing — the restore clamp above —
  and it turned out to be wrong code, not a missing test.
- **Restore into an EXISTING course is a different path from restore into a new one**, and
  the review found both defects above on it: `TARGET_EXISTING_ADDING` with `overwrite_conf`
  on, once as a manager and once as a teacher without publish. `backup_restore_test` covers
  it; do not let a future edit collapse it into the new-course helper.
- **Never edit a file while `mdl mutate` is sweeping it.** The sweep restores each file from
  a snapshot taken at the start and refuses to overwrite content it did not write; an edit
  made mid-sweep is either lost to the restore or left with the last mutation still applied.
  Wait for the exit marker, then diff.
- **Three consumers couple to this plugin; a change of a predicate's meaning is a change to
  theirs** (the table in `docs/developer-guide.md`, section 6):
  - `theme_dimensions` (5.3, hard dependency) uses everything: its course renderer and category
    showcase (`classes/local/category/*`) call `access::filter_courses()`,
    `category_access::filter_categories()`/`is_category_discoverable()`,
    `access::prime_relationships()` and `discoverability::state_sql()`; its `after_config` hook
    and `classes/local/landing/redirector` ghost `enrol/index.php`, `course/info.php` and
    `course/index.php?categoryid=` off `is_course_discoverable()`/`is_category_discoverable()`;
    its landing page and file route (`classes/local/landing/*`: request, resolver, publicaccess,
    publicfiles) and its public category page ask `discoverability::is_public()`,
    `category_discoverability::is_public()`/`are_public()` and `filter_courses_public()`; its cards
    read `classify_enrolment()`, `get_enrolment_state()` and `get_next_action(s)()`. Its Behat
    step and several PHPUnit tests write through `set_state()` as admin.
  - `block_compass` (hard dependency) classifies every inventory row through
    `access::classify_enrolment()` and compares against `RELATIONSHIP_*`; its
    `relationship_test` holds its display order against `get_enrolment_state()`'s rank. A changed
    relationship value, rank or row field breaks it.
  - `local_dimensions` (optional, behind its `useunlistedcourses` switch) calls
    `get_enrolment_state()`, `get_next_action()` and `get_next_actions()`, maps their values from
    string literals held against these constants by its `enrolment_provider_unlisted_test`, and
    reads `opens`. A renamed value or key breaks its cards; a removed method silently drops it back
    to its own rule.
- **Every per-viewer memo is keyed by the viewer as well as the thing asked about.**
  `setUser()` in a test and "log in as" on the site switch `$USER` inside one request, and a
  memo keyed by the course alone handed the first viewer's answer to the second. The review
  of the category predicate found the course memo doing exactly that; `course_memo_viewer`
  and `cat_memo_viewer` are the gates, and `access::memo_key()` is the one place the key is built.
- **A category's state is a property of the PATH, and the quantifier over the path is AND.**
  `category_access` reads `course_categories.path`, and for every unlisted category on it the
  viewer must satisfy one of three terms: a cohort whose context IS that category's own (never
  an ancestor's, never the system one, and read from `{cohort_members}` with no `visible`
  filter, because `cohort_get_user_cohorts()` filters `visible = 1` and an invisible cohort
  still grants); a role at that category or an ancestor CATEGORY context, matched against the
  path prefix up to that category so a role below it grants nothing; or
  `moodle/category:viewhiddencategories` there. The empty-set fast path — one query when no
  category is unlisted — is load-bearing and has its own gate, because an optimisation that
  can silently disable the feature must not be free to.
- **The category term lives in `access::filter_courses()` and nowhere else.** Never move it
  into `is_course_discoverable()`: the theme's `after_config` hook ghosts `enrol/index.php`,
  `course/info.php` and the landing page off that method, so a listing rule placed there becomes an
  enrolment block on a platform whose product is enrolment. The three escapes from the term
  are relationships with the course — enrolled, application pending, staff — and `can_enrol()`
  is deliberately not one of them.
- **`$PAGE->set_category_by_id()` checks nothing.** It reads the raw record. On
  `category.php` the `core_course_category::get($id, MUST_EXIST)` call refuses a missing or
  hidden id and `category_access::require_discoverable()` refuses an unlisted one with core's
  own `unknowncategory`; both must stay ahead of it. An unlisted category keeps `visible = 1`,
  so without the second check the page answered `nopermissions` for an unlisted id and
  `unknowncategory` for a missing one, which names the unlisted ids. The holder of
  `managecategorystate` passes whatever the predicate says, because a system role is no
  relationship with a category. `category_access_test` pins the call order by reading the source.
- **`local_unlistedcourses_extend_settings_navigation()` is found through
  `get_plugin_list_with_function()`, which caches by the versions hash.** Adding or renaming
  a plugin callback in `lib.php` needs a version bump, or the callback is not found for a
  reason that reads as a code fault.
- **`cohort_get_cohorts()` returns `['totalcohorts', 'cohorts', 'allcohorts']`, paginated, and
  checks no capability.** The preview passes an explicit page size, reads that shape, and sits
  behind `moodle/cohort:view` for the NAMES only; the counts are computed over every cohort at
  the category, gated on nothing, because "is anybody left" must not depend on who is reading.
  Names go into a double stash in the plain spelling. The visible-to-N count intersects the
  eligible set of every unlisted ancestor, as the predicate ANDs them.
- **The mustache lint sees ONE branch of `category_preview.mustache`.** It renders a
  template against the single `Example context (json)` block in its docblock and
  validates the HTML that comes out; `public` and its inverse are mutually exclusive, so
  whichever context the block carries, the other branch's markup is never parsed by the
  gate. The block carries the unlisted branch; `category_preview_test` renders the public
  one and asserts the fragment parses, which is what stands in for the lint there.
- **There is no backup or restore of a category's state.** Moodle has no category backup a
  plugin could attach to. The row goes when core fires `course_category_deleted` (an internal
  observer, like `course_deleted`), never from the pre-delete callbacks: core runs those before
  `delete_full()` can still throw or `delete_move()` return false, and an aborted deletion would
  leave live categories without their state. `category_discoverability_test` aborts one on a
  course with a backup pending. The one pre-delete callback in `lib.php`
  (`pre_course_category_delete_move`) only reads: it records the public rows a move would make
  effective, and the observer takes those back to listed once the deletion is certain
  (`local\delete_move_guard`). A deletion with a move publishes nothing; a row skipped on a busy
  lock fires `public_state_kept_after_move`, because `debugging()` alone is silent on a production
  site. `record()` resets the request memos first (a stale public answer hides a row from it).
  `unpublish_after_move()` is for the guard alone and says so in prose: moodle-cs warns on `@internal`.
- **Core's Behat cohort generator places a cohort in a category context** through
  `contextlevel | reference` columns (`behat_core_generator::preprocess_cohort()`); the
  plugin's own context file, `tests/behat/behat_local_unlistedcourses.php`, provides only the
  category-state step, and carries no `MOODLE_INTERNAL` guard for the reason the fleet file
  gives.

## MDL Shield reviews

Pull request reviews by MDL Shield are **manual only**. Comment `!mdlshield review` (what is
new since the last review) or `!mdlshield review full` (the whole pull request) on a pull
request; the commands work for the repository owner and the `trusted_users` of
`.mdlshield/config.yml`, and a forced command ignores the filters and a draft's silence.
Nothing runs on its own because `include.branches` names a branch no pull request targets (a
non-empty include list is a requirement; an empty one was measured not to stop automatic reviews).

- `.mdlshield/config.yml` and `.mdlshield/context.md` are read **from the default branch
  only** (`main`), so a pull request cannot change the rules that judge it, and the pull
  request that first adds them is judged by the website settings instead. Both are
  `export-ignore`d and never reach the release zip. The file overrides the website for each
  key it names; an invalid file stops reviews for the repository until it is fixed, and an
  unknown key only raises a warning on the summary comment.
- **One Moodle version per repository.** There is no per-branch mapping, so the file pins
  `moodle.versions: ["5.3"]`. A pull request that targets another branch of this repository is reviewed against that same core.
- `fail_on.severity` is `high`: the check fails on an open finding at or above it. Code
  quality findings never block, only security findings do.
- The context file is project knowledge that **influences** the reviewer and is not a
  filter. Keep it in step with the code it states: capabilities, the web service list and
  the facts it calls deliberate. The website's own review context is replaced entirely by
  this file, not merged.
- On the website the repository still needs *Enable pull request reviews* and a granted
  preview access; the file cannot do either.

