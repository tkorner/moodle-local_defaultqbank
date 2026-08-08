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

use core\context;
use core\context\module as module_context;
use core_question\local\bank\question_bank_helper;

defined('MOODLE_INTERNAL') || die();

/**
 * Builds the list of banks a quiz may be pointed at.
 *
 * Everything here goes through question_bank_helper. Hand-rolled SQL over course_modules would
 * duplicate the helper's module-eligibility and capability logic and drift from it.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bank_menu {

    /** @var string Menu value meaning "whatever the course says". */
    public const INHERIT = 'inherit';

    /** @var string Menu value meaning "this quiz's own private bank, whatever the course says". */
    public const OWN = 'own';

    /** @var string[] The capability a user must hold on a bank for it to be offered. */
    private const REQUIRED_CAPABILITY = ['moodle/question:add'];

    /**
     * The options to offer in a quiz's target-bank select.
     *
     * @param context $filtercontext the context to format bank names in, normally the quiz's
     * @param int $courseid the quiz's course
     * @param int|null $currentbankcmid the bank the quiz currently points at, if any
     * @return array<string, string> menu value => label, suitable for addElement('select', ...)
     */
    public static function get_for_quiz(context $filtercontext, int $courseid, ?int $currentbankcmid = null): array {
        $menu = [
            self::INHERIT => self::get_inherit_label($courseid),
            self::OWN => get_string('quiztargetown', 'local_defaultqbank'),
        ];

        foreach (self::get_selectable_banks($filtercontext, $courseid, $currentbankcmid) as $cminfo) {
            $menu[(string) $cminfo->id] = self::get_bank_label($cminfo, $courseid, $filtercontext);
        }

        return $menu;
    }

    /**
     * The label for the "inherit" option, naming the course default where there is one.
     *
     * Naming it matters: "Course default" alone tells a teacher nothing about where their questions
     * will actually land.
     *
     * @param int $courseid the quiz's course
     * @return string
     */
    private static function get_inherit_label(int $courseid): string {
        $coursedefault = store::get_course_default($courseid);
        if ($coursedefault !== null) {
            $bankcm = get_coursemodule_from_id('', (int) $coursedefault->bankcmid, 0, false, IGNORE_MISSING);
            if ($bankcm !== false) {
                return get_string(
                    'quiztargetinherit',
                    'local_defaultqbank',
                    format_string(
                        $bankcm->name,
                        true,
                        ['context' => module_context::instance((int) $coursedefault->bankcmid)]
                    )
                );
            }
        }

        return get_string('quiztargetinheritnone', 'local_defaultqbank');
    }

    /**
     * The banks this user may add questions to and may therefore choose.
     *
     * Scoped to this course plus the user's recently used banks, which is how core's own bank
     * switcher scopes the same question. The helper filters by capability in PHP, one context at a
     * time, so an unscoped call would walk every shared bank on the site.
     *
     * The bank the quiz already points at is always included, even when it falls outside both sets.
     * Otherwise opening the settings form and pressing save would silently discard the setting.
     *
     * @param context $filtercontext the context to format names in
     * @param int $courseid the quiz's course
     * @param int|null $currentbankcmid the bank the quiz currently points at, if any
     * @return \cm_info[] keyed by course module id
     */
    private static function get_selectable_banks(
        context $filtercontext,
        int $courseid,
        ?int $currentbankcmid,
    ): array {
        global $USER;

        $found = array_merge(
            question_bank_helper::get_activity_instances_with_shareable_questions(
                incourseids: [$courseid],
                havingcap: self::REQUIRED_CAPABILITY,
                filtercontext: $filtercontext,
            ),
            question_bank_helper::get_recently_used_open_banks(
                (int) $USER->id,
                notincourseid: $courseid,
                filtercontext: $filtercontext,
                havingcap: self::REQUIRED_CAPABILITY,
            ),
        );

        $banks = [];
        foreach ($found as $bank) {
            // The helper returns a plain stdClass on 5.1 and a formatted_bank on 5.2, and their
            // property sets otherwise differ. cminfo is the one member both carry.
            $cminfo = $bank->cminfo;
            $banks[(int) $cminfo->id] = $cminfo;
        }

        if ($currentbankcmid !== null && !isset($banks[$currentbankcmid])) {
            $current = self::get_bank_if_selectable($currentbankcmid);
            if ($current !== null) {
                $banks[$currentbankcmid] = $current;
            }
        }

        return $banks;
    }

    /**
     * A single bank, if it exists and this user may add questions to it.
     *
     * @param int $bankcmid course_modules.id of the bank
     * @return \cm_info|null
     */
    private static function get_bank_if_selectable(int $bankcmid): ?\cm_info {
        $bankcm = get_coursemodule_from_id('', $bankcmid, 0, false, IGNORE_MISSING);
        if ($bankcm === false || !empty($bankcm->deletioninprogress)) {
            return null;
        }
        if (!plugin_supports('mod', $bankcm->modname, FEATURE_PUBLISHES_QUESTIONS)) {
            return null;
        }
        if (!has_capability('moodle/question:add', module_context::instance($bankcmid))) {
            return null;
        }

        return get_fast_modinfo($bankcm->course)->get_cm($bankcmid);
    }

    /**
     * The label for one bank.
     *
     * Banks outside the quiz's own course are prefixed with their course, because a bare bank name
     * from a shared-teaching-resources course is not enough to identify it.
     *
     * @param \cm_info $cminfo the bank
     * @param int $courseid the quiz's course
     * @param context $filtercontext the context to format names in
     * @return string
     */
    private static function get_bank_label(\cm_info $cminfo, int $courseid, context $filtercontext): string {
        $filteroptions = ['escape' => false, 'context' => $filtercontext];
        $bankname = $cminfo->get_formatted_name($filteroptions);

        if ((int) $cminfo->course === $courseid) {
            return $bankname;
        }

        return get_string('quiztargetothercourse', 'local_defaultqbank', (object) [
            'coursename' => format_string($cminfo->get_course()->shortname, true, $filteroptions),
            'bankname' => $bankname,
        ]);
    }
}
