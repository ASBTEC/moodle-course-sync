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
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Ensure a regular (listed) section exists at a position and set its name and summary.
 *
 * Regular sections are addressed by their position among the sections listed on the course page
 * (0 = general section), not by their section number: the sections delegated to subsections also
 * take section numbers, and those numbers change when a regular section is added.
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ensure_section extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'position' => new external_value(PARAM_INT, 'Position among the listed sections (0 = general section)'),
            'name'     => new external_value(PARAM_TEXT, 'Section name'),
            'summary'  => new external_value(PARAM_RAW, 'Section summary (HTML)', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Create the section if needed and update its name and summary.
     *
     * @param int $courseid
     * @param int $position
     * @param string $name
     * @param string $summary
     * @return array
     */
    public static function execute(int $courseid, int $position, string $name, string $summary = ''): array {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), compact('courseid', 'position', 'name', 'summary'));
        $context = context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('moodle/course:update', $context);
        require_capability('moodle/course:manageactivities', $context);

        $course = get_course($params['courseid']);
        $created = 0;
        while (count(self::listed($course)) <= $params['position']) {
            // New regular sections go after the last regular one; delegated sections are renumbered.
            \core_courseformat\formatactions::section($course)->create();
            $created++;
        }
        $sectioninfo = self::listed($course)[$params['position']];

        $changed = false;
        if ($sectioninfo->name !== $params['name'] || (string) $sectioninfo->summary !== $params['summary']
                || (int) $sectioninfo->summaryformat !== (int) FORMAT_HTML) {
            course_update_section($course, (object) ['id' => $sectioninfo->id], [
                'name'          => $params['name'],
                'summary'       => $params['summary'],
                'summaryformat' => FORMAT_HTML,
            ]);
            $changed = true;
            $sectioninfo = self::listed($course)[$params['position']];
        }

        return [
            'sectionid'  => (int) $sectioninfo->id,
            'sectionnum' => (int) $sectioninfo->sectionnum,
            'created'    => $created,
            'changed'    => $changed,
        ];
    }

    /**
     * Listed (non-delegated) sections of the course, in order.
     *
     * @param \stdClass $course
     * @return \section_info[]
     */
    private static function listed(\stdClass $course): array {
        return array_values(get_fast_modinfo($course)->get_listed_section_info_all());
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'sectionid'  => new external_value(PARAM_INT, 'Section id'),
            'sectionnum' => new external_value(PARAM_INT, 'Current section number (use it in the other calls of this run)'),
            'created'    => new external_value(PARAM_INT, 'Number of sections created'),
            'changed'    => new external_value(PARAM_BOOL, 'Whether name/summary were updated'),
        ]);
    }
}
