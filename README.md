# Default question bank for new questions (`local_defaultqbank`)

A Moodle plugin that lets a course designate a shared question bank as the default target for
questions created from inside a quiz.

Since Moodle 5.0, question banks exist only as `mod_qbank` activity instances at
`CONTEXT_MODULE`. When a teacher editing a quiz clicks **Add → a new question**, the question is
created in the *quiz's own private bank*. It is then invisible to colleagues, cannot be reused in a
sibling quiz, and falls outside any departmental review workflow. Teachers must remember to leave
the quiz, create the question in the shared bank, come back, and add it — and in practice they do
not, so the shared bank quietly stops being the single source of truth.

This sets a **default**. It never restricts where a teacher may create a question.

## Status

Pre-merge carrier for a change intended to land in `mod_quiz` / `mod_qbank` / `core_question`, and
attached to **[MDL-86766](https://tracker.moodle.org/browse/MDL-86766)**. The resolver
(`\local_defaultqbank\target_resolver`) is written so that porting it to `core_question` is a
namespace change: it takes the site policy as a parameter rather than reading plugin configuration,
and all storage access goes through one class that core replaces with column reads.

Alpha. Not yet usable end to end — see the implementation sequence below.

## Design

The canonical specification is [`SPEC-default-qbank-for-new-questions.md`](SPEC-default-qbank-for-new-questions.md).
Facts about core verified against live 5.1 and 5.2 installations are recorded in
[`STEP0-verification-findings.md`](STEP0-verification-findings.md); several spec sections were
corrected against what the source actually does, and those corrections are marked in place.

Two properties shape everything:

- **Zero behaviour change on install.** The site policy ships as `own`, which is exactly current
  core behaviour. A fresh install behaves identically to a site without the plugin.
- **Fail-safe.** Any failure in resolution — missing bank, revoked capability, deleted category —
  falls through silently to core behaviour. Question creation is never blocked and never errors.
  The resolver contains no `throw`.

The course default is a property of the **bank**, not a pointer from the course. That inversion is
what makes backup, restore and duplication safe: the designation travels with the bank activity,
so a duplicated course cannot end up pointing at the source course's bank.

## Implementation sequence

Section 13 of the spec. Steps 0–6 are done; step 7 is the security-relevant one.

| # | Step | State |
|---|---|---|
| 0 | Verification pass against 5.1 and 5.2 | done |
| 1 | Plugin skeleton | done |
| 2 | Schema and site policy setting | done |
| 3 | `target_resolver` + tests 1–12 | done |
| 4 | Course default checkbox on the bank + tests 13–14 | done |
| 5 | Per-quiz target select | done |
| 6 | Event observers + tests 15–16 | done |
| 7 | Backup, restore, duplication + tests 21–22 | next |
| 8 | Propose the core change on MDL-86766 | |
| 9 | JS bridge, off by default | |
| 10 | `phpcs` / `phpdoc` / CI matrix | |

## Requirements

Moodle 5.1 or 5.2. CI runs both branches on their lowest supported PHP (8.2 and 8.3 respectively)
and on 8.4, against MariaDB, plus one PostgreSQL run.

## Support

Questions, bug reports and feature requests: please open an issue on [GitHub](https://github.com/tkorner/moodle-local_defaultqbank/issues).

If this plugin saves you time, you can buy me a coffee:

[![Support me on Ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/tkorner)

## Licence

GPL v3 or later.
