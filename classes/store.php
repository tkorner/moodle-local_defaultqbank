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
}
