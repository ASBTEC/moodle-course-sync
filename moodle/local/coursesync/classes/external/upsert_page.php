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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_coursesync\local\helper;
use moodle_exception;

/**
 * Create or update a Page activity identified by its course-module idnumber.
 *
 * The call is idempotent: when nothing differs from what is stored, nothing is written
 * (no new revision, no log entries, no completion reset).
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upsert_page extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid'   => new external_value(PARAM_INT, 'Course id'),
            'section'    => new external_value(PARAM_INT, 'Section number used when the page is created'),
            'idnumber'   => new external_value(PARAM_ALPHANUMEXT, 'Stable course-module idnumber (key of the upsert)'),
            'name'       => new external_value(PARAM_TEXT, 'Activity name'),
            'content'    => new external_value(PARAM_RAW, 'Page content (HTML). Images as @@PLUGINFILE@@/filename'),
            'intro'      => new external_value(PARAM_RAW, 'Description (HTML)', VALUE_DEFAULT, ''),
            'completion' => new external_value(PARAM_ALPHA, 'none | manual | view', VALUE_DEFAULT, 'none'),
            'visible'    => new external_value(PARAM_BOOL, 'Visible to students', VALUE_DEFAULT, true),
            'files'      => new external_multiple_structure(
                new external_single_structure([
                    'filename' => new external_value(PARAM_FILE, 'File name referenced from content'),
                    'content'  => new external_value(PARAM_RAW, 'File content, base64 encoded'),
                ]),
                'Files of the content area (replaces existing ones)', VALUE_DEFAULT, []
            ),
        ]);
    }

    /**
     * Create or update the page.
     *
     * @param int $courseid
     * @param int $section
     * @param string $idnumber
     * @param string $name
     * @param string $content
     * @param string $intro
     * @param string $completion
     * @param bool $visible
     * @param array $files
     * @return array
     */
    public static function execute(int $courseid, int $section, string $idnumber, string $name, string $content,
            string $intro = '', string $completion = 'none', bool $visible = true, array $files = []): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/resourcelib.php');

        $params = self::validate_parameters(self::execute_parameters(), compact(
            'courseid', 'section', 'idnumber', 'name', 'content', 'intro', 'completion', 'visible', 'files'));

        $coursecontext = context_course::instance($params['courseid']);
        self::validate_context($coursecontext);
        require_capability('moodle/course:manageactivities', $coursecontext);

        $course = get_course($params['courseid']);
        $files = helper::decode_files($params['files']);
        [$completionmode, $completionview] = helper::completion_fields($params['completion']);
        if (!(new \completion_info($course))->is_enabled()) {
            // Completion disabled in the course: Moodle ignores the settings, so don't compare against them.
            [$completionmode, $completionview] = helper::completion_fields('none');
        }
        $visible = $params['visible'] ? 1 : 0;

        $cm = helper::find_cm($course->id, $params['idnumber']);

        if (!$cm) {
            $moduleinfo = (object) [
                'modulename'          => 'page',
                'course'              => $course->id,
                'section'             => $params['section'],
                'visible'             => $visible,
                'visibleoncoursepage' => 1,
                'name'                => $params['name'],
                'cmidnumber'          => $params['idnumber'],
                'introeditor'         => ['text' => $params['intro'], 'format' => FORMAT_HTML, 'itemid' => 0],
                'showdescription'     => 0,
                'content'             => $params['content'],
                'contentformat'       => FORMAT_HTML,
                'display'             => RESOURCELIB_DISPLAY_OPEN,
                'printintro'          => 0,
                'printlastmodified'   => 1,
                'revision'            => 1,
                'completion'          => $completionmode,
                'completionview'      => $completionview,
                'completionexpected'  => 0,
                'completiongradeitemnumber' => null,
            ];
            $moduleinfo = create_module($moduleinfo);
            $context = context_module::instance($moduleinfo->coursemodule);
            helper::sync_file_area($context->id, 'mod_page', 'content', $files);
            return ['cmid' => (int) $moduleinfo->coursemodule, 'instanceid' => (int) $moduleinfo->instance,
                'status' => 'created'];
        }

        if ($cm->modname !== 'page') {
            throw new moodle_exception('err_notapage', 'local_coursesync', '', $params['idnumber']);
        }

        $context = context_module::instance($cm->id);
        require_capability('moodle/course:manageactivities', $context);
        $page = $DB->get_record('page', ['id' => $cm->instance], '*', MUST_EXIST);

        $fileschanged = helper::sync_file_area($context->id, 'mod_page', 'content', $files);
        $completionchanged = ((int) $cm->completion !== $completionmode)
            || ((int) $cm->completionview !== $completionview);
        $changed = $fileschanged || $completionchanged
            || $page->name !== $params['name']
            || $page->intro !== $params['intro']
            || $page->content !== $params['content']
            || (int) $page->contentformat !== (int) FORMAT_HTML
            || (int) $cm->visible !== $visible;

        if (!$changed) {
            return ['cmid' => (int) $cm->id, 'instanceid' => (int) $page->id, 'status' => 'unchanged'];
        }

        $displayoptions = empty($page->displayoptions) ? [] : (array) unserialize_array($page->displayoptions);
        $moduleinfo = (object) [
            'coursemodule'        => $cm->id,
            'name'                => $params['name'],
            'visible'             => $visible,
            'visibleoncoursepage' => (int) $cm->visibleoncoursepage,
            'introeditor'         => ['text' => $params['intro'], 'format' => FORMAT_HTML, 'itemid' => 0],
            'page'                => ['text' => $params['content'], 'format' => FORMAT_HTML, 'itemid' => 0],
            'display'             => $page->display,
            'printintro'          => $displayoptions['printintro'] ?? 0,
            'printlastmodified'   => $displayoptions['printlastmodified'] ?? 1,
            'popupwidth'          => $displayoptions['popupwidth'] ?? 620,
            'popupheight'         => $displayoptions['popupheight'] ?? 450,
            'revision'            => $page->revision,
            'showdescription'     => (int) $cm->showdescription,
            'groupmode'           => (int) $cm->groupmode,
            'groupingid'          => (int) $cm->groupingid,
            'lang'                => $cm->lang ?? null,
            'completion'          => $completionmode,
            'completionview'      => $completionview,
            'completionexpected'  => (int) $cm->completionexpected,
            'completiongradeitemnumber' => null,
            // Only unlock (and therefore reset users' completion) when the completion rule really changed.
            'completionunlocked'  => $completionchanged ? 1 : 0,
        ];
        update_module($moduleinfo);

        return ['cmid' => (int) $cm->id, 'instanceid' => (int) $page->id, 'status' => 'updated'];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'cmid'       => new external_value(PARAM_INT, 'Course module id'),
            'instanceid' => new external_value(PARAM_INT, 'Page instance id'),
            'status'     => new external_value(PARAM_ALPHA, 'created | updated | unchanged'),
        ]);
    }
}
