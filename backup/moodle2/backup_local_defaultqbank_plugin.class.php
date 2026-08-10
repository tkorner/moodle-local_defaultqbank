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
 * Backup support for this plugin's two settings.
 *
 * Attaches to the module element of an activity backup, which local plugins may do:
 * backup/moodle2/backup_stepslib.php:435 calls add_plugin_structure('local', $module, true).
 *
 * Two different things are carried, and only one of them needs mapping on the way back:
 *
 * A question bank's designation as its course's default is a property of that one activity. Its
 * course module id and its course are both known from the restore target, so nothing has to be
 * remapped -- which is the payoff of making the course default a property of the bank rather than a
 * pointer from the course. Note that this still has to be backed up: in core the flag is a column
 * on mdl_qbank and travels with the activity for free, but this plugin holds it in its own table
 * keyed on the course module id, and no such table travels by itself.
 *
 * A quiz's override does contain a genuine cross-activity pointer, and restore has to map it or
 * drop it. See restore_local_defaultqbank_plugin.
 *
 * Nothing here is annotated. Core annotates neither course_module nor question_category anywhere,
 * and it does not need to: restore creates both mappings itself for everything it includes
 * (backup/moodle2/restore_stepslib.php:4734 for course modules, :5112 and :5165 for question
 * categories), so asking for a mapping that is absent is exactly how restore learns that the
 * referenced activity or category was not part of this backup.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_local_defaultqbank_plugin extends backup_local_plugin {
    /**
     * Define the plugin's contribution to an activity's backup.
     *
     * @return backup_plugin_element
     */
    protected function define_module_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);

        $modulename = $this->task->get_modulename();

        // Eligibility is the FEATURE_PUBLISHES_QUESTIONS declaration, never "is this a mod_qbank",
        // so that a third-party bank module is backed up on the same terms.
        if (plugin_supports('mod', $modulename, FEATURE_PUBLISHES_QUESTIONS)) {
            $coursedefault = new backup_nested_element('coursedefault', ['id'], ['categoryid']);
            $wrapper->add_child($coursedefault);
            $coursedefault->set_source_table(
                'local_defaultqbank_bank',
                ['bankcmid' => backup::VAR_MODID]
            );
        }

        if ($modulename === 'quiz') {
            $override = new backup_nested_element(
                'quiztarget',
                ['id'],
                ['bankcmid', 'categoryid', 'useown']
            );
            $wrapper->add_child($override);
            $override->set_source_table(
                'local_defaultqbank_quiz',
                ['quizcmid' => backup::VAR_MODID]
            );
        }

        return $plugin;
    }
}
