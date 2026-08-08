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
 * Site-level policy setting for local_defaultqbank.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_defaultqbank\policy;

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage(
        'local_defaultqbank',
        new lang_string('pluginname', 'local_defaultqbank')
    );
    $ADMIN->add('localplugins', $settings);

    if ($ADMIN->fulltree) {
        // Defaults to policy::OWN, which is exactly current core behaviour. A fresh install of this
        // plugin must therefore behave identically to a site without it.
        $settings->add(new admin_setting_configselect(
            'local_defaultqbank/policy',
            new lang_string('policy', 'local_defaultqbank'),
            new lang_string('policy_desc', 'local_defaultqbank'),
            policy::OWN,
            policy::get_menu()
        ));
    }
}
