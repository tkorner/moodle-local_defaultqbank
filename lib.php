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

use local_defaultqbank\bank_menu;
use local_defaultqbank\store;

defined('MOODLE_INTERNAL') || die();

/**
 * The form field carrying the "this bank is the course default" checkbox.
 */
const LOCAL_DEFAULTQBANK_FIELD_DEFAULT = 'local_defaultqbank_default';

/**
 * The form field carrying a quiz's choice of target bank.
 */
const LOCAL_DEFAULTQBANK_FIELD_TARGET = 'local_defaultqbank_target';

/**
 * Extend an activity settings form.
 *
 * This deliberately uses the definition_after_data callback rather than the standard_elements one.
 * mod_qbank_mod_form::definition() builds a minimal form and never calls
 * standard_coursemodule_elements(), which is where plugin_extend_coursemodule_standard_elements()
 * is invoked (course/moodleform_mod.php:669, inside the method starting at :504), so the
 * standard_elements callback never fires for a question bank. Neither mod_qbank nor mod_quiz
 * overrides definition_after_data(), so moodleform_mod's implementation runs for both and reaches
 * plugin_extend_coursemodule_definition_after_data() at :326. One route serves both forms.
 *
 * @param moodleform_mod $formwrapper the form being built
 * @param MoodleQuickForm $mform the form itself
 * @return void
 */
function local_defaultqbank_coursemodule_definition_after_data($formwrapper, $mform): void {
    $modulename = $formwrapper->get_current()->modulename ?? '';
    if ($modulename === '') {
        return;
    }

    // Eligibility is the capability to publish questions, never "is this a mod_qbank". Other
    // modules may declare the same feature.
    if (plugin_supports('mod', $modulename, FEATURE_PUBLISHES_QUESTIONS)) {
        local_defaultqbank_add_bank_element($formwrapper, $mform);
    }

    // The quiz select, by contrast, really is quiz-specific: the resolver answers "where does a
    // question created from inside this quiz go", and only mod_quiz has that flow.
    if ($modulename === 'quiz') {
        local_defaultqbank_add_quiz_element($formwrapper, $mform);
    }
}

/**
 * Add the course-default checkbox to a question bank's settings form.
 *
 * @param moodleform_mod $formwrapper the form being built
 * @param MoodleQuickForm $mform the form itself
 * @return void
 */
function local_defaultqbank_add_bank_element($formwrapper, $mform): void {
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
 * Add the target-bank select to a quiz's settings form.
 *
 * @param moodleform_mod $formwrapper the form being built
 * @param MoodleQuickForm $mform the form itself
 * @return void
 */
function local_defaultqbank_add_quiz_element($formwrapper, $mform): void {
    if ($mform->elementExists(LOCAL_DEFAULTQBANK_FIELD_TARGET)) {
        return;
    }

    // mod/quiz:manage is already required to reach this form, so reaching it is the permission.
    $cm = $formwrapper->get_coursemodule();
    $course = $formwrapper->get_course();

    $override = $cm ? store::get_quiz_override((int) $cm->id) : null;
    $current = bank_menu::INHERIT;
    $currentbankcmid = null;
    if ($override !== null) {
        if (!empty($override->useown)) {
            $current = bank_menu::OWN;
        } else if (!empty($override->bankcmid)) {
            $currentbankcmid = (int) $override->bankcmid;
            $current = (string) $currentbankcmid;
        }
    }

    $menu = bank_menu::get_for_quiz($formwrapper->get_context(), (int) $course->id, $currentbankcmid);

    // A stored bank that is no longer selectable -- deleted, or the capability withdrawn -- is not
    // in the menu, so fall back to inheriting rather than showing a broken selection. Nothing is
    // written here; the row stays until the teacher saves.
    if (!isset($menu[$current])) {
        $current = bank_menu::INHERIT;
    }

    $header = $mform->createElement(
        'header',
        'local_defaultqbank_quizheader',
        get_string('quiztargetheading', 'local_defaultqbank')
    );
    $select = $mform->createElement(
        'select',
        LOCAL_DEFAULTQBANK_FIELD_TARGET,
        get_string('quiztarget', 'local_defaultqbank'),
        $menu
    );

    if ($mform->elementExists('buttonar')) {
        $mform->insertElementBefore($header, 'buttonar');
        $mform->insertElementBefore($select, 'buttonar');
    } else {
        $mform->addElement($header);
        $mform->addElement($select);
    }

    $mform->setType(LOCAL_DEFAULTQBANK_FIELD_TARGET, PARAM_ALPHANUMEXT);
    $mform->addHelpButton(LOCAL_DEFAULTQBANK_FIELD_TARGET, 'quiztarget', 'local_defaultqbank');
    $mform->setDefault(LOCAL_DEFAULTQBANK_FIELD_TARGET, $current);
}

/**
 * Record the settings this plugin added to an activity form.
 *
 * @param stdClass $moduleinfo the module that was just created or updated
 * @param stdClass $course the course it belongs to
 * @return stdClass the module info, unchanged
 */
function local_defaultqbank_coursemodule_edit_post_actions($moduleinfo, $course) {
    $modulename = $moduleinfo->modulename ?? '';
    if ($modulename === '') {
        return $moduleinfo;
    }

    if (plugin_supports('mod', $modulename, FEATURE_PUBLISHES_QUESTIONS)) {
        local_defaultqbank_save_bank_element($moduleinfo, $course);
    }

    if ($modulename === 'quiz') {
        local_defaultqbank_save_quiz_element($moduleinfo, $course);
    }

    return $moduleinfo;
}

/**
 * Record, or withdraw, a bank's designation as its course's default.
 *
 * @param stdClass $moduleinfo the bank that was just created or updated
 * @param stdClass $course the course it belongs to
 * @return void
 */
function local_defaultqbank_save_bank_element($moduleinfo, $course): void {
    // Absent rather than zero means the form never carried the checkbox -- the user could not see
    // it, so this is not an instruction to clear anything.
    if (!isset($moduleinfo->{LOCAL_DEFAULTQBANK_FIELD_DEFAULT})) {
        return;
    }

    $cmid = (int) $moduleinfo->coursemodule;
    if (!has_capability('moodle/course:manageactivities', \core\context\module::instance($cmid))) {
        return;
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
}

/**
 * Record a quiz's choice of target bank.
 *
 * @param stdClass $moduleinfo the quiz that was just created or updated
 * @param stdClass $course the course it belongs to
 * @return void
 */
function local_defaultqbank_save_quiz_element($moduleinfo, $course): void {
    if (!isset($moduleinfo->{LOCAL_DEFAULTQBANK_FIELD_TARGET})) {
        return;
    }

    $quizcmid = (int) $moduleinfo->coursemodule;
    $chosen = (string) $moduleinfo->{LOCAL_DEFAULTQBANK_FIELD_TARGET};

    if ($chosen === bank_menu::INHERIT) {
        store::clear_quiz_override($quizcmid);
        return;
    }

    if ($chosen === bank_menu::OWN) {
        store::set_quiz_override($quizcmid, null, useown: true);
        return;
    }

    // Rebuilding the menu is the check. Never write a pointer to a bank the user cannot add
    // questions to, whatever arrived in the request; an unrecognised value means inherit.
    $context = \core\context\module::instance($quizcmid);
    $menu = bank_menu::get_for_quiz($context, (int) $course->id, (int) $chosen);
    if (!isset($menu[$chosen])) {
        store::clear_quiz_override($quizcmid);
        return;
    }

    store::set_quiz_override($quizcmid, (int) $chosen);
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
