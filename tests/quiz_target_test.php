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
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/defaultqbank/lib.php');

/**
 * Tests for the per-quiz choice of target question bank.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(bank_menu::class)]
#[CoversClass(store::class)]
#[CoversFunction('local_defaultqbank_add_quiz_element')]
#[CoversFunction('local_defaultqbank_save_quiz_element')]
#[CoversFunction('local_defaultqbank_coursemodule_edit_post_actions')]
#[Group('local_defaultqbank')]
final class quiz_target_test extends \advanced_testcase {

    /** @var stdClass The course under test. */
    private stdClass $course;

    /** @var cm_info The quiz under test. */
    private cm_info $quizcm;

    /** @var cm_info A shared bank in the same course. */
    private cm_info $bankcm;

    /** @var stdClass An editing teacher in that course. */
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
        $this->setUser($this->teacher);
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
     * The menu offered for the quiz under test.
     *
     * @param int|null $currentbankcmid the bank the quiz currently points at, if any
     * @return array<string, string>
     */
    private function menu(?int $currentbankcmid = null): array {
        return bank_menu::get_for_quiz(
            module_context::instance($this->quizcm->id),
            (int) $this->course->id,
            $currentbankcmid
        );
    }

    /**
     * Run the save callback as the quiz settings form would.
     *
     * @param string $chosen the submitted menu value
     * @return void
     */
    private function save(string $chosen): void {
        $moduleinfo = (object) [
            'modulename' => 'quiz',
            'coursemodule' => $this->quizcm->id,
            'course' => $this->course->id,
            LOCAL_DEFAULTQBANK_FIELD_TARGET => $chosen,
        ];
        local_defaultqbank_coursemodule_edit_post_actions($moduleinfo, $this->course);
    }

    /**
     * The menu always offers inheriting and opting out, and lists the course's shared banks.
     *
     * @return void
     */
    public function test_menu_lists_inherit_own_and_the_courses_banks(): void {
        $menu = $this->menu();

        $this->assertArrayHasKey(bank_menu::INHERIT, $menu);
        $this->assertArrayHasKey(bank_menu::OWN, $menu);
        $this->assertArrayHasKey((string) $this->bankcm->id, $menu);
        $this->assertSame('Shared bank', $menu[(string) $this->bankcm->id]);

        // Inherit and own come first, in that order.
        $this->assertSame([bank_menu::INHERIT, bank_menu::OWN], array_slice(array_keys($menu), 0, 2));
    }

    /**
     * The inherit option names the course default, because "Course default" alone does not tell a
     * teacher where their questions will land.
     *
     * @return void
     */
    public function test_inherit_option_names_the_course_default(): void {
        $this->assertStringContainsString('none', $this->menu()[bank_menu::INHERIT]);

        store::set_course_default((int) $this->bankcm->id, (int) $this->course->id);

        $this->assertStringContainsString('Shared bank', $this->menu()[bank_menu::INHERIT]);
    }

    /**
     * A bank the user cannot add questions to is not offered.
     *
     * @return void
     */
    public function test_menu_is_filtered_by_capability(): void {
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->course->id, 'student');
        $this->setUser($student);

        $this->assertArrayNotHasKey((string) $this->bankcm->id, $this->menu());
    }

    /**
     * The quiz's own private bank is not offered as a bank to point at: it is what the "own"
     * option means, and it does not publish questions.
     *
     * @return void
     */
    public function test_menu_does_not_offer_the_quiz_itself(): void {
        $this->assertArrayNotHasKey((string) $this->quizcm->id, $this->menu());
    }

    /**
     * A bank in another course is not offered merely for existing. The shared-teaching-resources
     * case reaches the menu through the recently-used list or through already being selected.
     *
     * @return void
     */
    public function test_menu_excludes_an_unrelated_course_by_default(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $otherbank = $this->get_cm(
            $generator->create_module('qbank', ['course' => $othercourse->id, 'name' => 'Faculty bank'])
        );
        $generator->enrol_user($this->teacher->id, $othercourse->id, 'editingteacher');

        $this->assertArrayNotHasKey((string) $otherbank->id, $this->menu());
    }

    /**
     * The bank a quiz already points at stays in the menu even when it is outside the course and
     * not recently used. Otherwise opening the form and pressing save would discard the setting.
     *
     * @return void
     */
    public function test_menu_keeps_the_currently_selected_bank(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $otherbank = $this->get_cm(
            $generator->create_module('qbank', ['course' => $othercourse->id, 'name' => 'Faculty bank'])
        );
        $generator->enrol_user($this->teacher->id, $othercourse->id, 'editingteacher');

        $menu = $this->menu((int) $otherbank->id);

        $this->assertArrayHasKey((string) $otherbank->id, $menu);
        // Named with its course, since a bare bank name from elsewhere does not identify it.
        $this->assertStringContainsString('Faculty bank', $menu[(string) $otherbank->id]);
        $this->assertStringContainsString(
            $othercourse->shortname,
            $menu[(string) $otherbank->id]
        );
    }

    /**
     * A currently-selected bank the user may no longer write to is not resurrected into the menu.
     *
     * @return void
     */
    public function test_menu_drops_a_selected_bank_the_user_cannot_write_to(): void {
        $generator = $this->getDataGenerator();
        $othercourse = $generator->create_course();
        $otherbank = $this->get_cm(
            $generator->create_module('qbank', ['course' => $othercourse->id])
        );

        $this->assertArrayNotHasKey((string) $otherbank->id, $this->menu((int) $otherbank->id));
    }

    /**
     * Saving each of the three kinds of choice stores the right thing.
     *
     * @return void
     */
    public function test_saving_stores_the_choice(): void {
        $this->save((string) $this->bankcm->id);
        $override = store::get_quiz_override((int) $this->quizcm->id);
        $this->assertNotNull($override);
        $this->assertSame((int) $this->bankcm->id, (int) $override->bankcmid);
        $this->assertSame(0, (int) $override->useown);

        $this->save(bank_menu::OWN);
        $override = store::get_quiz_override((int) $this->quizcm->id);
        $this->assertNotNull($override);
        $this->assertNull($override->bankcmid);
        $this->assertSame(1, (int) $override->useown);

        // Inheriting is the absence of a row, which is what keeps it distinguishable from opting
        // out.
        $this->save(bank_menu::INHERIT);
        $this->assertNull(store::get_quiz_override((int) $this->quizcm->id));
    }

    /**
     * The three choices produce the resolution the specification describes.
     *
     * @return void
     */
    public function test_the_stored_choice_drives_resolution(): void {
        $otherbank = $this->get_cm(
            $this->getDataGenerator()->create_module('qbank', ['course' => $this->course->id, 'name' => 'Other bank'])
        );
        store::set_course_default((int) $this->bankcm->id, (int) $this->course->id);

        $resolve = fn() => target_resolver::resolve_for_quiz(
            $this->quizcm,
            policy::COURSE_DEFAULT,
            (int) $this->teacher->id
        );

        $this->save(bank_menu::INHERIT);
        $this->assertSame((int) $this->bankcm->id, $resolve()->bankcmid);

        $this->save((string) $otherbank->id);
        $this->assertSame((int) $otherbank->id, $resolve()->bankcmid);

        $this->save(bank_menu::OWN);
        $this->assertNull($resolve());
    }

    /**
     * A bank id that was never offered is never written, whatever arrives in the request.
     *
     * @return void
     */
    public function test_a_bank_the_user_cannot_write_to_is_never_stored(): void {
        $othercourse = $this->getDataGenerator()->create_course();
        $unreachable = $this->get_cm(
            $this->getDataGenerator()->create_module('qbank', ['course' => $othercourse->id])
        );

        $this->save((string) $unreachable->id);

        $this->assertNull(store::get_quiz_override((int) $this->quizcm->id));
    }

    /**
     * A value that is not a menu key at all is treated as inheriting, not stored.
     *
     * @return void
     */
    public function test_an_unrecognised_value_falls_back_to_inheriting(): void {
        $this->save((string) $this->bankcm->id);

        $this->save('999999999');

        $this->assertNull(store::get_quiz_override((int) $this->quizcm->id));
    }

    /**
     * The select reaches the real quiz settings form, above the save buttons, carrying the stored
     * choice.
     *
     * mod_quiz_mod_form does call standard_coursemodule_elements(), unlike mod_qbank_mod_form, but
     * the plugin uses the definition_after_data route for both so there is one path to reason
     * about. This test is what says that route still works for the quiz.
     *
     * @return void
     */
    public function test_the_select_is_added_to_the_real_quiz_form(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/quiz/mod_form.php');

        $this->setAdminUser();
        $PAGE->set_course($this->course);
        store::set_quiz_override((int) $this->quizcm->id, (int) $this->bankcm->id);

        $cmrecord = get_coursemodule_from_id('quiz', $this->quizcm->id, 0, false, MUST_EXIST);
        [$cmrecord, , , $data, $cw] = get_moduleinfo_data($cmrecord, $this->course);
        $data->update = $cmrecord->id;

        $form = new \mod_quiz_mod_form($data, $cw->section, $cmrecord, $this->course);
        $form->definition_after_data();

        $property = new \ReflectionProperty(\moodleform::class, '_form');
        $mform = $property->getValue($form);

        $this->assertTrue($mform->elementExists(LOCAL_DEFAULTQBANK_FIELD_TARGET));
        $this->assertSame(
            (string) $this->bankcm->id,
            (string) $mform->getElementValue(LOCAL_DEFAULTQBANK_FIELD_TARGET)[0]
        );

        $names = array_map(static fn($element) => $element->getName(), $mform->_elements);
        $this->assertLessThan(
            array_search('buttonar', $names, true),
            array_search(LOCAL_DEFAULTQBANK_FIELD_TARGET, $names, true)
        );
    }
}
