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
use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_coursesync\local\helper;
use moodle_exception;

/**
 * Create or update a URL activity identified by its course-module idnumber.
 *
 * The link opens directly (no intermediate page). The call is idempotent: when nothing differs
 * from what is stored, nothing is written.
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upsert_url extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid'    => new external_value(PARAM_INT, 'Course id'),
            'section'     => new external_value(PARAM_INT, 'Section number used when the activity is created'),
            'idnumber'    => new external_value(PARAM_ALPHANUMEXT, 'Stable course-module idnumber (key of the upsert)'),
            'name'        => new external_value(PARAM_TEXT, 'Activity name'),
            'externalurl' => new external_value(PARAM_URL, 'Target URL'),
            'intro'       => new external_value(PARAM_RAW, 'Description (HTML)', VALUE_DEFAULT, ''),
            'completion'  => new external_value(PARAM_ALPHA, 'none | manual | view', VALUE_DEFAULT, 'none'),
            'visible'     => new external_value(PARAM_BOOL, 'Visible to students', VALUE_DEFAULT, true),
        ]);
    }

    /**
     * Create or update the URL activity.
     *
     * @param int $courseid
     * @param int $section
     * @param string $idnumber
     * @param string $name
     * @param string $externalurl
     * @param string $intro
     * @param string $completion
     * @param bool $visible
     * @return array
     */
    public static function execute(int $courseid, int $section, string $idnumber, string $name, string $externalurl,
            string $intro = '', string $completion = 'none', bool $visible = true): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/resourcelib.php');

        $params = self::validate_parameters(self::execute_parameters(), compact(
            'courseid', 'section', 'idnumber', 'name', 'externalurl', 'intro', 'completion', 'visible'));

        $coursecontext = context_course::instance($params['courseid']);
        self::validate_context($coursecontext);
        require_capability('moodle/course:manageactivities', $coursecontext);

        $course = get_course($params['courseid']);
        [$completionmode, $completionview] = helper::completion_fields($params['completion']);
        if (!(new \completion_info($course))->is_enabled()) {
            [$completionmode, $completionview] = helper::completion_fields('none');
        }
        $visible = $params['visible'] ? 1 : 0;
        $display = RESOURCELIB_DISPLAY_OPEN;

        $cm = helper::find_cm($course->id, $params['idnumber']);

        if (!$cm) {
            $moduleinfo = create_module((object) [
                'modulename'          => 'url',
                'course'              => $course->id,
                'section'             => $params['section'],
                'visible'             => $visible,
                'visibleoncoursepage' => 1,
                'name'                => $params['name'],
                'cmidnumber'          => $params['idnumber'],
                'introeditor'         => ['text' => $params['intro'], 'format' => FORMAT_HTML, 'itemid' => 0],
                'showdescription'     => 0,
                'externalurl'         => $params['externalurl'],
                'display'             => $display,
                'completion'          => $completionmode,
                'completionview'      => $completionview,
                'completionexpected'  => 0,
                'completiongradeitemnumber' => null,
            ]);
            return ['cmid' => (int) $moduleinfo->coursemodule, 'instanceid' => (int) $moduleinfo->instance,
                'status' => 'created'];
        }

        if ($cm->modname !== 'url') {
            throw new moodle_exception('err_wrongtype', 'local_coursesync', '',
                (object) ['idnumber' => $params['idnumber'], 'type' => 'url']);
        }

        $context = context_module::instance($cm->id);
        require_capability('moodle/course:manageactivities', $context);
        $url = $DB->get_record('url', ['id' => $cm->instance], '*', MUST_EXIST);

        $completionchanged = ((int) $cm->completion !== $completionmode)
            || ((int) $cm->completionview !== $completionview);
        $changed = $completionchanged
            || $url->name !== $params['name']
            || $url->intro !== $params['intro']
            || $url->externalurl !== $params['externalurl']
            || (int) $url->display !== $display
            || (int) $cm->visible !== $visible;

        if (!$changed) {
            return ['cmid' => (int) $cm->id, 'instanceid' => (int) $url->id, 'status' => 'unchanged'];
        }

        update_module((object) [
            'coursemodule'        => $cm->id,
            'name'                => $params['name'],
            'visible'             => $visible,
            'visibleoncoursepage' => (int) $cm->visibleoncoursepage,
            'introeditor'         => ['text' => $params['intro'], 'format' => FORMAT_HTML, 'itemid' => 0],
            'externalurl'         => $params['externalurl'],
            'display'             => $display,
            'showdescription'     => (int) $cm->showdescription,
            'groupmode'           => (int) $cm->groupmode,
            'groupingid'          => (int) $cm->groupingid,
            'lang'                => $cm->lang ?? null,
            'completion'          => $completionmode,
            'completionview'      => $completionview,
            'completionexpected'  => (int) $cm->completionexpected,
            'completiongradeitemnumber' => null,
            'completionunlocked'  => $completionchanged ? 1 : 0,
        ]);

        return ['cmid' => (int) $cm->id, 'instanceid' => (int) $url->id, 'status' => 'updated'];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'cmid'       => new external_value(PARAM_INT, 'Course module id'),
            'instanceid' => new external_value(PARAM_INT, 'URL instance id'),
            'status'     => new external_value(PARAM_ALPHA, 'created | updated | unchanged'),
        ]);
    }
}
