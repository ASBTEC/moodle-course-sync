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
use local_coursesync\local\helper;

/**
 * Order activities inside an existing section, typically the delegated section of a subsection.
 *
 * Unlike ensure_section, it does not create the section nor touch its name or summary (a subsection
 * names its own section).
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class order_section extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid'  => new external_value(PARAM_INT, 'Course id'),
            'section'   => new external_value(PARAM_INT, 'Section number (must exist)'),
            'idnumbers' => new external_multiple_structure(
                new external_value(PARAM_ALPHANUMEXT, 'Course-module idnumber'),
                'Activities of this section, in order'
            ),
        ]);
    }

    /**
     * Order the activities.
     *
     * @param int $courseid
     * @param int $section
     * @param array $idnumbers
     * @return array
     */
    public static function execute(int $courseid, int $section, array $idnumbers): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), compact('courseid', 'section', 'idnumbers'));
        $context = context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('moodle/course:manageactivities', $context);

        $course = get_course($params['courseid']);
        $cmids = helper::cmids_from_idnumbers($course->id, $params['idnumbers']);
        return ['moved' => helper::order_section_cms($course, $params['section'], $cmids)];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'moved' => new external_value(PARAM_INT, 'Number of activities moved'),
        ]);
    }
}
