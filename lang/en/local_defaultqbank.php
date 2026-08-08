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
 * Strings for component 'local_defaultqbank', language 'en'.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['bankdefault'] = 'Default bank for new questions in this course';
$string['bankdefault_help'] = 'When a teacher creates a question from within a quiz in this course, the question is saved in this bank by default.

The teacher can still choose a different bank while creating the question. This sets a default; it does not restrict anything.

Only one bank per course can be the default. Ticking this box on a second bank moves the designation to that bank.';
$string['bankdefault_label'] = 'New questions created inside a quiz in this course are saved here by default';
$string['bankdefaultreplaced'] = '"{$a}" is no longer the default bank for new questions in this course. This bank is now.';
$string['bankheading'] = 'Default question bank';
$string['pluginname'] = 'Default question bank for new questions';
$string['policy'] = 'Where new questions created inside a quiz are saved';
$string['policy:coursedefault'] = 'The course\'s default question bank, where one is set';
$string['policy:own'] = 'The quiz\'s own question bank';
$string['policy_desc'] = 'Controls where a question is saved when a teacher creates it from within a quiz.

If set to "The quiz\'s own question bank", this plugin changes nothing: questions are saved in the quiz\'s own private bank, exactly as Moodle behaves without the plugin.

If set to "The course\'s default question bank, where one is set", questions are saved in the bank the course has designated as its default. Courses without a designated bank are unaffected, and a teacher can always choose a different bank when creating the question.';
$string['privacy:metadata'] = 'The Default question bank for new questions plugin does not store any personal data. It only records which question bank a course or quiz has designated as the default target for newly created questions.';
$string['quiztarget'] = 'Save new questions in';
$string['quiztarget_help'] = 'Where a question is saved when you create it from within this quiz.

"Course default" follows whatever bank the course has designated, and changes with it. "This quiz\'s own question bank" keeps new questions private to this quiz even if the course designates a bank later, which is what you want for a summative exam.

Only banks you can add questions to are listed. Whatever you choose here, you can still pick a different bank while creating a question.';
$string['quiztargetheading'] = 'Default question bank';
$string['quiztargetinherit'] = 'Course default ({$a})';
$string['quiztargetinheritnone'] = 'Course default (none set — this quiz\'s own question bank)';
$string['quiztargetothercourse'] = '{$a->coursename} — {$a->bankname}';
$string['quiztargetown'] = 'This quiz\'s own question bank';
