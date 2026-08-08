<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_defaultqbank;

use stdClass;

/**
 * Reads the plugin's two configuration tables.
 *
 * This class is the plugin's storage layer and, unlike {@see target_resolver}, it does not move to
 * core. There the same two facts are columns on mdl_qbank and mdl_quiz, so these two methods become
 * field reads on records the caller already has. Keeping every query in one small class is what
 * makes that substitution a local edit rather than a rewrite.
 *
 * Neither method validates anything. A stored row may point at a bank that has since been deleted
 * or that the user cannot write to; deciding that is {@see target_resolver}'s job, and it does it on
 * every read.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class store {

    /** @var string The table holding each course's default question bank. */
    public const TABLE_BANK = 'local_defaultqbank_bank';

    /** @var string The table holding per-quiz overrides. */
    public const TABLE_QUIZ = 'local_defaultqbank_quiz';

    /**
     * The bank a course has designated as its default target for new questions.
     *
     * At most one row can exist per course; the unique key on courseid guarantees it.
     *
     * @param int $courseid course.id
     * @return stdClass|null the row, or null if the course has designated no default bank
     */
    public static function get_course_default(int $courseid): ?stdClass {
        global $DB;
        $record = $DB->get_record(self::TABLE_BANK, ['courseid' => $courseid]);
        return $record ?: null;
    }

    /**
     * A quiz's override of its course's default.
     *
     * @param int $quizcmid course_modules.id of the quiz
     * @return stdClass|null the row, or null if the quiz has no override and simply inherits
     */
    public static function get_quiz_override(int $quizcmid): ?stdClass {
        global $DB;
        $record = $DB->get_record(self::TABLE_QUIZ, ['quizcmid' => $quizcmid]);
        return $record ?: null;
    }

    /**
     * Designate a bank as its course's default target for new questions.
     *
     * A course has exactly one default, so this displaces whatever held the position before. The
     * displaced row is returned rather than discarded, because the teacher has to be told which
     * bank they just replaced: their intent is unambiguous, but the consequence is not obvious.
     *
     * The whole substitution runs in one transaction. The unique key on courseid means a
     * half-applied change would not merely be untidy, it would fail.
     *
     * @param int $bankcmid course_modules.id of the bank to designate
     * @param int $courseid course.id the bank is the default for; this is the bank's own course,
     *      which is what makes the column a safe denormalisation
     * @param int|null $categoryid an optional category within the bank
     * @return stdClass|null the row this replaced, or null if there was nothing to replace or the
     *      bank already held the position
     */
    public static function set_course_default(int $bankcmid, int $courseid, ?int $categoryid = null): ?stdClass {
        global $DB, $USER;

        $transaction = $DB->start_delegated_transaction();

        $previous = $DB->get_record(self::TABLE_BANK, ['courseid' => $courseid]);
        $alreadydefault = $previous !== false && (int) $previous->bankcmid === $bankcmid;

        // A bank can only ever be the default for one course, so clear any other claim on it before
        // taking the position here.
        $DB->delete_records(self::TABLE_BANK, ['bankcmid' => $bankcmid]);
        if ($previous !== false) {
            $DB->delete_records(self::TABLE_BANK, ['id' => $previous->id]);
        }

        $now = time();
        $DB->insert_record(self::TABLE_BANK, (object) [
            'bankcmid' => $bankcmid,
            'courseid' => $courseid,
            'categoryid' => $categoryid,
            'usermodified' => (int) $USER->id,
            'timecreated' => $alreadydefault ? (int) $previous->timecreated : $now,
            'timemodified' => $now,
        ]);

        $transaction->allow_commit();

        return ($previous !== false && !$alreadydefault) ? $previous : null;
    }

    /**
     * Withdraw a bank's designation as a course default.
     *
     * @param int $bankcmid course_modules.id of the bank
     * @return void
     */
    public static function unset_course_default(int $bankcmid): void {
        global $DB;
        $DB->delete_records(self::TABLE_BANK, ['bankcmid' => $bankcmid]);
    }

    /**
     * Point a quiz at a bank, or pin it to its own private bank.
     *
     * @param int $quizcmid course_modules.id of the quiz
     * @param int|null $bankcmid course_modules.id of the target bank, or null when pinning to own
     * @param bool $useown true to explicitly opt out of the course default
     * @param int|null $categoryid an optional category within the target bank
     * @return void
     */
    public static function set_quiz_override(
        int $quizcmid,
        ?int $bankcmid,
        bool $useown = false,
        ?int $categoryid = null,
    ): void {
        global $DB, $USER;

        $now = time();
        $existing = $DB->get_record(self::TABLE_QUIZ, ['quizcmid' => $quizcmid]);

        $record = (object) [
            'quizcmid' => $quizcmid,
            'bankcmid' => $bankcmid,
            'categoryid' => $categoryid,
            'useown' => $useown ? 1 : 0,
            'usermodified' => (int) $USER->id,
            'timemodified' => $now,
        ];

        if ($existing !== false) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE_QUIZ, $record);
            return;
        }

        $record->timecreated = $now;
        $DB->insert_record(self::TABLE_QUIZ, $record);
    }

    /**
     * Remove a quiz's override, so that it inherits its course's default again.
     *
     * Deleting the row rather than blanking it is what keeps "inherits" and "explicitly opted out"
     * distinguishable; the latter is a row with useown = 1.
     *
     * @param int $quizcmid course_modules.id of the quiz
     * @return void
     */
    public static function clear_quiz_override(int $quizcmid): void {
        global $DB;
        $DB->delete_records(self::TABLE_QUIZ, ['quizcmid' => $quizcmid]);
    }
}
