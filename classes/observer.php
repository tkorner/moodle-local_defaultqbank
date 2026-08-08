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

use core\event\course_deleted;
use core\event\course_module_deleted;
use core\event\question_category_deleted;

/**
 * Keeps the plugin's tables free of pointers to things that no longer exist.
 *
 * These observers are tidiness, not safety. The guarantee that a stale pointer cannot send a
 * question somewhere wrong is {@see target_resolver}'s validation, which runs on every read; a row
 * surviving a deletion here would still resolve to nothing. What the observers buy is that the
 * tables do not accumulate rubbish, which is why the specification rules out a scheduled cleanup
 * task: correct observers plus read-time validation leave nothing for one to do.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {

    /**
     * Drop every reference to a course module that has been deleted.
     *
     * A deleted bank stops being any course's default and stops being any quiz's target. A quiz
     * whose target is deleted loses its whole override row rather than just the pointer, so that it
     * goes back to inheriting the course default -- which is what the resolver would do anyway.
     *
     * @param course_module_deleted $event the event
     * @return void
     */
    public static function course_module_deleted(course_module_deleted $event): void {
        global $DB;

        $cmid = (int) $event->objectid;

        $DB->delete_records(store::TABLE_BANK, ['bankcmid' => $cmid]);
        $DB->delete_records_select(
            store::TABLE_QUIZ,
            'quizcmid = :quizcmid OR bankcmid = :bankcmid',
            ['quizcmid' => $cmid, 'bankcmid' => $cmid]
        );
    }

    /**
     * Drop everything belonging to a course that has been deleted.
     *
     * This cannot lean on the course module observer above. remove_course_contents() deletes each
     * module inline -- calling the module's delete_instance, then deleting the course_modules row
     * directly (lib/moodlelib.php around line 4863) -- and never triggers course_module_deleted.
     * So the course delete has to sweep up the module-keyed rows itself.
     *
     * The bank table has a courseid to delete by. The quiz table does not, and by the time this
     * runs the course modules are already gone, so there is nothing left to join against. Hence the
     * orphan sweep: a row whose quiz or whose target bank no longer exists is meaningless whatever
     * deleted it.
     *
     * @param course_deleted $event the event
     * @return void
     */
    public static function course_deleted(course_deleted $event): void {
        global $DB;

        $DB->delete_records(store::TABLE_BANK, ['courseid' => (int) $event->objectid]);

        self::delete_orphaned_rows();
    }

    /**
     * Forget a category that has been deleted, keeping the bank it named.
     *
     * The bank is still a perfectly good target; only the category within it has gone. Clearing the
     * column rather than the row makes the target fall back to the bank's default category, which
     * is what the resolver does with an unusable category anyway.
     *
     * @param question_category_deleted $event the event
     * @return void
     */
    public static function question_category_deleted(question_category_deleted $event): void {
        global $DB;

        $categoryid = (int) $event->objectid;

        $DB->set_field(store::TABLE_BANK, 'categoryid', null, ['categoryid' => $categoryid]);
        $DB->set_field(store::TABLE_QUIZ, 'categoryid', null, ['categoryid' => $categoryid]);
    }

    /**
     * Delete rows pointing at course modules that no longer exist.
     *
     * @return void
     */
    private static function delete_orphaned_rows(): void {
        global $DB;

        $DB->delete_records_select(
            store::TABLE_BANK,
            'NOT EXISTS (SELECT 1 FROM {course_modules} cm WHERE cm.id = bankcmid)'
        );

        // A null bankcmid is a quiz pinned to its own bank, which is not an orphan.
        $DB->delete_records_select(
            store::TABLE_QUIZ,
            'NOT EXISTS (SELECT 1 FROM {course_modules} cm WHERE cm.id = quizcmid)
                 OR (bankcmid IS NOT NULL
                     AND NOT EXISTS (SELECT 1 FROM {course_modules} cm WHERE cm.id = bankcmid))'
        );
    }
}
