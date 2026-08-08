# Step 0 — Verification findings

**Date:** 2026-08-08
**Verified against:** two live containers, source read directly, no documentation used.

| | Container | Image | `$version` | `$release` | `$branch` |
|---|---|---|---|---|---|
| 5.2 | `claude-moodle-1` | `erseco/alpine-moodle:v5.2.1-php84` | `2026042001.00` | `5.2.1 (Build: 20260608)` | `502` |
| 5.1 | `51-moodle-1` | `erseco/alpine-moodle:v5.1.5-php84` | `2025100605.00` | `5.1.5 (Build: 20260608)` | `501` |

All paths below are relative to `/var/www/html/public/` inside the container. Line numbers are given
per branch where they differ.

---

## 1. F1–F10

| # | Verdict | Evidence |
|---|---|---|
| F1 | **CONFIRMED**, both branches, identical | `question/classes/local/bank/question_edit_contexts.php:69` — `$this->allcontexts = [$thiscontext];`. Single context, no parent walk. `:87` `lowest()` returns `$this->allcontexts[0]`. |
| F2 | **CONFIRMED**, both branches, identical | `question/editlib.php:324` throws `invalidcategory` when `$catparts[1]` is not in the context list. Spec said "~line 320"; exact line is 324. New in 5.1/5.2: line 326–328 substitutes `invalidcategoryeditq` when `$edittab === 'editq'`, referencing MDL-86691. Cosmetic — the rejection itself is unchanged. |
| F3 | **CONFIRMED**, both branches, identical | `question/bank/editquestion/addquestion.php:31–32` — `category` and `cmid` are separate `required_param`s. `:53–54` — `$categorycontext = context::instance_by_id($category->contextid); require_capability('moodle/question:add', $categorycontext);`. The capability is checked against the **category's** context, not the cmid's. Core already permits the cross-bank case. |
| F4 | **CONFIRMED**, both branches, identical | `question/bank/editquestion/question.php:96` — `$contexts = new core_question\local\bank\question_edit_contexts($thiscontext);` (`$thiscontext` from `cmid`). `:196` — `$qtypeobj->create_editing_form('question.php', $question, $category, $contexts, $formeditable);` — `$category` passed separately. |
| F5 | **CONFIRMED — still the blocker**, both branches, identical | `question/bank/editquestion/question.php:319–322`; the overwrite is `:322` `$returnurl->param('cmid', $cmid);` inside `if ($appendqnumstring)`. Unchanged in 5.1 and 5.2. §6 of the spec stands as written. |
| F6 | **CONFIRMED**, both branches; line numbers differ by 3 | `mod/quiz/classes/output/edit_renderer.php`. 5.2: `edit_menu_actions()` `:665` `question_get_category_id_from_pagevars($pagevars)`, `:678` `'cmid' => $structure->get_cmid(), 'category' => $questioncategoryid`, `:682` the `addquestion.php` URL. `add_question_form()` `:739`, `:745`, `:753`. On 5.1 the same code is at `:662 / :675 / :679` and `:736 / :742 / :750`. Two call sites, identical substitution. |
| F7 | **CONFIRMED**, both branches, identical | `mod/quiz/edit.php:67` — `$defaultcategoryobj = question_get_default_category($contexts->lowest()->id, true);`. Also `:59` `require_capability('mod/quiz:manage', $contexts->lowest())`. |
| F8 | **CONFIRMED with a 5.1/5.2 delta — see §2** | `question/classes/local/bank/question_bank_helper.php`. All methods and constants named in the spec exist on both branches. |
| F9 | **CONFIRMED**, both branches, identical | `mod/qbank/db/install.xml` — `<FIELD NAME="type" TYPE="char" LENGTH="40" NOTNULL="true" …/>`. The table has exactly one non-primary key (`fk_course` → `course.id`). No boolean-flag precedent yet, but the per-instance-classification precedent holds. |
| F10 | **CONFIRMED**, both branches | `lib/moodlelib.php:457` — `define('FEATURE_PUBLISHES_QUESTIONS', 'publishesquestions');`. `mod/qbank/lib.php:35` — the only module in core declaring it `true`. `lib/moodlelib.php:4845` (5.2) / `:4837` (5.1) sorts modules by that flag. Confirms the flag, not the module name, is the correct eligibility test. |

**F1–F10: ten of ten confirmed. No fact in §1 of the spec is false.**

---

## 2. 5.1 → 5.2 deltas found

Only one area differs, and it is additive.

`question/classes/local/bank/` gains three classes in 5.2 that do not exist in 5.1:

- `formatted_bank.php`
- `filter_condition_manager.php`
- `question_counts.php`

and `question_bank_helper` gains one public method in 5.2 only:

```php
// 5.2 only — question_bank_helper.php:759
public static function get_banks_for_course(
    course $coursecontext,
    ?module $modulecontext = null,
    bool $includeshared = true,
    bool $includerecent = false,
    bool $includeprivate = false,
): array;   // returns formatted_bank[]
```

Internally it filters on `['moodle/question:useall', 'moodle/question:usemine']` — *use*, not *add* — so
it is the wrong filter for us regardless of availability.

**Consequence:** the plugin must not use `get_banks_for_course()` or `formatted_bank`. Use
`get_activity_instances_with_shareable_questions()`, which is present with an **identical signature**
on both branches (5.2 `:148`, 5.1 `:144`), including the `havingcap` parameter we need:

```php
public static function get_activity_instances_with_shareable_questions(
    array $incourseids = [],
    array $notincourseids = [],
    array $havingcap = [],
    bool $getcategories = false,
    int $currentbankid = 0,
    ?context $filtercontext = null,
    string $search = '',
    int $limit = 0,
): array;
```

Everything else in §1 is byte-comparable between the branches. `mod/qbank/db/install.xml` is
identical. `question_edit_contexts`, `editlib.php`, `addquestion.php`, `question.php` are identical.
`edit_renderer.php` differs only by a 3-line offset.

---

## 3. `[VERIFY-51]` markers — resolved

| Spec location | Question | Answer |
|---|---|---|
| §1 (blanket) | Do F1–F10 hold on 5.1/5.2? | **Yes**, all ten. See §1 above. |
| §1 | Does `question.php` still overwrite the returnurl cmid (F5)? | **Yes**, `question.php:322`, both branches. The blocker is real and current. |
| §1 | Did the bank switcher introduce a new API worth reusing? | **No.** The 5.2 additions (`get_banks_for_course`, `formatted_bank`) filter on `question:use*`, not `question:add`, and are absent on 5.1. Nothing to reuse. See §2. |
| §7.2 | Exact hook names for the modedit form. | **There are none. See §4 — this contradicts the spec.** |
| §7.2 | Does `core_form\hook\after_definition` exist? | **No.** `lib/form/classes/hook/` does not exist at all on either branch. `core_form` dispatches no hooks. The spec's suspicion was correct. |
| §10 | Is there a question category deletion event? | **Yes** — `\core\event\question_category_deleted`, at `lib/classes/event/question_category_deleted.php`, both branches. Also `question_category_moved`, `question_category_updated`. |

---

## 4. Correction to the spec: §7.2 is wrong about hooks

The spec (§7.2, §11) says to use "the `coursemodule_standard_elements` / `coursemodule_edit_post_actions`
callbacks, **or their 4.4+ hook equivalents in the `core_course\hook\after_form_*` family**."

**There are no hook equivalents. The `after_form_*` hooks are for the course settings form, not the
module settings form.**

Evidence:

- `course/classes/hook/after_form_definition.php:41` — the constructor is typed
  `public readonly course_edit_form $formwrapper`. `course_edit_form`, not `moodleform_mod`.
- Its only dispatch site anywhere in core is `course/edit_form.php:434`:
  `$hook = new \core_course\hook\after_form_definition($this, $mform);`
- `course/moodleform_mod.php` dispatches **no** hooks at all. The only `\core\di::get` in the file is
  `core_ai\manager` (5.2 `:690`, 5.1 `:698`).
- `course/modlib.php` dispatches exactly one hook, `\core_courseformat\hook\after_cm_name_edited`
  (`:812–813`), unrelated to the settings form.
- A full scan of `*/classes/hook/*` across the tree for form-related hooks returns only:
  `core_course\hook\after_form_{definition,definition_after_data,submission,validation}` (course form),
  `core_backup` copy-form hooks, `core_sms` gateway form, `core_ai` provider/action forms.

The module settings form still uses the legacy `get_plugins_with_function()` mechanism, and that is
the **only** way in:

| Callback (in `local/defaultqbank/lib.php`) | Dispatcher | Signature as invoked |
|---|---|---|
| `local_defaultqbank_coursemodule_standard_elements` | `moodleform_mod::plugin_extend_coursemodule_standard_elements()` — 5.2 `:839`, 5.1 `:847` | `$pluginfunction($this, $this->_form)` → `(moodleform_mod $formwrapper, MoodleQuickForm $mform)` |
| `local_defaultqbank_coursemodule_definition_after_data` | `moodleform_mod::plugin_extend_coursemodule_definition_after_data()` — 5.2 `:853` | same two arguments |
| `local_defaultqbank_coursemodule_edit_post_actions` | `plugin_extend_coursemodule_edit_post_actions()`, `course/modlib.php:228`, called from `:434` | `$moduleinfo = $pluginfunction($moduleinfo, $course)` → **must return `$moduleinfo`** |

`$formwrapper` is a `moodleform_mod`, which exposes `get_current()` (`:134`), `get_course()`
(`:158`) and `get_coursemodule()` (`:166`). The spec's guard
`$formwrapper->get_current()->modulename === 'quiz'` is therefore valid as written.

**Impact:** none on architecture, only on §7.2's wording and §11's "Quiz form callback" row. The
migration story is unaffected — in core these become native form elements in `mod_quiz_mod_form` /
`mod_qbank_mod_form`, and the callback disappears either way. **Recommendation: strike the
"or their 4.4+ hook equivalents" clause from §7.2 rather than leave a plausible-looking wrong option
in a document that is going to be attached to an MDL.**

I verified this from source rather than from the Hooks overview admin page. The dispatch-site grep is
strictly stronger evidence than the overview page: it proves not just which hooks exist but where
each one actually fires, which is the fact §7.2 got wrong.

---

## 5. Backup/restore extension point (§9) — confirmed available

Local plugins can attach to the module element in an activity backup:

- `backup/moodle2/backup_stepslib.php:435` — `$this->add_plugin_structure('local', $module, true);`
  (comment: "attach local plugin structure to `$module`, multiple allowed")
- `backup/moodle2/restore_stepslib.php:4650` — `$this->add_plugin_structure('local', $module);`

The method name in the spec is correct but is generated, not declared:
`backup_plugin.class.php:71` — `$methodname = 'define_' . $connectionpoint . '_plugin_structure';`
and `restore_plugin.class.php:70` derives it from `basename($this->connectionpoint->get_path())`.
With connection point `module`, that resolves to **`define_module_plugin_structure()`**. So
`backup_local_defaultqbank_plugin::define_module_plugin_structure()` is the right name — no core
file declares it literally, which is why grepping for it returns nothing.

---

## 6. Supporting APIs confirmed

- `question_get_default_category($contextid, bool $createifnotexists = false)` — `lib/questionlib.php:1072`,
  both branches. Signature matches §4's usage exactly.
- `question_get_top_category($contextid, $create = false)` — `lib/questionlib.php:1118`. Available for
  the §4 "is this a top category" check; note that a top category is identified by `parent = 0`
  (`lib/questionlib.php:1137`, `:1160`).
- `\core\event\course_module_deleted` and `\core\event\course_deleted` — both exist in
  `lib/classes/event/`, both branches. §10's observers are implementable as specified.

---

## 7. Prior art in the tracker (§13 step 0, input to step 8)

**`MDL-86766` — "Have a possibility to set a default question bank for a quiz". Open, Minor,
component Quiz, created 2025-09-27. No comments.**

This is our feature, filed by someone else, and it is unclaimed. The reporter's framing:
advanced users find per-quiz private banks obstructive; a quiz-level setting for a default bank
would fix it; and — quoting the description's own forward look — this "could eventually extend to
course-level defaults for all quizzes". They also distinguish it from `MDL-86563` on the grounds
that the default should be **permanent, not session-based**.

That is the same axis as our §3.2 → §3.1 progression, arrived at independently. Three consequences
for step 8:

1. Do not file a new issue. Take `MDL-86766`, or link the new one to it as the implementation issue.
   Filing a duplicate of an open unclaimed issue is a bad first move with the qbank team.
2. It has no comments and no assignee after ~10 months. A spec plus a tested resolver attached to it
   is a strong opening.
3. It is scoped to the *quiz-level* setting only. Our §3.1 course-default-on-the-bank inversion is
   the addition, and §14 question 1 should be put to the team explicitly against this issue.

Related, worth reading before step 8: `MDL-86563` (session-based bank selection, per the reporter),
`MDL-88123` / `MDL-88100` (course duplication creating spurious system shared banks — adjacent to
our §9 duplication risk), `MDL-88098` (shared bank loses context after source course deletion).
Nothing found that implements a default-target resolver.

---

## 8. `$plugin->requires` — a decision is needed for step 1

The containers report `2025100605.00` (5.1.5) and `2026042001.00` (5.2.1). Setting
`$plugin->requires = 2025100605.00` would refuse to install on 5.1.0–5.1.4, which is not what we
mean; we mean "5.1 or later".

CLAUDE.md forbids guessing version numbers, and I cannot read a 5.1.0 `version.php` from a container
I do not have. The 5.1.0 value is derivable from the branching-date convention visible in both files
(`2025100600.00`), but derived is not read.

**Open for step 1**, two honest options:

- `$plugin->requires = 2025100605.00` with `$plugin->supported = [501, 502]` — accurate to what was
  verified, slightly over-restrictive.
- Pull a 5.1.0 tag and read its `version.php`, then use that.

Recommend the second; it is one `git show` against a Moodle checkout and removes the last guess from
the file. `$plugin->supported = [501, 502]` is confirmed correct either way — both branch numbers
were read directly.

---

## 9. Status

- Every `[VERIFY-51]` marker in the spec is resolved to a yes or a no.
- Ten of ten load-bearing facts confirmed on both branches.
- One spec correction required (§4 above, §7.2 hooks) — **needs sign-off before step 1**.
- One open decision (§8 above, `$plugin->requires`) — **blocks step 1**.
- Prior art found and it changes the plan for step 8 (§7 above).

Nothing found that invalidates the architecture. §3.1, §4, §5 and §6 all stand as written.
