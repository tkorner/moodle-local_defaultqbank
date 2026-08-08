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

use core\context\module as module_context;

/**
 * A validated destination for a question that is about to be created.
 *
 * Only {@see target_resolver} constructs these, and it only does so once every check in its
 * validate() step has passed. Holding an instance therefore means the bank exists, publishes
 * questions, is not being deleted, the user may add questions to it, and the category is a real
 * non-top category inside it. Callers do not need to re-check any of that.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class target {

    /**
     * Constructor.
     *
     * @param int $bankcmid course_modules.id of the question bank activity to create the question in
     * @param int $categoryid question_categories.id inside that bank; never a top category
     * @param module_context $context the bank activity's module context
     * @param string $bankname the bank's name, already passed through format_string() for display
     */
    public function __construct(
        /** @var int course_modules.id of the target question bank activity */
        public readonly int $bankcmid,
        /** @var int question_categories.id inside the target bank */
        public readonly int $categoryid,
        /** @var module_context the target bank's module context */
        public readonly module_context $context,
        /** @var string the target bank's display name */
        public readonly string $bankname,
    ) {
    }
}
