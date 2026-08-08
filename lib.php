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

/**
 * Callbacks extending the activity settings forms.
 *
 * These are plain lib.php callbacks rather than hooks because the module settings form dispatches
 * no hooks at all. core_course\hook\after_form_definition and its siblings belong to the course
 * settings form; see STEP0-verification-findings.md section 4. In core this file disappears
 * entirely: the elements become native ones in mod_qbank_mod_form and mod_quiz_mod_form.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_defaultqbank\store;

defined('MOODLE_INTERNAL') || die();

/**
 * The form field carrying the "this bank is the course default" checkbox.
 */
const LOCAL_DEFAULTQBANK_FIELD_DEFAULT = 'local_defaultqbank_default';

/**
 * Add the course-default checkbox to a question bank's settings form.
 *
 * This deliberately uses the definition_after_data callback rather than the standard_elements one.
 * mod_qbank_mod_form::definition() builds a minimal form and never calls
 * standard_coursemodule_elements(), which is where plugin_extend_coursemodule_standard_elements()
 * is invoked (course/moodleform_mod.php:669, inside the method starting at :504), so the
 * standard_elements callback never fires for a question bank. mod_qbank does not override
 * definition_after_data(), so moodleform_mod's implementation runs and reaches
 * plugin_extend_coursemodule_definition_after_data() at :326.
 *
 * @param moodleform_mod $formwrapper the form being built
 * @param MoodleQuickForm $mform the form itself
 * @return void
 */
function local_defaultqbank_coursemodule_definition_after_data($formwrapper, $mform): void {
    $current = $formwrapper->get_current();
    $modulename = $current->modulename ?? '';

    // Eligibility is the capability to publish questions, never "is this a mod_qbank". Other
    // modules may declare the same feature.
    if ($modulename === '' || !plugin_supports('mod', $modulename, FEATURE_PUBLISHES_QUESTIONS)) {
        return;
    }

    // definition_after_data() can run more than once for one form.
    if ($mform->elementExists(LOCAL_DEFAULTQBANK_FIELD_DEFAULT)) {
        return;
    }

    // The course context for a bank being created, the module context for one being edited. A
    // dedicated capability would add role-configuration burden for no gain: whoever may configure
    // the activity may say what it is for.
    if (!has_capability('moodle/course:manageactivities', $formwrapper->get_context())) {
        return;
    }

    $header = $mform->createElement(
        'header',
        'local_defaultqbank_header',
        get_string('bankheading', 'local_defaultqbank')
    );
    $checkbox = $mform->createElement(
        'advcheckbox',
        LOCAL_DEFAULTQBANK_FIELD_DEFAULT,
        get_string('bankdefault', 'local_defaultqbank'),
        get_string('bankdefault_label', 'local_defaultqbank')
    );

    // Appending would put the checkbox below the save buttons, because those are already in the
    // form by the time this callback runs.
    if ($mform->elementExists('buttonar')) {
        $mform->insertElementBefore($header, 'buttonar');
        $mform->insertElementBefore($checkbox, 'buttonar');
    } else {
        $mform->addElement($header);
        $mform->addElement($checkbox);
    }

    $mform->setType(LOCAL_DEFAULTQBANK_FIELD_DEFAULT, PARAM_BOOL);
    $mform->addHelpButton(LOCAL_DEFAULTQBANK_FIELD_DEFAULT, 'bankdefault', 'local_defaultqbank');

    $cm = $formwrapper->get_coursemodule();
    $isdefault = false;
    if ($cm) {
        // The checkbox asks about this bank's own course. The column is a denormalisation of the
        // bank's course, and this form is the only thing that writes it.
        $existing = store::get_course_default((int) $cm->course);
        $isdefault = $existing !== null && (int) $existing->bankcmid === (int) $cm->id;
    }

    // setDefault, not setValue: on a submitted form the value the user just chose has to win.
    $mform->setDefault(LOCAL_DEFAULTQBANK_FIELD_DEFAULT, $isdefault ? 1 : 0);
}

/**
 * Record, or withdraw, a bank's designation as its course's default.
 *
 * @param stdClass $moduleinfo the module that was just created or updated
 * @param stdClass $course the course it belongs to
 * @return stdClass the module info, unchanged
 */
function local_defaultqbank_coursemodule_edit_post_actions($moduleinfo, $course) {
    $modulename = $moduleinfo->modulename ?? '';
    if ($modulename === '' || !plugin_supports('mod', $modulename, FEATURE_PUBLISHES_QUESTIONS)) {
        return $moduleinfo;
    }

    // Absent rather than zero means the form never carried the checkbox -- the user could not see
    // it, so this is not an instruction to clear anything.
    if (!isset($moduleinfo->{LOCAL_DEFAULTQBANK_FIELD_DEFAULT})) {
        return $moduleinfo;
    }

    $cmid = (int) $moduleinfo->coursemodule;
    if (!has_capability('moodle/course:manageactivities', \core\context\module::instance($cmid))) {
        return $moduleinfo;
    }

    $wanted = !empty($moduleinfo->{LOCAL_DEFAULTQBANK_FIELD_DEFAULT});
    $existing = store::get_course_default((int) $course->id);
    $isdefault = $existing !== null && (int) $existing->bankcmid === $cmid;

    if ($wanted && !$isdefault) {
        $replaced = store::set_course_default($cmid, (int) $course->id);
        if ($replaced !== null) {
            local_defaultqbank_notify_default_replaced($replaced);
        }
    } else if (!$wanted && $isdefault) {
        store::unset_course_default($cmid);
    }

    return $moduleinfo;
}

/**
 * Tell the teacher which bank stopped being the course default.
 *
 * Ticking the box on a second bank is unambiguous, so this is not a validation error and the
 * change is not refused. But it silently demotes another bank, and that has to be visible.
 *
 * @param stdClass $replaced the row that was displaced
 * @return void
 */
function local_defaultqbank_notify_default_replaced(stdClass $replaced): void {
    $previouscm = get_coursemodule_from_id('', (int) $replaced->bankcmid, 0, false, IGNORE_MISSING);
    if ($previouscm === false) {
        // The bank it replaced has since been deleted; there is nothing useful to name.
        return;
    }

    \core\notification::add(
        get_string(
            'bankdefaultreplaced',
            'local_defaultqbank',
            format_string(
                $previouscm->name,
                true,
                ['context' => \core\context\module::instance((int) $replaced->bankcmid)]
            )
        ),
        \core\output\notification::NOTIFY_INFO
    );
}
