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

namespace local_coursesync\external;

use context_course;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * List the course modules managed by the sync (idnumber starting with a prefix).
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class list_managed extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'prefix'   => new external_value(PARAM_ALPHANUMEXT, 'idnumber prefix, e.g. "wp-"'),
        ]);
    }

    /**
     * List the modules.
     *
     * @param int $courseid
     * @param string $prefix
     * @return array
     */
    public static function execute(int $courseid, string $prefix): array {
        global $DB;
        $params = self::validate_parameters(self::execute_parameters(), compact('courseid', 'prefix'));
        $context = context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('moodle/course:manageactivities', $context);

        $sql = "SELECT cm.id, cm.idnumber, cm.visible, cm.section, m.name AS modname
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                 WHERE cm.course = :course AND cm.deletioninprogress = 0
                   AND " . $DB->sql_like('cm.idnumber', ':prefix');
        $records = $DB->get_records_sql($sql, [
            'course' => $params['courseid'],
            'prefix' => $DB->sql_like_escape($params['prefix']) . '%',
        ]);

        $result = [];
        foreach ($records as $r) {
            $result[] = [
                'cmid'      => (int) $r->id,
                'idnumber'  => $r->idnumber,
                'modname'   => $r->modname,
                'visible'   => (bool) $r->visible,
                'sectionid' => (int) $r->section,
            ];
        }
        return $result;
    }

    /**
     * Return structure.
     *
     * @return external_multiple_structure
     */
    public static function execute_returns(): external_multiple_structure {
        return new external_multiple_structure(new external_single_structure([
            'cmid'      => new external_value(PARAM_INT, 'Course module id'),
            'idnumber'  => new external_value(PARAM_RAW, 'idnumber'),
            'modname'   => new external_value(PARAM_PLUGIN, 'Module type'),
            'visible'   => new external_value(PARAM_BOOL, 'Visible'),
            'sectionid' => new external_value(PARAM_INT, 'Section id'),
        ]));
    }
}
