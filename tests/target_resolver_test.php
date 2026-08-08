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

// Unlike a class file loaded by core_component's autoloader, a test file is required by PHPUnit's
// own loader, which does not put $CFG in scope for us.
global $CFG;
require_once($CFG->dirroot . '/lib/questionlib.php');

/**
 * Tests for the question target resolver.
 *
 * Covers tests 1 to 12 of the specification's test plan.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(target_resolver::class)]
#[CoversClass(target::class)]
#[CoversClass(store::class)]
#[Group('local_defaultqbank')]
final class target_resolver_test extends \advanced_testcase {

    /** @var stdClass The course holding the quiz under test. */
    private stdClass $course;

    /** @var cm_info The quiz questions are being created from. */
    private cm_info $quizcm;

    /** @var cm_info A shared question bank in the same course. */
    private cm_info $bankcm;

    /** @var stdClass A user who is an editing teacher in $course. */
    private stdClass $teacher;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->quizcm = $this->get_cm($generator->create_module('quiz', ['course' => $this->course->id]));
        $this->bankcm = $this->get_cm(
            $generator->create_module('qbank', ['course' => $this->course->id, 'name' => 'Shared bank'])
        );

        $this->teacher = $generator->create_user();
        $generator->enrol_user($this->teacher->id, $this->course->id, 'editingteacher');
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
     * Designate a bank as the course default.
     *
     * Writes the row directly rather than through an API, because the API that sets it is step 4's
     * work and this class must not depend on it.
     *
     * The courseid column is a denormalisation of the bank's own course, so it is derived here
     * rather than passed in. A bank in another course reaches a quiz through the quiz override,
     * which is the only pointer that legitimately crosses courses.
     *
     * @param cm_info $bankcm the bank to designate
     * @param int|null $categoryid an optional category within the bank
     * @return void
     */
    private function set_course_default(cm_info $bankcm, ?int $categoryid = null): void {
        global $DB;
        $DB->insert_record(store::TABLE_BANK, (object) [
            'bankcmid' => $bankcm->id,
            'courseid' => $bankcm->course,
            'categoryid' => $categoryid,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Give the quiz under test an override.
     *
     * @param int|null $bankcmid the target bank, or null
     * @param int $useown 1 to pin the quiz to its own private bank
     * @param int|null $categoryid an optional category within the target bank
     * @return void
     */
    private function set_quiz_override(?int $bankcmid, int $useown = 0, ?int $categoryid = null): void {
        global $DB;
        $DB->insert_record(store::TABLE_QUIZ, (object) [
            'quizcmid' => $this->quizcm->id,
            'bankcmid' => $bankcmid,
            'categoryid' => $categoryid,
            'useown' => $useown,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Delete a course module, on either supported branch.
     *
     * course_delete_module() is deprecated in 5.2 in favour of the course format action
     * (MDL-86856), but cmactions::delete() does not exist in 5.1. formatactions::cm() is present on
     * both, so probing the returned object for the method is what keeps one test file green on
     * both branches.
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
     * The category the resolver should fall back to for a bank, creating it if it does not exist.
     *
     * @param cm_info $bankcm the bank
     * @return int question_categories.id
     */
    private function default_category_id(cm_info $bankcm): int {
        $category = question_get_default_category(module_context::instance($bankcm->id)->id, true);
        return (int) $category->id;
    }

    /**
     * Resolve for the quiz under test.
     *
     * @param string $sitepolicy the site policy to resolve under
     * @param int|null $userid the user, defaulting to the editing teacher
     * @return target|null
     */
    private function resolve(string $sitepolicy = policy::COURSE_DEFAULT, ?int $userid = null): ?target {
        return target_resolver::resolve_for_quiz($this->quizcm, $sitepolicy, $userid ?? $this->teacher->id);
    }

    /**
     * Test 1: with nothing configured the resolver has no opinion, under either policy.
     *
     * @return void
     */
    public function test_nothing_configured_resolves_to_null(): void {
        $this->assertNull($this->resolve(policy::OWN));
        $this->assertNull($this->resolve(policy::COURSE_DEFAULT));
    }

    /**
     * Test 2: the site policy gates the course default. This is what makes installing the plugin a
     * no-op, since the setting ships as policy::OWN.
     *
     * @return void
     */
    public function test_course_default_ignored_under_own_policy(): void {
        $this->set_course_default($this->bankcm);

        $this->assertNull($this->resolve(policy::OWN));
    }

    /**
     * Test 3: under the coursedefault policy, a designated bank is returned, with its default
     * category and its display name.
     *
     * @return void
     */
    public function test_course_default_resolves_under_coursedefault_policy(): void {
        $this->set_course_default($this->bankcm);

        $target = $this->resolve();

        $this->assertNotNull($target);
        $this->assertSame((int) $this->bankcm->id, $target->bankcmid);
        $this->assertSame($this->default_category_id($this->bankcm), $target->categoryid);
        $this->assertSame('Shared bank', $target->bankname);
        $this->assertSame(module_context::instance($this->bankcm->id)->id, $target->context->id);
    }

    /**
     * Test 4: a quiz override beats the course default.
     *
     * @return void
     */
    public function test_quiz_override_beats_course_default(): void {
        $otherbank = $this->get_cm(
            $this->getDataGenerator()->create_module('qbank', ['course' => $this->course->id, 'name' => 'Other bank'])
        );
        $this->set_course_default($this->bankcm);
        $this->set_quiz_override((int) $otherbank->id);

        $target = $this->resolve();

        $this->assertNotNull($target);
        $this->assertSame((int) $otherbank->id, $target->bankcmid);
        $this->assertSame('Other bank', $target->bankname);
    }

    /**
     * Test 5: useown is an explicit opt-out and beats the course default. Without it a teacher could
     * not keep a summative exam's questions private while the rest of the course shares a bank.
     *
     * @return void
     */
    public function test_useown_opts_out_of_the_course_default(): void {
        $this->set_course_default($this->bankcm);
        $this->set_quiz_override(null, useown: 1);

        $this->assertNull($this->resolve());
    }

    /**
     * Test 6, first half: when the overridden bank has been deleted, resolution falls through to the
     * course default rather than failing.
     *
     * @return void
     */
    public function test_deleted_override_bank_falls_through_to_course_default(): void {
        $deletedbank = $this->get_cm(
            $this->getDataGenerator()->create_module('qbank', ['course' => $this->course->id])
        );
        $this->set_course_default($this->bankcm);
        $this->set_quiz_override((int) $deletedbank->id);

        $this->delete_module($deletedbank);

        $target = $this->resolve();

        $this->assertNotNull($target);
        $this->assertSame((int) $this->bankcm->id, $target->bankcmid);
    }

    /**
     * Test 6, second half: with no further candidate behind it, a deleted bank resolves to null and
     * the caller keeps its own default.
     *
     * @return void
     */
    public function test_deleted_course_default_bank_falls_through_to_null(): void {
        $this->set_course_default($this->bankcm);

        $this->delete_module($this->bankcm);

        $this->assertNull($this->resolve());
    }

    /**
     * Test 7: a user without moodle/question:add on the target gets no opinion, so they are never
     * sent to a bank they cannot write to.
     *
     * @return void
     */
    public function test_user_without_question_add_falls_through(): void {
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->set_course_default($this->bankcm);

        $this->assertFalse(
            has_capability('moodle/question:add', module_context::instance($this->bankcm->id), $student->id)
        );
        $this->assertNull($this->resolve(userid: $student->id));
    }

    /**
     * Test 8: the capability is held only through a role assigned directly on the bank activity, in
     * a course the user is not enrolled in.
     *
     * This is the test that fails loudly against an implementation carrying a 4.x context-hierarchy
     * mental model, where bank access was inferred from the user's role in a course.
     *
     * @return void
     */
    public function test_capability_granted_by_role_on_the_bank_activity_alone(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $otherbank = $this->get_cm(
            $generator->create_module('qbank', ['course' => $othercourse->id, 'name' => 'Department bank'])
        );
        $bankcontext = module_context::instance($otherbank->id);

        // A role that exists only at module level, granting exactly one capability.
        $roleid = $generator->create_role();
        set_role_contextlevels($roleid, [CONTEXT_MODULE]);
        assign_capability('moodle/question:add', CAP_ALLOW, $roleid, $bankcontext->id, true);
        role_assign($roleid, $this->teacher->id, $bankcontext->id);
        accesslib_clear_all_caches_for_unit_testing();

        // The teacher has no role at all in the other course; the assignment on the activity is the
        // only thing granting access.
        $this->assertFalse(is_enrolled(\core\context\course::instance($othercourse->id), $this->teacher));

        $this->set_quiz_override((int) $otherbank->id);

        $target = $this->resolve();

        $this->assertNotNull($target);
        $this->assertSame((int) $otherbank->id, $target->bankcmid);
        $this->assertSame('Department bank', $target->bankname);
    }

    /**
     * Test 9: a configured category that has since been deleted falls back to the bank's default
     * category. The target still resolves; only the category changes.
     *
     * @return void
     */
    public function test_deleted_category_falls_back_to_the_banks_default_category(): void {
        global $DB;
        $bankcontext = module_context::instance($this->bankcm->id);
        $category = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question_category(['contextid' => $bankcontext->id]);
        $this->set_course_default($this->bankcm, categoryid: (int) $category->id);

        $DB->delete_records('question_categories', ['id' => $category->id]);

        $target = $this->resolve();

        $this->assertNotNull($target);
        $this->assertSame((int) $this->bankcm->id, $target->bankcmid);
        $this->assertNotSame((int) $category->id, $target->categoryid);
        $this->assertSame($this->default_category_id($this->bankcm), $target->categoryid);
    }

    /**
     * Test 10: a top category cannot hold questions, so it is rejected in favour of the bank's
     * default category.
     *
     * @return void
     */
    public function test_top_category_falls_back_to_the_banks_default_category(): void {
        $bankcontext = module_context::instance($this->bankcm->id);
        $topcategory = question_get_top_category($bankcontext->id, true);
        $this->assertSame(0, (int) $topcategory->parent);

        $this->set_course_default($this->bankcm, categoryid: (int) $topcategory->id);

        $target = $this->resolve();

        $this->assertNotNull($target);
        $this->assertNotSame((int) $topcategory->id, $target->categoryid);
        $this->assertSame($this->default_category_id($this->bankcm), $target->categoryid);
    }

    /**
     * Test 11: eligibility is decided by FEATURE_PUBLISHES_QUESTIONS, not by the module being a
     * mod_qbank. A module that does not declare it is not a valid target.
     *
     * @return void
     */
    public function test_module_not_publishing_questions_falls_through(): void {
        $otherquiz = $this->get_cm(
            $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id])
        );
        $this->assertEmpty(plugin_supports('mod', 'quiz', FEATURE_PUBLISHES_QUESTIONS));

        $this->set_course_default($otherquiz);

        $this->assertNull($this->resolve());
    }

    /**
     * Test 12: a bank in another course resolves when the capability is held there. The
     * shared-teaching-resources course created by the 5.0 upgrade is exactly this case.
     *
     * @return void
     */
    public function test_bank_in_another_course_resolves_when_capability_held(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $otherbank = $this->get_cm(
            $generator->create_module('qbank', ['course' => $othercourse->id, 'name' => 'Faculty bank'])
        );
        $generator->enrol_user($this->teacher->id, $othercourse->id, 'editingteacher');

        $this->set_quiz_override((int) $otherbank->id);

        $target = $this->resolve();

        $this->assertNotNull($target);
        $this->assertSame((int) $otherbank->id, $target->bankcmid);
        $this->assertSame('Faculty bank', $target->bankname);
    }

    /**
     * The site policy is a master switch, not merely a gate on the course default: under
     * policy::OWN even an explicit quiz-level override is ignored.
     *
     * The specification's section 4 lists the policy check last, which reads as though it only ever
     * applies when no candidate was found. Section 3.3 says the opposite in plain words -- under
     * 'own', "new questions go to the quiz's private bank" -- and that reading is the fail-safe one,
     * because it makes "zero behaviour change unless an administrator opts in" unconditional rather
     * than merely true of a site that happens to have no overrides stored. This test pins the
     * chosen reading so that changing it is a deliberate act.
     *
     * @return void
     */
    public function test_own_policy_also_suppresses_an_explicit_quiz_override(): void {
        $this->set_quiz_override((int) $this->bankcm->id);

        $this->assertNull($this->resolve(policy::OWN));
        $this->assertNotNull($this->resolve(policy::COURSE_DEFAULT));
    }

    /**
     * A bank pending deletion is not a valid target, matching how core excludes such modules from
     * every bank listing it builds.
     *
     * @return void
     */
    public function test_bank_pending_deletion_falls_through(): void {
        global $DB;
        $this->set_course_default($this->bankcm);

        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $this->bankcm->id]);
        rebuild_course_cache($this->course->id, true);

        $this->assertNull($this->resolve());
    }

    /**
     * A quiz override naming a bank the user cannot write to falls through to the course default,
     * rather than to nothing.
     *
     * @return void
     */
    public function test_override_without_capability_falls_through_to_course_default(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $unreachable = $this->get_cm(
            $generator->create_module('qbank', ['course' => $othercourse->id])
        );

        $this->set_course_default($this->bankcm);
        $this->set_quiz_override((int) $unreachable->id);

        $target = $this->resolve();

        $this->assertNotNull($target);
        $this->assertSame((int) $this->bankcm->id, $target->bankcmid);
    }
}
