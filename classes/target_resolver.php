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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/lib/questionlib.php');

/**
 * Decides where a question created from inside a quiz should be saved.
 *
 * This class is the part of the plugin that is meant to become
 * core_question\local\bank\question_bank_helper::get_default_target_for_new_question(). It is kept
 * deliberately free of anything local_defaultqbank-specific: the site policy arrives as a
 * parameter rather than being read from plugin configuration, and all storage access goes through
 * {@see store}, which is the one class core would replace with column reads. The port is then a
 * namespace change and nothing else.
 *
 * Two invariants govern everything here:
 *
 * Nothing throws. Every failure -- a deleted bank, a revoked capability, a category that has moved
 * -- returns null, and null means "no opinion, core's existing default applies". Creating a
 * question must never be blocked by this feature.
 *
 * Nothing is cached across requests. The capability check is per-user and every object involved is
 * mutable, so validation runs on each read. A stale pointer is not safe; falling through to core
 * behaviour always is.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class target_resolver {
    /**
     * Resolve the bank and category a new question created inside this quiz should go to.
     *
     * Resolution order, each candidate falling through to the next if it fails validation:
     *
     * 1. The site policy is not {@see policy::COURSE_DEFAULT}: no opinion.
     * 2. The quiz is explicitly pinned to its own private bank: no opinion.
     * 3. The quiz names a bank: that bank.
     * 4. The quiz's course has designated a default bank: that bank.
     * 5. Otherwise: no opinion.
     *
     * @param cm_info $quizcm the quiz the question is being created from
     * @param string $sitepolicy one of the values in {@see policy::get_values()}; passed in rather
     *      than read from configuration, see the class comment
     * @param int|null $userid the user creating the question, or null for the current user
     * @return target|null the resolved destination, or null to leave the caller's own default alone
     */
    public static function resolve_for_quiz(cm_info $quizcm, string $sitepolicy, ?int $userid = null): ?target {
        global $USER;

        if ($sitepolicy !== policy::COURSE_DEFAULT) {
            return null;
        }

        if ($userid === null) {
            $userid = (int) $USER->id;
        }

        $override = store::get_quiz_override((int) $quizcm->id);

        // An explicit opt-out. Distinct from having no override at all: it must beat a course
        // default, so that a summative exam can keep its questions private while the rest of the
        // course shares a bank.
        if ($override !== null && !empty($override->useown)) {
            return null;
        }

        if ($override !== null && !empty($override->bankcmid)) {
            $target = self::validate((int) $override->bankcmid, $override->categoryid, $userid);
            if ($target !== null) {
                return $target;
            }
        }

        $coursedefault = store::get_course_default((int) $quizcm->course);
        if ($coursedefault !== null) {
            $target = self::validate((int) $coursedefault->bankcmid, $coursedefault->categoryid, $userid);
            if ($target !== null) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Check that a stored pointer still describes somewhere this user may create a question.
     *
     * Runs on every resolution, never at save time only: the bank can be deleted, the category
     * moved and the role revoked at any point after the pointer was written.
     *
     * @param int $bankcmid course_modules.id of the candidate bank
     * @param int|string|null $categoryid the stored question_categories.id, or empty for the bank's default
     * @param int $userid the user the capability is checked for
     * @return target|null the validated target, or null if any check failed
     */
    protected static function validate(int $bankcmid, int|string|null $categoryid, int $userid): ?target {
        global $DB;

        // Passing '' as the module name makes this resolve the module type from the cmid, which is
        // what we want: eligibility is decided by FEATURE_PUBLISHES_QUESTIONS below, not by the
        // module being mod_qbank.
        $bankcm = get_coursemodule_from_id('', $bankcmid, 0, false, IGNORE_MISSING);
        if ($bankcm === false) {
            return null;
        }

        // Core excludes course modules pending deletion from every bank listing it builds
        // (question_bank_helper::get_bank_instances() filters on cm.deletioninprogress = 0), so a
        // bank in that state is not a legitimate target here either.
        if (!empty($bankcm->deletioninprogress)) {
            return null;
        }

        // Never "is this a mod_qbank". Any module may publish questions, and the flag is how core
        // itself decides what is shareable.
        if (!plugin_supports('mod', $bankcm->modname, FEATURE_PUBLISHES_QUESTIONS)) {
            return null;
        }

        $context = module_context::instance($bankcmid, IGNORE_MISSING);
        if ($context === false) {
            return null;
        }

        // Checked against the bank's own context, for this specific user. Since Moodle 5.0 a role
        // assigned directly on the bank activity can grant this, so nothing about the user's role
        // in the quiz's course is evidence either way.
        if (!has_capability('moodle/question:add', $context, $userid)) {
            return null;
        }

        $category = null;
        if (!empty($categoryid)) {
            $candidate = $DB->get_record('question_categories', ['id' => $categoryid]);
            // It must still exist, still live in this bank, and not be a top category -- top
            // categories are containers and cannot hold questions.
            if (
                $candidate !== false
                    && (int) $candidate->contextid === (int) $context->id
                    && (int) $candidate->parent !== 0
            ) {
                $category = $candidate;
            }
        }

        if ($category === null) {
            // Covers both "no category was stored" and "the stored one is no longer usable". A bank
            // whose default category is missing gets one created, exactly as core does when you
            // open the bank.
            $category = question_get_default_category($context->id, true);
            if ($category === false) {
                return null;
            }
        }

        return new target(
            $bankcmid,
            (int) $category->id,
            $context,
            format_string($bankcm->name, true, ['context' => $context]),
        );
    }
}
