# SPEC — Default question bank for questions created inside a quiz

**Target platform:** Moodle 5.1 / 5.2
**Working plugin name:** `local_defaultqbank` (renamed from `local_preferredqbank` — see §2.4)
**Intended core home:** `mod_quiz` + `mod_qbank` + `core_question`
**Status:** design, core-track. Supersedes `implementation_plan.md` and `swot_analysis.md` in full.
**Verified against:** `MOODLE_500_STABLE` source (see §1). All 5.1/5.2 deltas flagged as `[VERIFY-51]`.

---

## 0. Why this document replaces the previous one

The earlier plan was written against the Moodle 4.x question bank model (course / course-category /
system contexts holding question banks). Moodle 5.0 removed that model: question banks now exist
only at `CONTEXT_MODULE`, as `mod_qbank` activity instances. Every architectural decision in the
old plan — the precedence tree over context levels, the `question_edit_contexts` path walk, the
category-id storage, the backup/restore claims — was derived from that obsolete model.

This spec restates the problem in 5.x terms and designs the solution as a core change, with a
local plugin acting only as (a) the pre-merge carrier and (b) the settings/resolution layer that
core would absorb largely unchanged.

---

## 1. Verified facts about the 5.x code path

Every line reference below was read from `MOODLE_500_STABLE`. These are the load-bearing facts.
Re-verify each against your 5.1/5.2 containers before implementation begins.

| # | Fact | Location | Consequence |
|---|---|---|---|
| F1 | `question_edit_contexts::__construct()` sets `$this->allcontexts = [$thiscontext]` — a **single** context, no parent walk. | `question/classes/local/bank/question_edit_contexts.php` | The question edit form's category dropdown only ever offers categories inside the cmid you pass in. You cannot pre-select a foreign bank's category while passing the quiz's cmid. |
| F2 | `question_build_edit_resources()` rejects any `cat` whose contextid is not in the current context list, throwing `invalidcategory`. | `question/editlib.php` ~line 320 | `mod/quiz/edit.php?cat=…` cannot be pointed at another bank. The interception must happen on the *outgoing* add-question link, not on the quiz page's own `cat`. |
| F3 | `addquestion.php` takes `category` and `cmid` as **independent** parameters and validates `moodle/question:add` against the *category's* context, not the cmid's. | `question/bank/editquestion/addquestion.php` lines 33–56 | Core already permits creating a question in a bank other than the page you came from. The capability check is already correct for our use case. |
| F4 | `question.php` builds `$contexts` from the `cmid` param and passes `$category` separately into `create_editing_form()`. | `question/bank/editquestion/question.php` lines 92–96, 196 | To keep the form's dropdown consistent with the target, we must pass the **bank's** cmid, not the quiz's. |
| F5 | On save, when `appendqnumstring` is set, `question.php` **overwrites** the returnurl's `cmid` with the editing cmid: `$returnurl->param('cmid', $cmid);` | `question/bank/editquestion/question.php` ~line 322 | **This is the blocker.** If we edit in the bank's cmid, the return trip to `mod/quiz/edit.php` carries the bank's cmid and the quiz page breaks. See §6. |
| F6 | The add-question link is built in exactly **two** places, both using `$structure->get_cmid()` + `question_get_category_id_from_pagevars($pagevars)`. | `mod/quiz/classes/output/edit_renderer.php`: `edit_menu_actions()` ~line 662–681; `add_question_form()` ~line 734–751 | The core patch surface is two call sites with an identical substitution. |
| F7 | `mod/quiz/edit.php` line ~67 derives the default category from `$contexts->lowest()` (the quiz's own module context). | `mod/quiz/edit.php` | This is the "current behaviour" that must remain the fallback. |
| F8 | `core_question\local\bank\question_bank_helper` already provides `get_activity_instances_with_shareable_questions()`, `get_recently_used_open_banks()`, `get_default_open_instance_system_type()`, `create_default_open_instance()`, `get_bank_name_string()`, and the constants `TYPE_STANDARD` / `TYPE_SYSTEM` / `TYPE_PREVIEW`. | `question/classes/local/bank/question_bank_helper.php` | We build on this. We do not write our own bank-listing SQL. |
| F9 | `mdl_qbank` already carries a `type` char(40) column classifying the instance. | `mod/qbank/db/install.xml` | Precedent: per-bank classification metadata belongs on the bank row. Supports the §3.1 design. |
| F10 | `mod_qbank` declares `FEATURE_PUBLISHES_QUESTIONS`. `question_bank_helper` uses that flag to decide what is shareable. | `mod/qbank/lib.php` | Target-bank eligibility must be expressed as "declares `FEATURE_PUBLISHES_QUESTIONS`", never as "is a `mod_qbank`". Other modules may publish questions. |

`[VERIFY-51]` for all of the above. Also confirm on 5.1: whether `question.php` still overwrites the
returnurl cmid (F5), and whether the bank switcher introduced any new API worth reusing.

---

## 2. Problem statement and scope

### 2.1 The workflow being supported

A course contains one or more shared `mod_qbank` instances. Quizzes in that course are built from
those banks. When a teacher is editing a quiz and clicks **Add → a new question**, the question is
created in the *quiz's own private bank* (F7). That question is then invisible to colleagues, cannot
be reused in a sibling quiz, and is not covered by the department's review workflow.

Teachers must currently remember to leave the quiz, go to the shared bank, create the question
there, come back, and add it. In practice they don't, and the shared bank silently stops being the
single source of truth.

### 2.2 In scope

1. A course can designate one shared bank as the **default target for new questions**.
2. A quiz can override that (choose a different bank, or explicitly "this quiz's own bank").
3. A site-level policy setting for the default behaviour when nothing else is configured.
4. When a teacher creates a question from inside a quiz, the resolved target is pre-selected, with
   the target named in the form. The teacher can still change it.
5. The created question is added to the quiz exactly as today.

### 2.3 Out of scope

- Moving existing questions between banks (that is `qbank_managecategories` / bulk actions).
- Restricting where a teacher may create questions. This feature sets a **default**, never a lock.
- Changing behaviour outside the "create a question from within a quiz" flow.
- Anything about random questions or `qbank_managecategories`.

### 2.4 Naming

`preferred` is not core vocabulary. Core uses *default* consistently in this area
(`question_get_default_category`, `create_default_open_instance`,
`get_default_open_instance_system_type`). Rename to **`local_defaultqbank`**, and name every
internal API the way core would name it, so the eventual core patch is a move rather than a rewrite.
Low stakes, but do it now rather than after the first release.

---

## 3. Data model

### 3.1 Course-level default: a flag on the bank, not a pointer from the course

**Decision: the course default is a property of the bank instance, not a course setting pointing at
a bank.**

This single inversion dissolves most of the problems in the previous design:

| Problem in the old design | Why it disappears |
|---|---|
| Stored category/bank ID must be remapped on restore, or a duplicated course points at the source course's bank (exam leak). | The flag travels *with* the bank through backup/restore/duplication. Nothing to remap. |
| Orphan rows when the target bank is deleted. | Deleting the bank deletes the flag. |
| Needs a course-level settings page, a form, a capability, and backup/restore controllers. | It is a checkbox in the bank's own activity settings form, which the teacher is already looking at. |
| "Which context level does this live at?" | It lives on the activity. Same place as `mdl_qbank.type` (F9). |

**Core form:** a `defaultfornewquestions` column on `mdl_qbank`, or an additional value in the
existing `type` field. Prefer a separate boolean column — `type` currently distinguishes
*provenance* (standard/system/preview), which is a different axis.

**Plugin form (pre-merge):** a plugin table keyed on the bank's `cmid`. Same semantics, same
lifecycle, one migration step to core.

```
TABLE local_defaultqbank_bank
  id          int  autoincrement
  bankcmid    int  NOT NULL   -- course_modules.id of a FEATURE_PUBLISHES_QUESTIONS instance
  courseid    int  NOT NULL   -- denormalised for the "one default per course" lookup
  categoryid  int  NULL       -- optional category within the bank; NULL = bank's default category
  usermodified, timecreated, timemodified
  UNIQUE KEY  bankcmid
  UNIQUE KEY  courseid        -- enforces exactly one default bank per course
  FK          courseid -> course.id
```

The `UNIQUE KEY courseid` is deliberate: exactly one default per course, enforced by the database,
not by application logic. Setting a new default clears the old one in the same transaction.

### 3.2 Quiz-level override

**Core form:** a `defaultqbankcmid` (+ optional `defaultqbankcategoryid`) column on `mdl_quiz`,
set in the quiz settings form, backed up and restored by `mod_quiz` for free.

**Plugin form (pre-merge):** a plugin table keyed on the quiz's `cmid`.

```
TABLE local_defaultqbank_quiz
  id          int  autoincrement
  quizcmid    int  NOT NULL
  bankcmid    int  NULL   -- NULL + useown=0 means "inherit course default"
  categoryid  int  NULL
  useown      int  NOT NULL DEFAULT 0  -- 1 = explicitly use this quiz's private bank
  UNIQUE KEY  quizcmid
```

`useown` exists so that "inherit" and "explicitly opt out of the course default" are
distinguishable. Without it a teacher cannot pin a quiz to its private bank while a course default
exists — which is a real requirement for summative exams.

This is the one place where a plugin-level ID pointer is unavoidable, so §9 handles its
backup/restore remapping explicitly.

### 3.3 Site-level policy

One admin setting, `local_defaultqbank | policy`:

- `own` — current core behaviour: new questions go to the quiz's private bank. **Default value.**
- `coursedefault` — use the course's default bank where one exists.

Shipping with `own` as the default guarantees zero behaviour change on install. That is a hard
requirement for anything core-track.

`[DECIDE]` Whether the site policy should also allow *forcing* `coursedefault` (i.e. hiding the
quiz-level override). I'd say no for v1 — it converts a default into a restriction, which §2.3 puts
out of scope. Raise it with the team.

### 3.4 Storage strategies explicitly rejected

- **`config_plugins` via `set_config('course_'.$courseid, …)`** — the previous plan's choice.
  `get_config($plugin, $name)` materialises *the whole plugin's* config set from the MUC cache to
  return one key, so reads become O(number of configured courses). Every write purges the config
  cache sitewide. No foreign keys, no cascade delete, no cleanup path. Moodle plugin review treats
  per-instance rows in `config_plugins` as API abuse, and it would not survive core integration
  review.
- **Course custom fields** — a defensible option for a *course-level pointer*, but §3.1 removes the
  need for a course-level pointer entirely, so the question is moot.

---

## 4. Resolution API

The heart of the plugin, and the piece that moves into `core_question` unchanged.

```
\local_defaultqbank\target_resolver::resolve_for_quiz(cm_info $quizcm, ?int $userid = null): ?target
```

Returns a small value object `target { int $bankcmid; int $categoryid; context $context; string $bankname; }`,
or `null` meaning "no opinion — core's existing default applies".

**Resolution order:**

1. Quiz override with `useown = 1` → return `null` (explicit opt-out; core behaviour).
2. Quiz override with a `bankcmid` → candidate.
3. Course default bank for `$quizcm->course` → candidate.
4. Site policy is `own`, or nothing configured → return `null`.

**Every candidate is then validated, and falls through to the next step on any failure:**

- The cmid still exists and its module declares `FEATURE_PUBLISHES_QUESTIONS` (F10).
- The instance is not deleted and its course is visible to the user.
- `has_capability('moodle/question:add', $bankcontext, $userid)` — note that in 5.0+ this may be
  granted by a role assigned directly on the bank activity, so it must be a real capability check
  against the bank's context, never an inference from the user's role in the quiz's course.
- If `categoryid` is set: the category exists, belongs to that bank's context, and is not a `top`
  category (top categories cannot hold questions).
- If `categoryid` is unset or invalid: fall back to `question_get_default_category($bankcontext->id, true)`.

Validation happens **on every read**, not once at save time. A bank can be deleted, a category
moved, or a role revoked at any point after the setting was stored. Silent fall-through to core
behaviour is always safe; a stale pointer is not.

Never cache the resolved target across requests. The capability check is per-user and the underlying
objects are mutable. The lookup is two indexed single-row reads; this is not a performance problem
and any caching layer here would be a correctness bug waiting to happen. Delete the previous plan's
`< 1 ms` / `3–15 categories` performance claims — they were unmeasured and were derived from the 4.x
context-walk that no longer exists.

---

## 5. The interception point

This is where the previous plan went wrong, so state the constraint plainly:

> A local plugin **cannot** change the add-question link. It is built inside
> `mod_quiz\output\edit_renderer` (F6). Renderers are overridable by **themes only**, not by
> plugins. There is no hook at that point in 5.0.

That leaves three honest options.

### Option A — core patch (recommended)

Two changes, both small and self-contained:

**A1. New core API in `core_question\local\bank\question_bank_helper`:**

```php
// PROPOSED — does not exist yet.
public static function get_default_target_for_new_question(
    cm_info $cm,
    ?int $userid = null,
): ?stdClass;   // ->cmid, ->categoryid, or null for "caller's own default"
```

Core's implementation reads the new `mdl_qbank` / `mdl_quiz` columns from §3. It returns `null`
when nothing is configured, so all existing behaviour is preserved by construction.

**A2. Consume it at the two call sites in `edit_renderer` (F6):**

```php
// Before:
$questioncategoryid = question_get_category_id_from_pagevars($pagevars);
$params = ['returnurl' => …, 'cmid' => $structure->get_cmid(),
           'category' => $questioncategoryid, …];

// After:
$target = question_bank_helper::get_default_target_for_new_question($structure->get_cm());
$params = [
    'returnurl' => …,
    'cmid'     => $target->cmid       ?? $structure->get_cmid(),
    'category' => $target->categoryid ?? question_get_category_id_from_pagevars($pagevars),
    …
];
```

Plus the fix in §6. That is the whole core change: one new helper method, two three-line call-site
edits, one one-line bug fix. Reviewable in an afternoon.

This is also the right shape for the API generally: any activity that builds an "add a new question"
link gets the same behaviour, and `mod_quiz` is not special-cased.

### Option B — plugin ships a JS bridge

Rewrite the two links client-side on `mod/quiz/edit.php` after page load.

Viable, and it is what makes the plugin useful before the core patch lands. But it must be
documented as **a temporary bridge with a removal ticket**, not as an architectural layer. The
previous plan called this "Layer 1 of a dual-layer resilience architecture" whose safety net was a
server-side hook that does not exist — there is no second layer, and pretending otherwise hid the
real risk.

If shipped: guard it behind an admin setting defaulting to off, log a deprecation notice referencing
the MDL, and delete it the moment A1/A2 land.

### Option C — settings only, no interception, until core lands

The plugin ships the data model, resolution API, settings UI and tests. It changes no behaviour
until the core patch exists. Useless to end users today; perfectly useful as the thing you attach to
the MDL.

### Recommendation

**A + B, in that order of importance.** Write the MDL against A. Build the plugin so that A1's
implementation is `return \local_defaultqbank\target_resolver::resolve_for_quiz(...)` almost
verbatim — that way the patch reviewers are reviewing code that already has tests and field usage
behind it. Ship B as an off-by-default bridge so the requesting group can pilot it now.

---

## 6. Core blocker: the returnurl cmid overwrite

**Verified (F5).** In `question/bank/editquestion/question.php`, on successful save:

```php
if ($appendqnumstring) {
    $returnurl->param($appendqnumstring, $question->id);
    $returnurl->param('sesskey', sesskey());
    $returnurl->param('cmid', $cmid);        // <-- forces the *editing* cmid
}
```

Today `$cmid` is always the quiz's cmid, so this is harmless. The moment the editing cmid is the
bank's, the return trip to `mod/quiz/edit.php` carries the bank's cmid and the quiz page loads the
wrong course module.

**Proposed core fix:** do not overwrite a cmid that the returnurl already carries.

```php
if ($appendqnumstring) {
    $returnurl->param($appendqnumstring, $question->id);
    $returnurl->param('sesskey', sesskey());
    if (!$returnurl->param('cmid')) {
        $returnurl->param('cmid', $cmid);
    }
}
```

The returnurl is `PARAM_LOCALURL` and the receiving page re-validates `cmid` with
`require_login($course, false, $cm)` plus `require_capability('mod/quiz:manage', …)`, so this does
not weaken any check. Worth confirming with the team that no caller relies on the overwrite.

**Plugin workaround if the fix has not landed:** point `returnurl` at a plugin-owned redirector
(`/local/defaultqbank/return.php?quizcmid=…&addonpage=…`) that reads the appended question id,
verifies sesskey and `mod/quiz:manage` on the quiz cm, and forwards to
`mod/quiz/edit.php?cmid=<quizcmid>&addquestion=<id>&…`. One small file, deleted when the core fix
lands. Do not attempt to work around it in JavaScript.

---

## 7. User interface

### 7.1 Bank settings — the course default

In `mod_qbank`'s settings form, one checkbox:

> ☐ **Default bank for new questions in this course**
> New questions created from within a quiz in this course will be saved here by default. Teachers
> can still choose a different bank.

Behaviour when ticked on a second bank: clear the flag on the previous one and tell the user which
bank was replaced. Do not silently reassign, and do not present a validation error — the teacher's
intent is unambiguous, they just need to know what happened.

Capability: reuse `moodle/course:manageactivities` on the bank's context. The teacher is already
editing the activity; a dedicated capability adds a role-configuration burden for no gain.

**Implementation constraint, found in step 4:** the `coursemodule_standard_elements` callback
**never fires for `mod_qbank`**. It is invoked from `moodleform_mod::standard_coursemodule_elements()`
(`course/moodleform_mod.php:669`, in the method starting at `:504`), and
`mod_qbank_mod_form::definition()` deliberately builds a minimal form that never calls it — it calls
only `standard_hidden_coursemodule_elements()`. The same applies to
`plugin_extend_coursemodule_validation()`, which `mod_qbank_mod_form::validation()` bypasses by
calling `moodleform::validation()` directly.

`mod_qbank` does *not* override `definition_after_data()`, so `moodleform_mod`'s implementation runs
and reaches `plugin_extend_coursemodule_definition_after_data()` (`:326`). That is the plugin's route
in. Two consequences for the code:

- The element must be inserted with `insertElementBefore(…, 'buttonar')`. By the time this callback
  runs the save buttons are already in the form, so appending would render the checkbox below them.
- Set the current value with `setDefault()`, not `setValue()`: on a submitted form the value the
  user just chose has to win.

`coursemodule_edit_post_actions` is unaffected — it is dispatched from `course/modlib.php:434`,
independently of what any form did.

In core this constraint disappears with the callback: the checkbox becomes a native element in
`mod_qbank_mod_form`.

### 7.2 Quiz settings — the override

In the quiz settings form, under the *Question behaviour* section (or its own header — `[DECIDE]`
with UX), a single select:

- `Course default (<bank name>)` — shown only when a course default exists; otherwise
  `Course default (none — this quiz's own bank)`
- `This quiz's own question bank`
- …one entry per shareable bank the user can add questions to, from
  `question_bank_helper::get_activity_instances_with_shareable_questions()` filtered by
  `moodle/question:add` (F8)

Resolve the option list through the helper, never through hand-rolled SQL. Include banks from other
courses only if the helper returns them and the capability check passes — the shared-teaching-
resources course created by the 5.0 upgrade is exactly such a case.

**Scoping, decided in step 5.** Do not call
`get_activity_instances_with_shareable_questions()` unscoped. Its `havingcap` filter is a **PHP loop
over the whole result set**, one `question_edit_contexts::have_one_cap()` per row
(`question_bank_helper.php` ~line 344), so an unscoped call walks every shared bank on the site to
build one dropdown. Scope it the way core's own bank switcher does — `incourseids: [$courseid]`,
plus `get_recently_used_open_banks()` for banks elsewhere — and additionally force-include the bank
the quiz already points at, so that opening the form and pressing save cannot silently discard a
setting whose target has dropped out of both sets.

**5.1/5.2 delta, load-bearing for this list.** `get_activity_instances_with_shareable_questions()`
returns a plain `stdClass` (`->modid`, `->name`, `->contextid`, `->coursenamebankname`, `->cminfo`)
on 5.1, and a `formatted_bank` object on 5.2, whose only public member is `->cminfo` — the rest is
behind `get_formatted()`. **`->cminfo` is the one member both carry**; read everything from that
`cm_info` and the same code runs on both branches.

Capability: `mod/quiz:manage`, already required to reach the form.

Implementation in the plugin: the `coursemodule_standard_elements` /
`coursemodule_definition_after_data` / `coursemodule_edit_post_actions` callbacks in the plugin's
`lib.php`. **There is no hook alternative.** Verified in step 0 — see
`STEP0-verification-findings.md` §4. Guard on `$formwrapper->get_current()->modulename === 'quiz'`;
these callbacks fire for every activity type.

The module settings form dispatches no hooks at all. `core_course\hook\after_form_definition` and
its siblings belong to the **course** settings form — the hook constructor is typed
`course_edit_form` (`course/classes/hook/after_form_definition.php:41`) and its only dispatch site in
core is `course/edit_form.php:434`. `core_form\hook\after_definition` — used throughout the previous
plan as the load-bearing mechanism — does not exist: `lib/form/classes/hook/` is not a directory on
either 5.1 or 5.2. `moodleform::after_definition()` is a protected method for intermediate form
classes, not a PSR-14 hook.

Verified signatures, as core invokes them:

| Callback in `local/defaultqbank/lib.php` | Dispatcher | Arguments |
|---|---|---|
| `local_defaultqbank_coursemodule_standard_elements` | `moodleform_mod::plugin_extend_coursemodule_standard_elements()` | `(moodleform_mod $formwrapper, MoodleQuickForm $mform)` |
| `local_defaultqbank_coursemodule_definition_after_data` | `moodleform_mod::plugin_extend_coursemodule_definition_after_data()` | same |
| `local_defaultqbank_coursemodule_edit_post_actions` | `plugin_extend_coursemodule_edit_post_actions()`, `course/modlib.php:228` | `($moduleinfo, $course)` — **must return `$moduleinfo`** |

### 7.3 The question form

When the resolved target is not the quiz's own bank, show a plain notification above the category
selector:

> This question will be saved in **<bank name>**, the default question bank for this course. You can
> choose a different bank below.

Plain `\core\output\notification` at `NOTIFY_INFO`. No emoji (the previous draft's `ℹ️` will not
pass core review). Do not show it when the target is the quiz's own bank — that is the status quo
and needs no explanation.

`[DECIDE]` Whether this notification belongs in the plugin at all, or whether core should show the
bank name unconditionally once banks can differ. Argue for the latter with the team; it is a
general 5.x UX gap, not specific to this feature.

---

## 8. Permissions and safety

1. **Capability check against the target bank's context, every time** (§4). In 5.0+, bank access can
   come from a role assigned on the bank activity itself, so nothing about the user's role in the
   quiz's course is sufficient evidence.
2. **Fall through silently, never error.** If the target is unavailable for any reason, the teacher
   gets current core behaviour. A question creation flow must never be blocked by this feature.
3. **Never write to a bank the user cannot see.** The capability check covers this, but state it as
   an invariant and test it.
4. **Exam exposure.** Routing questions into a shared bank means colleagues with access to that bank
   can see them. That is the point of the feature, but it is a real change for teachers who assumed
   quiz-private drafts. Mitigations: the §7.3 notification, the `useown` opt-out (§3.2), the
   `own` site default (§3.3), and — the important one — documentation for the requesting group about
   using question status (*Draft* / *Ready for use*) and per-bank role assignment.
5. **Do not touch question status.** The teacher decides whether a question is draft or ready.
6. **Privacy:** no personal data. `\core_privacy\local\metadata\null_provider` plus the required
   `privacy:metadata` language string. This is table stakes, not a feature — do not list it as a
   strength.

---

## 9. Backup, restore, duplication

### Course default (§3.1)
Nothing to do. The flag is on the bank; it is backed up, restored and duplicated with the bank
activity. Restore a course, and the restored bank carries its own flag. This is the entire payoff of
the §3.1 inversion.

The one case to handle: restoring a course into a site where the target course already has a default
bank. The `UNIQUE KEY courseid` will reject the second. Decide and test: keep the existing default
and drop the incoming flag (recommended — least surprising), or let the incoming one win.

### Quiz override (§3.2)
This is a genuine cross-activity ID pointer and needs real work:

- Backup: `backup_local_defaultqbank_plugin::define_module_plugin_structure()`, annotating the target
  bank's cmid so restore can map it.
- Restore: resolve the new cmid via the restore ID mapping. **If the mapping fails, write nothing** —
  fall back to "inherit course default". Never write through an unmapped ID.
- Quiz restored alone into a different course, or bank not included in the backup: mapping fails,
  setting is dropped, quiz inherits. Correct and safe.
- Ordering: the target bank is itself an activity and may be restored after the quiz. Use
  `after_restore_module()` / the deferred mapping phase rather than resolving inline.

**Behat test, non-negotiable:** duplicate a course containing a quiz with an override and assert the
override points at the *duplicated* course's bank or is empty — never at the source course's bank.
The previous plan marked backup/restore "100% Compliant" while this exact defect was latent in it;
that defect is a cross-course exam leak, not a cosmetic bug.

---

## 10. Data integrity

- Observe `\core\event\course_module_deleted` → delete rows referencing that cmid as bank or quiz.
- Observe `\core\event\course_deleted` → delete rows for that course.

  **The course observer cannot lean on the module one.** `\core\event\course_module_deleted` has
  exactly one trigger in the whole tree, `core_courseformat\local\cmactions::delete()`
  (`course/format/classes/local/cmactions.php:383`). Deleting a *course* does not go through it:
  `remove_course_contents()` calls the module's `delete_instance` and then deletes the
  `course_modules` row directly (`lib/moodlelib.php` ~4863–4891), firing nothing. The bank table has
  a `courseid` to delete by; the quiz table does not, and its course modules are already gone by the
  time the observer runs, so there is nothing left to join against. Hence an orphan sweep — delete
  rows whose quiz, or whose non-null target bank, no longer exists in `course_modules`.

  Verified in step 6 by disabling the sweep and watching
  `test_deleting_a_course_removes_everything_it_owned` fail: without it a quiz override survives its
  deleted course.
- Observe question category deletion if a suitable event exists `[VERIFY-51]`; otherwise rely on the
  read-time validation in §4, which is the real guarantee.
- A scheduled cleanup task is not needed if the observers are correct. Do not add one as insurance;
  add a `phpunit` test that asserts no rows survive a course delete.

---

## 11. Migration path to core

The point of the design. Write the plugin so this table is the whole migration.

| Plugin artefact | Core home |
|---|---|
| `local_defaultqbank_bank` table | `defaultfornewquestions` column on `mdl_qbank` + upgrade step |
| `local_defaultqbank_quiz` table | `defaultqbankcmid` / `defaultqbankcategoryid` / `useown` columns on `mdl_quiz` + upgrade step |
| `\local_defaultqbank\target_resolver::resolve_for_quiz()` | `question_bank_helper::get_default_target_for_new_question()` (§5 A1) |
| Quiz form callback | native elements in `mod_quiz_mod_form` |
| Bank form callback | native checkbox in `mod_qbank_mod_form` |
| Backup/restore plugin classes | native `mod_quiz` / `mod_qbank` backup structures |
| Site policy admin setting | `mod_quiz` or `core_question` admin setting |
| JS bridge (§5 B) | **deleted** |
| Return-url shim (§6) | **deleted** |
| PHPUnit tests for the resolver | move as-is into `question/tests/` |
| Behat features | move as-is into `mod_quiz/tests/behat/` |

Two files get deleted, two tables become columns, one class moves namespace. Everything else is a
straight port. Keep the resolver free of any `local_` specifics — no plugin config reads inside it,
pass the site policy in as a parameter — and the port is mechanical.

---

## 12. Test plan

### PHPUnit — `target_resolver`
1. Nothing configured → `null`.
2. Course default set, site policy `own` → `null`.
3. Course default set, site policy `coursedefault` → returns the bank.
4. Quiz override set → wins over the course default.
5. Quiz override with `useown = 1` → `null`, even with a course default present.
6. Target bank deleted → falls through to the course default, then to `null`.
7. User lacks `moodle/question:add` on the target → falls through.
8. User has the capability only via a role assigned on the bank activity → resolves. *(This test is
   the one that catches a 4.x-shaped implementation.)*
9. Configured category deleted → falls back to the bank's default category, target still resolves.
10. Configured category is a `top` category → falls back to the bank's default category.
11. Target module does not declare `FEATURE_PUBLISHES_QUESTIONS` → falls through.
12. Target bank lives in another course, capability granted → resolves.

### PHPUnit — storage and integrity
13. Setting a second bank as course default clears the first.
14. `UNIQUE KEY courseid` is enforced at the DB level.
15. `course_module_deleted` on the bank removes both the flag and any quiz overrides pointing at it.
16. `course_deleted` removes everything for that course.

### Behat
17. With a course default configured, Add → a new question lands in the shared bank, and the created
    question appears in the quiz.
18. The teacher can change the bank in the form and it is honoured.
19. The notification names the correct bank.
20. With no configuration, behaviour is byte-identical to core. *(Run this against a clean install
    too — proving "zero behaviour change on install" is a core-review requirement.)*
21. Course duplication: the override points at the duplicated course's bank or is empty. (§9)
22. Quiz restored alone into another course: the override is dropped, quiz inherits.

### Standards
23. `phpcs` with `moodle` and `moodle-extra` — zero errors.
24. `phpdoc` checker clean.
25. Behat and PHPUnit green on your GitHub Actions matrix for 5.1 and 5.2.

Use PHP attributes (`#[CoversClass]`, `#[Group]`) rather than annotations — 4.5+ convention, and
core review will ask.

---

## 13. Implementation sequence

One step at a time, reviewed and committed before the next, per your usual workflow.

| # | Step | Done when |
|---|---|---|
| 0 | **Verification pass.** Confirm F1–F10 on your 5.1 and 5.2 containers. Read the Hooks overview page and record the exact hook names for the modedit form. Read `$version` from each container's `version.php` for `$plugin->requires`. Search the tracker for prior art before writing the MDL. | A short findings note; every `[VERIFY-51]` in this spec resolved to a yes or a no. |
| 1 | Plugin skeleton: `version.php` (real version numbers, `$plugin->supported = [501, 502]`), `lang/en/`, `classes/privacy/provider.php`. No `db/install.xml` and no `db/upgrade.php` yet — an install.xml with no tables is invalid XMLDB. | `admin/cli/upgrade.php` clean on both containers. |
| 2 | Schema (§3.1, §3.2) + admin setting (§3.3), defaulting to `own`. | Tables created with the unique keys; setting visible. |
| 3 | `target_resolver` + tests 1–12. No UI yet. | PHPUnit green. This is the artefact the MDL will be built on. |
| 4 | Bank settings checkbox (§7.1) + tests 13–14. | Flag settable; second bank clears the first. |
| 5 | Quiz settings select (§7.2). | Option list correct, capability-filtered. |
| 6 | Event observers (§10) + tests 15–16. | No orphan rows after deletes. |
| 7 | Backup/restore (§9) + tests 21–22. | Duplication test passes. **Do not skip to step 8 before this passes** — it is the security-relevant one. |
| 8 | Take **MDL-86766** ("Have a possibility to set a default question bank for a quiz" — open, unassigned, filed 2025-09-27) rather than filing a duplicate. Propose §5 A1/A2 + §6 against it and attach the resolver and its tests. Put §14 question 1 (course default on the bank, §3.1) to the team explicitly, since MDL-86766 is scoped to the quiz-level setting only. | Patch proposed on MDL-86766. |
| 9 | JS bridge (§5 B), off by default, with the MDL referenced in a code comment and in the setting's description. | Behat 17–20 green with the bridge on; byte-identical behaviour with it off. |
| 10 | `phpcs` / `phpdoc` / CI matrix. | Clean on 5.1 and 5.2. |

Steps 8 and 9 are deliberately in that order. File the core issue before shipping the workaround, so
the workaround has a documented expiry date from day one.

---

## 14. Open questions for the qbank team

1. Should the course default live on the bank (§3.1) or as a course-level pointer? This spec argues
   strongly for the former; it is the decision everything else rests on.
2. Is `get_default_target_for_new_question()` the right shape and the right home
   (`question_bank_helper` vs. a new class)? Should it take `cm_info` or something narrower?
3. Is the returnurl-cmid overwrite (§6) load-bearing for any caller, or is it safe to make
   conditional?
4. Should the "which bank will this be saved in" affordance (§7.3) be a core UX change independent
   of this feature? Since 5.0, a teacher creating a question genuinely cannot tell where it will
   land, and that is a gap regardless of defaults.
5. Should the site policy be able to *force* the course default, or only set it (§3.3)?
6. Is there appetite for this in 5.3, or should it live as a contrib plugin for a release cycle
   first? That answer determines whether §5 Option B ships at all.

---

## Appendix — verification commands

Run inside each container.

```bash
# Exact core version, for $plugin->requires
grep -n '^\$version' /var/www/html/public/version.php

# F1: is question_edit_contexts still single-context?
grep -n 'allcontexts' public/question/classes/local/bank/question_edit_contexts.php

# F5: does question.php still overwrite the returnurl cmid?
grep -n "returnurl->param('cmid'" public/question/bank/editquestion/question.php

# F6: the two add-question call sites
grep -n "addquestion.php\|question_get_category_id_from_pagevars" \
    public/mod/quiz/classes/output/edit_renderer.php

# F8: current question_bank_helper API surface
grep -n 'public static function\|public const' \
    public/question/classes/local/bank/question_bank_helper.php

# F10: which modules publish questions
grep -rn 'FEATURE_PUBLISHES_QUESTIONS' public/mod/*/lib.php
```

Hook names: *Site administration → Development → Hooks overview*. Authoritative, per-installation,
and it settles the `core_form\hook\after_definition` question in one look.
