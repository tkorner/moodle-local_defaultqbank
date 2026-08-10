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

use local_defaultqbank\store;

/**
 * Restore support for this plugin's two settings.
 *
 * The rule this class exists to enforce: **never write a pointer through an unmapped id.** A quiz
 * override names a course module in another activity's backup. If that activity did not come along
 * -- the quiz was restored on its own, or into a different course -- the id in the backup file
 * refers to a course module in the *source* installation. Writing it would point the restored quiz
 * at the source course's question bank, which means new questions written into a bank belonging to
 * someone else's course. That is an exam leak, not an untidy row. So an unmapped id means the
 * override is dropped and the quiz inherits its new course's default, which is always safe.
 *
 * Both settings are resolved in {@see self::after_restore_module()} rather than while processing the
 * XML, because the target bank is itself an activity and may be restored after the quiz that points
 * at it. restore_plan::execute_after_restore() (backup/util/plan/restore_plan.class.php:213) runs
 * every task's after_restore in a pass of its own once the whole plan has executed, so by then every
 * included course module has its mapping.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_defaultqbank_plugin extends restore_local_plugin {
    /** @var array|null The course-default row read from the backup, if there was one. */
    protected ?array $coursedefault = null;

    /** @var array|null The quiz override row read from the backup, if there was one. */
    protected ?array $quiztarget = null;

    /**
     * Declare the paths this plugin handles inside an activity's backup.
     *
     * @return restore_path_element[]
     */
    protected function define_module_plugin_structure() {
        return [
            new restore_path_element(
                'local_defaultqbank_coursedefault',
                $this->get_pathfor('/coursedefault')
            ),
            new restore_path_element(
                'local_defaultqbank_quiztarget',
                $this->get_pathfor('/quiztarget')
            ),
        ];
    }

    /**
     * Remember a restored bank's course-default designation.
     *
     * @param array|object $data the element's data
     * @return void
     */
    public function process_local_defaultqbank_coursedefault($data): void {
        $this->coursedefault = (array) $data;
    }

    /**
     * Remember a restored quiz's target-bank override.
     *
     * @param array|object $data the element's data
     * @return void
     */
    public function process_local_defaultqbank_quiztarget($data): void {
        $this->quiztarget = (array) $data;
    }

    /**
     * Write whatever survived mapping, once every activity in the plan has been restored.
     *
     * @return void
     */
    public function after_restore_module(): void {
        if ($this->coursedefault !== null) {
            $this->restore_course_default();
        }
        if ($this->quiztarget !== null) {
            $this->restore_quiz_target();
        }
    }

    /**
     * Reinstate a bank's designation as its course's default.
     *
     * Nothing is mapped here: the bank is the activity being restored, so its new course module id
     * and its new course both come from the restore target. That is the whole point of the course
     * default being a property of the bank -- a duplicated course cannot end up designating the
     * original course's bank, because there is no id to get wrong.
     *
     * @return void
     */
    protected function restore_course_default(): void {
        $bankcmid = (int) $this->task->get_moduleid();
        $courseid = (int) $this->task->get_courseid();

        // One default per course is a database constraint. When restoring into a course that already
        // has one, keep what is there and drop the incoming designation: the course as it stands is
        // more likely to be what its teachers want than whatever a backup file asserts, and the
        // alternative silently demotes a bank nobody asked about.
        $existing = store::get_course_default($courseid);
        if ($existing !== null) {
            return;
        }

        store::set_course_default($bankcmid, $courseid, $this->map_category($this->coursedefault));
    }

    /**
     * Reinstate a quiz's override, if its target came along.
     *
     * @return void
     */
    protected function restore_quiz_target(): void {
        $quizcmid = (int) $this->task->get_moduleid();

        // A quiz pinned to its own private bank carries no pointer at all, so there is nothing that
        // could fail to map and this survives every kind of restore.
        if (!empty($this->quiztarget['useown'])) {
            store::set_quiz_override($quizcmid, null, useown: true);
            return;
        }

        $oldbankcmid = (int) ($this->quiztarget['bankcmid'] ?? 0);
        if ($oldbankcmid === 0) {
            return;
        }

        $newbankcmid = $this->get_mappingid('course_module', $oldbankcmid);
        if (empty($newbankcmid)) {
            // The target bank is not in this restore. Drop the override; the quiz inherits its new
            // course's default. See the class comment for why this must not fall back to the id in
            // the backup file.
            return;
        }

        store::set_quiz_override(
            $quizcmid,
            (int) $newbankcmid,
            categoryid: $this->map_category($this->quiztarget)
        );
    }

    /**
     * Map a stored question category id, or forget it.
     *
     * A category that did not come along is not worth guessing at: the resolver falls back to the
     * bank's own default category, which is a correct place for a question to go.
     *
     * @param array $row the row read from the backup
     * @return int|null the new category id, or null
     */
    protected function map_category(array $row): ?int {
        $oldcategoryid = (int) ($row['categoryid'] ?? 0);
        if ($oldcategoryid === 0) {
            return null;
        }

        $newcategoryid = $this->get_mappingid('question_category', $oldcategoryid);

        return empty($newcategoryid) ? null : (int) $newcategoryid;
    }
}
