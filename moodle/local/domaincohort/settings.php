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
 * Admin settings.
 *
 * @package    local_domaincohort
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_domaincohort', new lang_string('pluginname', 'local_domaincohort'));
    $ADMIN->add('localplugins', $settings);

    if ($ADMIN->fulltree) {
        $settings->add(new admin_setting_configtext(
            'local_domaincohort/domains',
            new lang_string('domains', 'local_domaincohort'),
            new lang_string('domains_desc', 'local_domaincohort'),
            '',
            PARAM_TEXT
        ));
        $cohorts = [0 => new lang_string('none')];
        foreach ($DB->get_records_menu('cohort', null, 'name', 'id, name') as $id => $name) {
            $cohorts[$id] = format_string($name);
        }
        $settings->add(new admin_setting_configselect(
            'local_domaincohort/cohortid',
            new lang_string('cohort', 'local_domaincohort'),
            new lang_string('cohort_desc', 'local_domaincohort'),
            0,
            $cohorts
        ));
    }
}
