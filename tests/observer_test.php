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

use cm_info;
use core\context\module as module_context;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/lib/questionlib.php');

/**
 * Tests that deleting things leaves no rows behind.
 *
 * Covers tests 15 and 16 of the specification's test plan.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(observer::class)]
#[Group('local_defaultqbank')]
final class observer_test extends \advanced_testcase {
    /** @var stdClass The course under test. */
    private stdClass $course;

    /** @var cm_info A quiz in that course. */
    private cm_info $quizcm;

    /** @var cm_info A shared bank in that course. */
    private cm_info $bankcm;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->quizcm = $this->get_cm($generator->create_module('quiz', ['course' => $this->course->id]));
        $this->bankcm = $this->get_cm($generator->create_module('qbank', ['course' => $this->course->id]));
    }

    /**
     * Turn a module record returned by the data generator into a cm_info.
     *
     * @param stdClass $module a record with a cmid property, as create_module() returns
     * @return cm_info
     */
    private function get_cm(stdClass $module): cm_info {
        return get_fast_modinfo($module->course)->get_cm($module->cmid);
    }

    /**
     * Delete a course module, on either supported branch.
     *
     * course_delete_module() is deprecated in 5.2 (MDL-86856) and cmactions::delete() does not
     * exist in 5.1. formatactions::cm() is on both.
     *
     * @param cm_info $cm the module to delete
     * @return void
     */
    private function delete_module(cm_info $cm): void {
        $actions = \core_courseformat\formatactions::cm($cm->course);
        if (method_exists($actions, 'delete')) {
            $actions->delete($cm->id);
        } else {
            course_delete_module($cm->id);
        }
    }

    /**
     * The number of rows this plugin holds, across both tables.
     *
     * @return int
     */
    private function row_count(): int {
        global $DB;
        return $DB->count_records(store::TABLE_BANK) + $DB->count_records(store::TABLE_QUIZ);
    }

    /**
     * Test 15: deleting a bank removes its course designation and every quiz override that named
     * it, while leaving unrelated overrides alone.
     *
     * @return void
     */
    public function test_deleting_a_bank_removes_the_designation_and_the_overrides(): void {
        $generator = $this->getDataGenerator();
        $otherquiz = $this->get_cm($generator->create_module('quiz', ['course' => $this->course->id]));
        $survivor = $this->get_cm($generator->create_module('quiz', ['course' => $this->course->id]));

        store::set_course_default((int) $this->bankcm->id, (int) $this->course->id);
        store::set_quiz_override((int) $this->quizcm->id, (int) $this->bankcm->id);
        store::set_quiz_override((int) $otherquiz->id, (int) $this->bankcm->id);
        store::set_quiz_override((int) $survivor->id, null, useown: true);

        $this->delete_module($this->bankcm);

        $this->assertNull(store::get_course_default((int) $this->course->id));
        $this->assertNull(store::get_quiz_override((int) $this->quizcm->id));
        $this->assertNull(store::get_quiz_override((int) $otherquiz->id));

        // A quiz pinned to its own bank never referenced the deleted one.
        $this->assertNotNull(store::get_quiz_override((int) $survivor->id));
    }

    /**
     * Deleting a quiz removes its override.
     *
     * @return void
     */
    public function test_deleting_a_quiz_removes_its_override(): void {
        store::set_course_default((int) $this->bankcm->id, (int) $this->course->id);
        store::set_quiz_override((int) $this->quizcm->id, (int) $this->bankcm->id);

        $this->delete_module($this->quizcm);

        $this->assertNull(store::get_quiz_override((int) $this->quizcm->id));
        // The bank it pointed at is untouched.
        $this->assertNotNull(store::get_course_default((int) $this->course->id));
    }

    /**
     * Test 16: deleting a course leaves nothing behind, for either table.
     *
     * This does not follow from the course module observer. remove_course_contents() deletes each
     * module inline and never triggers course_module_deleted, so if the course_deleted observer did
     * not sweep up the quiz rows itself they would survive their course.
     *
     * @return void
     */
    public function test_deleting_a_course_removes_everything_it_owned(): void {
        store::set_course_default((int) $this->bankcm->id, (int) $this->course->id);
        store::set_quiz_override((int) $this->quizcm->id, (int) $this->bankcm->id);
        $this->assertSame(2, $this->row_count());

        delete_course($this->course, false);

        $this->assertSame(0, $this->row_count());
    }

    /**
     * Deleting a course must not disturb another course's rows.
     *
     * The orphan sweep runs over the whole table, so this is the test that says it only removes
     * what is actually orphaned.
     *
     * @return void
     */
    public function test_deleting_a_course_leaves_other_courses_alone(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $otherbank = $this->get_cm($generator->create_module('qbank', ['course' => $othercourse->id]));
        $otherquiz = $this->get_cm($generator->create_module('quiz', ['course' => $othercourse->id]));

        store::set_course_default((int) $this->bankcm->id, (int) $this->course->id);
        store::set_quiz_override((int) $this->quizcm->id, (int) $this->bankcm->id);
        store::set_course_default((int) $otherbank->id, (int) $othercourse->id);
        store::set_quiz_override((int) $otherquiz->id, (int) $otherbank->id);

        delete_course($this->course, false);

        $this->assertSame(2, $this->row_count());
        $this->assertNotNull(store::get_course_default((int) $othercourse->id));
        $this->assertNotNull(store::get_quiz_override((int) $otherquiz->id));
    }

    /**
     * A quiz pinned to its own bank has no bankcmid, and must not be mistaken for an orphan.
     *
     * @return void
     */
    public function test_a_useown_row_is_not_treated_as_an_orphan(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $othercm = $this->get_cm($generator->create_module('qbank', ['course' => $othercourse->id]));

        store::set_quiz_override((int) $this->quizcm->id, null, useown: true);
        store::set_course_default((int) $othercm->id, (int) $othercourse->id);

        delete_course($othercourse, false);

        $override = store::get_quiz_override((int) $this->quizcm->id);
        $this->assertNotNull($override);
        $this->assertSame(1, (int) $override->useown);
    }

    /**
     * Deleting a stored category keeps the bank and forgets only the category, so the target falls
     * back to the bank's default category rather than disappearing.
     *
     * @return void
     */
    public function test_deleting_a_category_clears_the_pointer_but_keeps_the_bank(): void {
        $bankcontext = module_context::instance($this->bankcm->id);
        $category = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question_category(['contextid' => $bankcontext->id]);

        store::set_course_default((int) $this->bankcm->id, (int) $this->course->id, (int) $category->id);
        store::set_quiz_override((int) $this->quizcm->id, (int) $this->bankcm->id, categoryid: (int) $category->id);

        // Note that question_category_delete_safe() removes the row but triggers no event;
        // category_manager is what fires question_category_deleted, so that is the path worth
        // testing against.
        (new \core_question\category_manager())->delete_category((int) $category->id);

        $default = store::get_course_default((int) $this->course->id);
        $this->assertNotNull($default);
        $this->assertNull($default->categoryid);
        $this->assertSame((int) $this->bankcm->id, (int) $default->bankcmid);

        $override = store::get_quiz_override((int) $this->quizcm->id);
        $this->assertNotNull($override);
        $this->assertNull($override->categoryid);
    }
}
