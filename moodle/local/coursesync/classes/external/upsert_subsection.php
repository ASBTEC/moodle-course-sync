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
use local_coursesync\local\helper;
use moodle_exception;

/**
 * Create or update a Subsection activity (mod_subsection, Moodle 5.0+) identified by its course-module idnumber.
 *
 * Returns the number of the delegated section, so that other activities can be created inside it.
 * The call is idempotent: when the name and visibility are already right, nothing is written.
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upsert_subsection extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'section'  => new external_value(PARAM_INT, 'Number of the (regular) section used when the subsection is created'),
            'idnumber' => new external_value(PARAM_ALPHANUMEXT, 'Stable course-module idnumber (key of the upsert)'),
            'name'     => new external_value(PARAM_TEXT, 'Subsection name'),
            'visible'  => new external_value(PARAM_BOOL, 'Visible to students', VALUE_DEFAULT, true),
        ]);
    }

    /**
     * Create or update the subsection.
     *
     * @param int $courseid
     * @param int $section
     * @param string $idnumber
     * @param string $name
     * @param bool $visible
     * @return array
     */
    public static function execute(int $courseid, int $section, string $idnumber, string $name,
            bool $visible = true): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/completionlib.php');

        $params = self::validate_parameters(self::execute_parameters(),
            compact('courseid', 'section', 'idnumber', 'name', 'visible'));

        $coursecontext = context_course::instance($params['courseid']);
        self::validate_context($coursecontext);
        require_capability('moodle/course:manageactivities', $coursecontext);

        $module = $DB->get_record('modules', ['name' => 'subsection']);
        if (!$module || !$module->visible) {
            throw new moodle_exception('err_nosubsections', 'local_coursesync');
        }

        $course = get_course($params['courseid']);
        $visible = $params['visible'] ? 1 : 0;
        $cm = helper::find_cm($course->id, $params['idnumber']);

        if (!$cm) {
            $moduleinfo = create_module((object) [
                'modulename'          => 'subsection',
                'course'              => $course->id,
                'section'             => $params['section'],
                'visible'             => $visible,
                'visibleoncoursepage' => 1,
                'name'                => $params['name'],
                'cmidnumber'          => $params['idnumber'],
                'completion'          => COMPLETION_TRACKING_NONE,
                'completionview'      => COMPLETION_VIEW_NOT_REQUIRED,
                'completionexpected'  => 0,
                'completiongradeitemnumber' => null,
            ]);
            $status = 'created';
            $instanceid = (int) $moduleinfo->instance;
            $cmid = (int) $moduleinfo->coursemodule;
        } else {
            if ($cm->modname !== 'subsection') {
                throw new moodle_exception('err_wrongtype', 'local_coursesync', '',
                    (object) ['idnumber' => $params['idnumber'], 'type' => 'subsection']);
            }
            $instanceid = (int) $cm->instance;
            $cmid = (int) $cm->id;
            $currentname = $DB->get_field('subsection', 'name', ['id' => $instanceid], MUST_EXIST);
            if ($currentname === $params['name'] && (int) $cm->visible === $visible) {
                $status = 'unchanged';
            } else {
                // update_module() renames the delegated section too (after_cm_name_edited hook) and
                // propagates the visibility to it.
                update_module((object) [
                    'coursemodule'        => $cmid,
                    'name'                => $params['name'],
                    'visible'             => $visible,
                    'visibleoncoursepage' => (int) $cm->visibleoncoursepage,
                    'groupmode'           => (int) $cm->groupmode,
                    'groupingid'          => (int) $cm->groupingid,
                    'completion'          => COMPLETION_TRACKING_NONE,
                    'completionview'      => COMPLETION_VIEW_NOT_REQUIRED,
                    'completionexpected'  => 0,
                    'completiongradeitemnumber' => null,
                    'completionunlocked'  => 0,
                ]);
                $status = 'updated';
            }
        }

        $sectioninfo = get_fast_modinfo($course)->get_section_info_by_component('mod_subsection', $instanceid);
        if (!$sectioninfo) {
            throw new moodle_exception('err_nodelegatedsection', 'local_coursesync', '', $params['idnumber']);
        }
        return [
            'cmid'       => $cmid,
            'sectionid'  => (int) $sectioninfo->id,
            'sectionnum' => (int) $sectioninfo->sectionnum,
            'status'     => $status,
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'cmid'       => new external_value(PARAM_INT, 'Course module id of the subsection'),
            'sectionid'  => new external_value(PARAM_INT, 'Id of the delegated section'),
            'sectionnum' => new external_value(PARAM_INT, 'Number of the delegated section (use it to add activities)'),
            'status'     => new external_value(PARAM_ALPHA, 'created | updated | unchanged'),
        ]);
    }
}
