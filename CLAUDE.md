# CLAUDE.md — `local_defaultqbank`

Context for Claude Code sessions in this repository.

---

## 1. What this project is

A Moodle plugin that lets a course designate a shared question bank as the default target for
questions created from inside a quiz. Built **plugin-first, core-second**: it is a pre-merge carrier
for a change intended to land in `mod_quiz` / `mod_qbank` / `core_question`.

**The canonical specification is `SPEC-default-qbank-for-new-questions.md`.** Read it before doing
anything. It contains the data model, the resolution algorithm, the test plan and the implementation
sequence. This file describes *how to work*, not *what to build*.

Two consequences of the core-track intent that shape every decision:

- Code is written to core quality standards from the first commit, not cleaned up later.
- The resolver (`\local_defaultqbank\target_resolver`) must stay free of anything `local_`-specific,
  so the port to `core_question` is a namespace change and nothing else. Site policy is passed in as
  a parameter; it is never read from plugin config inside the resolver.

---

## 2. The rule that matters most

**Never write a Moodle identifier you have not read in the source of the target container.**

Class names, method names, hook names, callback names, capability names, constants, DB fields,
function signatures. All of them. Not "check if unsure" — check always.

This is not a style preference. The document this project replaced was built on
`core_form\hook\after_definition`, a hook that does not exist. It looks completely plausible. It was
marked "zero invented identifiers — PASSED" by its own review section. Everything downstream of it
was worthless.

For a plugin that is meant to reach core review, one invented class name is not a bug to fix later.
It is the reason the patch is not taken seriously.

**How to verify:**

```bash
# Read the real source
docker exec -it <container> grep -rn "class question_bank_helper" /var/www/html/public/question/

# Hook names: the Hooks overview page is authoritative, per-installation
# Site administration → Development → Hooks overview
```

When you state a fact about core in a summary or a commit message, cite `path/to/file.php:LINE`.
If you cannot cite it, say you could not verify it — do not soften it into an assertion.

**Corollary:** the spec's own `[VERIFY-51]` markers are blockers. Step 1 does not begin until every
one of them is resolved to a yes or a no in the Step 0 findings document.

---

## 3. Environment

| | |
|---|---|
| Moodle 5.2 | `~/Documents/claude/` → `http://localhost:8080` |
| Moodle 5.1 | `~/Documents/MoodleDocker/51/` → `http://localhost` |
| Images | `erseco/alpine-moodle` + MariaDB, Docker on Apple Silicon (M2) |
| Containers | `claude-moodle-1` (5.2.1) and `51-moodle-1` (5.1.5) |
| Web root | **`public/`** subdirectory — Moodle 5.1+. Core source lives under `/var/www/html/public/`. |
| CLI scripts | **`/var/www/html/admin/cli/`** — repo root, *not* under `public/`. |
| Web user | `nginx`, not `www-data`. On 5.2, `config.php` is unreadable to it; run CLI as root. |
| Plugin mount | `~/Documents/claude/plugins/local` → `/var/www/html/public/local` in the container |
| PHPUnit | Runs **locally in both containers** — see below. |
| Behat | CI only. |
| Repo | GitHub `tkorner`, `gh` CLI available |

Both containers matter: the plugin targets 5.1 and 5.2, and CI runs against both. When a
verification result differs between them, that difference is a finding, not a nuisance — record it.

**PHPUnit locally.** The images ship without dev dependencies, which is why this used to be
CI-only. One-time setup per container, already done in both as of step 3:

```bash
docker exec -e COMPOSER_ALLOW_SUPERUSER=1 <container> sh -c "cd /var/www/html && composer install"
# add to /var/www/html/config.php, above the require_once of lib/setup.php:
#   $CFG->phpunit_prefix = 'phpu_';
#   $CFG->phpunit_dataroot = '/var/www/phpunitdata';
docker exec <container> sh -c "mkdir -p /var/www/phpunitdata && chmod 777 /var/www/phpunitdata"
docker exec <container> sh -c "cd /var/www/html && php public/admin/tool/phpunit/cli/init.php"
```

Then:

```bash
docker exec <container> sh -c "cd /var/www/html && \
    vendor/bin/phpunit --colors=never --display-notices --display-deprecations \
    public/local/defaultqbank/tests/<file>_test.php"
```

Both containers, every time — a test that passes on 5.2 and fails on 5.1 is the whole reason the
matrix exists. `--display-notices --display-deprecations` is not optional: without it PHPUnit
reports "OK, but there were issues" and hides which core API you just used that is deprecated on
one branch and absent on the other. Recreating a container loses this setup; redo it rather than
falling back to writing untested tests.

Two things that will bite:

- **After every `$plugin->version` bump, re-run `init.php`**, or PHPUnit refuses to start with
  "environment was initialised for different version". Run `init.php` with
  `-e COMPOSER_HOME=/tmp/composer -e COMPOSER_ALLOW_SUPERUSER=1`; it shells out to
  `composer self-update`, which dies on the read-only default home.
- Adding a new test file needs `php public/admin/tool/phpunit/cli/util.php --buildconfig` once, so
  that `--testsuite local_defaultqbank_testsuite` picks it up.

**phpcs locally**, likewise one-time per container:

```bash
docker exec -e COMPOSER_HOME=/tmp/composer -e COMPOSER_ALLOW_SUPERUSER=1 <container> sh -c \
    "mkdir -p /opt/cs && cd /opt/cs && \
     composer config --no-plugins allow-plugins.dealerdirect/phpcodesniffer-composer-installer true && \
     composer require moodlehq/moodle-cs"
```

Without that `allow-plugins` line composer silently installs only PHP_CodeSniffer and *not* the
Moodle standards, and `phpcs -i` will not list `moodle`. Then, for both standards:

```bash
docker exec <container> sh -c "cd /var/www/html/public && \
    /opt/cs/vendor/bin/phpcs --standard=moodle --no-colors --report=csv local/defaultqbank"
```

`phpcbf` fixes most of it. Run this before pushing — CI gates on `phpcs --max-warnings 0`, so a
single lowercase-initial inline comment fails all five matrix legs, and a CI round trip costs three
minutes against phpcs's half-second.

> Correct any of the above that has drifted, rather than working around it. **Recreating a container
> destroys `vendor/` and the PHPUnit database but keeps `config.php`** — when `vendor/bin/phpunit` is
> suddenly "not found", redo the composer install and `init.php` rather than concluding that local
> testing was never possible.

---

## 4. Working mode

**One step at a time.** The implementation sequence is §13 of the spec, steps 0–10.

- Do exactly one step per session segment. Do not start the next one.
- End each step with: what changed, how it was verified, what is still open.
- Wait for explicit confirmation before continuing.
- Commit after each confirmed step. One step, one commit, message referencing the step number.

**Never skip step 7 (backup/restore).** It is the step that prevents a duplicated course from
pointing its question-creation default at the *source* course's bank. That is a cross-course exam
leak, not a cosmetic defect. Step 8 does not begin before step 7's Behat test passes.

**When the spec turns out to be wrong**, stop and say so. Do not patch around it. Several
architectural decisions in this project came from reading real code and finding an assumption
false; that is the process working. A step that contradicts the spec is a conversation, not an
implementation detail.

---

## 5. Moodle constraints

**Plugin-only. No core hacks.** The deployment target is managed hosting: no SSH, no root, no
direct DB access, PHP version and server cron controlled by the provider. A change that requires
touching a core file cannot be deployed and therefore does not exist for this project.

Where core genuinely blocks the feature, the answer is: implement the plugin-side workaround as an
isolated, clearly-labelled file, and file an MDL for the core fix. See spec §5 and §6. Both such
files (`return.php` shim, the JS bridge) carry a comment naming the MDL that deletes them.

**Fail-safe is a hard requirement.** Any failure in this feature — missing bank, revoked capability,
deleted category, JS not loading — falls through silently to current core behaviour. Question
creation is never blocked, never errors, never warns. If you find yourself writing a `throw` in the
resolution path, that is the wrong answer.

**Zero behaviour change on install.** The site policy setting defaults to `own`. A fresh install
with this plugin behaves byte-identically to one without it. Spec test 20 asserts this; it is a
core-review requirement, not a nicety.

---

## 6. Code standards

- `phpcs` with the `moodle` **and** `moodle-extra` standards. Zero errors, zero warnings.
- Full PHPDoc on every class, method and property. `phpdoc` checker clean.
- PHP attributes, not annotations: `#[CoversClass]`, `#[Group]`, `#[Override]`. Moodle 4.5+
  convention, and core review will ask for it.
- GPL header and `@package local_defaultqbank` on every file.
- No `db/install.xml` or `db/upgrade.php` until there is something in them. An `install.xml` with no
  tables is invalid XMLDB.
- `$plugin->requires` is the real version number read from the container's `version.php`, never a
  guess. `$plugin->supported = [501, 502]`.
- Privacy: `\core_privacy\local\metadata\null_provider` plus the required `privacy:metadata` string.
- Capabilities: reuse existing ones (`moodle/course:manageactivities`, `mod/quiz:manage`,
  `moodle/question:add`). Do not define new capabilities without a stated reason — gratuitous
  capabilities are a standing core-review objection.
- Bank eligibility is expressed as "declares `FEATURE_PUBLISHES_QUESTIONS`", never as
  "is a `mod_qbank`". Other modules may publish questions.
- Bank listing goes through `core_question\local\bank\question_bank_helper`. Do not hand-roll SQL
  that duplicates it.

**Language:** code, comments, PHPDoc, commit messages, lang strings and the spec are **English** —
this is intended for core. Conversation with the maintainer is German.

---

## 7. Testing

Every step that adds logic adds its tests in the same commit. The numbered test plan is spec §12.

Tests that carry the most weight, and why:

- **Test 8** — user holds `moodle/question:add` on the target bank *only* via a role assigned
  directly on the bank activity (a Moodle 5.0 feature). This test fails loudly if the
  implementation carries a 4.x context-hierarchy mental model. Write it early.
- **Test 20** — no configuration means byte-identical behaviour to core.
- **Test 21** — course duplication does not leave the override pointing at the source course's bank.

Push to run CI. Do not report a test as passing on the basis of having written it.

---

## 8. Out of scope

- Moving existing questions between banks.
- Restricting where a teacher *may* create questions. This sets a default; it never locks.
- Anything outside the "create a question from within a quiz" flow.
- Random questions, `qbank_managecategories`.
- Polishing the JS bridge. It is disposable code; it needs robust failure behaviour, not elegance.
