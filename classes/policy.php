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

/**
 * The site-level policy governing where questions created inside a quiz are saved by default.
 *
 * The policy values themselves are part of the API and move to core unchanged. The site setting
 * that stores the chosen value does not: the resolver never reads plugin configuration, it takes
 * the policy as a parameter, so that porting it to core_question is a namespace change and nothing
 * else. {@see self::get_configured()} is therefore for callers, not for the resolver.
 *
 * @package    local_defaultqbank
 * @copyright  2026 Thomas Korner <thomas.korner@edu.zh.ch>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy {

    /**
     * Current core behaviour: a question created inside a quiz goes to that quiz's own private bank.
     *
     * This is the default value of the site setting, so that installing the plugin changes no
     * behaviour whatsoever.
     */
    public const OWN = 'own';

    /**
     * Where a course has designated a default bank, questions created inside a quiz in that course
     * go to that bank instead.
     */
    public const COURSE_DEFAULT = 'coursedefault';

    /**
     * All valid policy values, in the order they should be offered in the settings UI.
     *
     * @return string[]
     */
    public static function get_values(): array {
        return [self::OWN, self::COURSE_DEFAULT];
    }

    /**
     * The policy values mapped to their human-readable labels, for a select element.
     *
     * @return array<string, string> value => label
     */
    public static function get_menu(): array {
        $menu = [];
        foreach (self::get_values() as $value) {
            $menu[$value] = get_string('policy:' . $value, 'local_defaultqbank');
        }
        return $menu;
    }

    /**
     * The policy currently configured for this site.
     *
     * Falls back to {@see self::OWN} if the stored value is missing or unrecognised, so that a
     * damaged configuration degrades to current core behaviour rather than to an error.
     *
     * The resolver must never call this. It receives the policy as a parameter; see the class
     * comment.
     *
     * @return string one of the values returned by {@see self::get_values()}
     */
    public static function get_configured(): string {
        $configured = get_config('local_defaultqbank', 'policy');
        if (!in_array($configured, self::get_values(), true)) {
            return self::OWN;
        }
        return $configured;
    }
}
