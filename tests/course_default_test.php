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
use MoodleQuickForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/local/defaultqbank/lib.php');

/**
 * Tests for designating a course's default question bank.
 *
 * Covers tests 13 and 14 of the specification's test plan, and the form and save callbacks that
 * put the designation in a teacher's hands.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(store::class)]
#[CoversFunction('local_defaultqbank_coursemodule_definition_after_data')]
#[CoversFunction('local_defaultqbank_coursemodule_edit_post_actions')]
#[CoversFunction('local_defaultqbank_notify_default_replaced')]
#[Group('local_defaultqbank')]
final class course_default_test extends \advanced_testcase {
    /** @var stdClass The course under test. */
    private stdClass $course;

    /** @var cm_info The first question bank in that course. */
    private cm_info $firstbank;

    /** @var cm_info The second question bank in that course. */
    private cm_info $secondbank;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->firstbank = $this->get_cm(
            $generator->create_module('qbank', ['course' => $this->course->id, 'name' => 'First bank'])
        );
        $this->secondbank = $this->get_cm(
            $generator->create_module('qbank', ['course' => $this->course->id, 'name' => 'Second bank'])
        );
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
     * Run the save callback as the activity settings form would.
     *
     * @param cm_info $bankcm the bank being saved
     * @param int|null $isdefault 1 or 0 for a ticked or unticked checkbox, null to omit the field
     *      entirely, as happens when the user was never shown it
     * @return void
     */
    private function save(cm_info $bankcm, ?int $isdefault): void {
        $moduleinfo = (object) [
            'modulename' => $bankcm->modname,
            'coursemodule' => $bankcm->id,
            'course' => $bankcm->course,
        ];
        if ($isdefault !== null) {
            $moduleinfo->{LOCAL_DEFAULTQBANK_FIELD_DEFAULT} = $isdefault;
        }
        $course = get_course($bankcm->course);

        $returned = local_defaultqbank_coursemodule_edit_post_actions($moduleinfo, $course);

        // The dispatcher assigns the return value back over $moduleinfo, so a callback that returns
        // nothing destroys the module info for every callback after it.
        $this->assertSame($moduleinfo, $returned);
    }

    /**
     * Build the real mod_qbank settings form for a bank and return its MoodleQuickForm.
     *
     * @param cm_info $bankcm the bank to edit
     * @return MoodleQuickForm
     */
    private function build_bank_form(cm_info $bankcm): MoodleQuickForm {
        global $CFG;
        require_once($CFG->dirroot . '/mod/qbank/mod_form.php');

        $course = get_course($bankcm->course);
        $cmrecord = get_coursemodule_from_id('qbank', $bankcm->id, 0, false, MUST_EXIST);
        [$cmrecord, , , $data, $cw] = get_moduleinfo_data($cmrecord, $course);

        // The moodleform_mod::definition_after_data() implementation resolves the course module
        // against the global $COURSE, which modedit.php has set via require_login() by the time it
        // builds the form. Without this the form throws "Invalid course module ID" on a valid cmid.
        // Building a form initialises the page theme, after which the course can no longer be
        // changed, so only set it when it is not already right.
        global $PAGE;
        if ((int) $PAGE->course->id !== (int) $course->id) {
            $PAGE->set_course($course);
        }

        // This is what modedit.php sets alongside the data from get_moduleinfo_data().
        $data->update = $cmrecord->id;

        $form = new \mod_qbank_mod_form($data, $cw->section, $cmrecord, $course);
        // Normally formslib calls this from display() and is_validated(); neither is reachable
        // here.
        $form->definition_after_data();

        // There is no getter for moodleform's MoodleQuickForm. Reading the property is the only
        // way to assert against the form core would actually render.
        $property = new ReflectionProperty(\moodleform::class, '_form');
        return $property->getValue($form);
    }

    /**
     * Test 13: designating a second bank moves the designation, leaving exactly one default.
     *
     * @return void
     */
    public function test_designating_a_second_bank_clears_the_first(): void {
        global $DB;

        store::set_course_default((int) $this->firstbank->id, (int) $this->course->id);
        $replaced = store::set_course_default((int) $this->secondbank->id, (int) $this->course->id);

        $this->assertNotNull($replaced);
        $this->assertSame((int) $this->firstbank->id, (int) $replaced->bankcmid);

        $this->assertSame(1, $DB->count_records(store::TABLE_BANK, ['courseid' => $this->course->id]));
        $this->assertSame(
            (int) $this->secondbank->id,
            (int) store::get_course_default((int) $this->course->id)->bankcmid
        );
    }

    /**
     * Test 14: one default per course is a database constraint, not an application convention. An
     * insert that bypasses the API entirely still fails.
     *
     * @return void
     */
    public function test_one_default_per_course_is_enforced_by_the_database(): void {
        global $DB;

        store::set_course_default((int) $this->firstbank->id, (int) $this->course->id);

        $this->expectException(\dml_write_exception::class);
        $DB->insert_record(store::TABLE_BANK, (object) [
            'bankcmid' => $this->secondbank->id,
            'courseid' => $this->course->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * A bank can only be the default for one course, so that is a database constraint too.
     *
     * @return void
     */
    public function test_one_course_per_bank_is_enforced_by_the_database(): void {
        global $DB;

        store::set_course_default((int) $this->firstbank->id, (int) $this->course->id);
        $othercourse = $this->getDataGenerator()->create_course();

        $this->expectException(\dml_write_exception::class);
        $DB->insert_record(store::TABLE_BANK, (object) [
            'bankcmid' => $this->firstbank->id,
            'courseid' => $othercourse->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Re-designating the bank that already holds the position is not a replacement, so there is
     * nothing to report to the teacher and the original timestamp survives.
     *
     * @return void
     */
    public function test_redesignating_the_same_bank_replaces_nothing(): void {
        $first = store::set_course_default((int) $this->firstbank->id, (int) $this->course->id);
        $created = (int) store::get_course_default((int) $this->course->id)->timecreated;

        $again = store::set_course_default((int) $this->firstbank->id, (int) $this->course->id);

        $this->assertNull($first);
        $this->assertNull($again);
        $this->assertSame($created, (int) store::get_course_default((int) $this->course->id)->timecreated);
    }

    /**
     * Withdrawing the designation leaves the course with no default.
     *
     * @return void
     */
    public function test_unset_course_default_removes_the_row(): void {
        store::set_course_default((int) $this->firstbank->id, (int) $this->course->id);

        store::unset_course_default((int) $this->firstbank->id);

        $this->assertNull(store::get_course_default((int) $this->course->id));
    }

    /**
     * The checkbox reaches the real mod_qbank settings form.
     *
     * mod_qbank_mod_form::definition() builds a minimal form and never calls
     * standard_coursemodule_elements(), so the coursemodule_standard_elements callback the
     * specification names in section 7.1 never fires for a question bank. This test exists to fail
     * if the definition_after_data route the plugin uses instead ever stops working.
     *
     * @return void
     */
    public function test_the_checkbox_is_added_to_the_real_qbank_form(): void {
        $mform = $this->build_bank_form($this->firstbank);

        $this->assertTrue($mform->elementExists(LOCAL_DEFAULTQBANK_FIELD_DEFAULT));
        $this->assertSame(0, (int) $mform->getElementValue(LOCAL_DEFAULTQBANK_FIELD_DEFAULT));

        // It has to sit above the save buttons, not below them.
        $names = array_map(static fn($element) => $element->getName(), $mform->_elements);
        $this->assertLessThan(
            array_search('buttonar', $names, true),
            array_search(LOCAL_DEFAULTQBANK_FIELD_DEFAULT, $names, true)
        );
    }

    /**
     * A ticked checkbox survives a round trip through the real form.
     *
     * This is the assertion the rest of the form work rests on. The element is added in
     * definition_after_data, which formslib runs only after it has already processed the
     * submission, so that its submitted value is still exported is a property of QuickForm --
     * addElement() replays _submitValues onto the new element -- rather than something obvious.
     * If that ever changes, every setting this plugin adds silently stops saving.
     *
     * @return void
     */
    public function test_a_ticked_checkbox_survives_a_round_trip_through_the_real_form(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/mod/qbank/mod_form.php');

        $PAGE->set_course($this->course);

        $cmrecord = get_coursemodule_from_id('qbank', $this->firstbank->id, 0, false, MUST_EXIST);
        [$cmrecord, , , $data, $cw] = get_moduleinfo_data($cmrecord, $this->course);
        $data->update = $cmrecord->id;

        $submitted = (array) $data;
        $submitted[LOCAL_DEFAULTQBANK_FIELD_DEFAULT] = 1;
        \mod_qbank_mod_form::mock_submit($submitted);

        $form = new \mod_qbank_mod_form($data, $cw->section, $cmrecord, $this->course);
        $fromform = $form->get_data();

        $this->assertNotNull($fromform);
        $this->assertSame(1, (int) $fromform->{LOCAL_DEFAULTQBANK_FIELD_DEFAULT});
    }

    /**
     * The form shows the designation a bank already holds.
     *
     * @return void
     */
    public function test_the_checkbox_reflects_an_existing_designation(): void {
        store::set_course_default((int) $this->firstbank->id, (int) $this->course->id);

        $this->assertSame(
            1,
            (int) $this->build_bank_form($this->firstbank)->getElementValue(LOCAL_DEFAULTQBANK_FIELD_DEFAULT)
        );
        $this->assertSame(
            0,
            (int) $this->build_bank_form($this->secondbank)->getElementValue(LOCAL_DEFAULTQBANK_FIELD_DEFAULT)
        );
    }

    /**
     * Saving the form with the box ticked designates the bank; unticking it withdraws that.
     *
     * @return void
     */
    public function test_saving_the_form_designates_and_withdraws(): void {
        $this->save($this->firstbank, 1);
        $this->assertSame(
            (int) $this->firstbank->id,
            (int) store::get_course_default((int) $this->course->id)->bankcmid
        );

        $this->save($this->firstbank, 0);
        $this->assertNull(store::get_course_default((int) $this->course->id));
    }

    /**
     * Saving a second bank with the box ticked moves the designation and says which bank lost it.
     * The teacher's intent is unambiguous, so this is not refused, but it must not be silent.
     *
     * @return void
     */
    public function test_saving_a_second_bank_notifies_which_one_was_replaced(): void {
        $this->save($this->firstbank, 1);
        \core\notification::fetch();

        $this->save($this->secondbank, 1);

        $notifications = \core\notification::fetch();
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('First bank', $notifications[0]->get_message());
        $this->assertSame(
            (int) $this->secondbank->id,
            (int) store::get_course_default((int) $this->course->id)->bankcmid
        );
    }

    /**
     * Withdrawing a designation the bank does not hold must not disturb the bank that does.
     *
     * @return void
     */
    public function test_unticking_a_bank_that_is_not_the_default_changes_nothing(): void {
        $this->save($this->firstbank, 1);

        $this->save($this->secondbank, 0);

        $this->assertSame(
            (int) $this->firstbank->id,
            (int) store::get_course_default((int) $this->course->id)->bankcmid
        );
    }

    /**
     * A form that never carried the checkbox is not an instruction to clear the designation.
     *
     * @return void
     */
    public function test_an_absent_field_leaves_the_designation_alone(): void {
        $this->save($this->firstbank, 1);

        $this->save($this->firstbank, null);

        $this->assertSame(
            (int) $this->firstbank->id,
            (int) store::get_course_default((int) $this->course->id)->bankcmid
        );
    }

    /**
     * A module that does not publish questions is never a candidate, whatever it posts.
     *
     * @return void
     */
    public function test_a_module_that_does_not_publish_questions_is_ignored(): void {
        $quizcm = $this->get_cm(
            $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id])
        );

        $this->save($quizcm, 1);

        $this->assertNull(store::get_course_default((int) $this->course->id));
    }
}
