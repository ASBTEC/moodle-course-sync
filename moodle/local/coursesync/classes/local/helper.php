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

namespace local_coursesync\local;

use moodle_exception;
use stdClass;

/**
 * Shared helpers for the course sync web services.
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class helper {

    /**
     * Find the course module of a course by its idnumber.
     *
     * @param int $courseid
     * @param string $idnumber
     * @return stdClass|null course_modules record joined with the module name (modname), or null.
     */
    public static function find_cm(int $courseid, string $idnumber): ?stdClass {
        global $DB;
        $sql = "SELECT cm.*, m.name AS modname
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                 WHERE cm.course = :course AND cm.idnumber = :idnumber AND cm.deletioninprogress = 0";
        $records = $DB->get_records_sql($sql, ['course' => $courseid, 'idnumber' => $idnumber]);
        if (count($records) > 1) {
            throw new moodle_exception('err_duplicateidnumber', 'local_coursesync', '', $idnumber);
        }
        return $records ? reset($records) : null;
    }

    /**
     * Decode and validate the files passed to the web service.
     *
     * @param array $files list of ['filename' => string, 'content' => base64 string]
     * @return array filename => binary content
     */
    public static function decode_files(array $files): array {
        $decoded = [];
        foreach ($files as $file) {
            $filename = clean_param($file['filename'], PARAM_FILE);
            $content = base64_decode($file['content'], true);
            if ($filename === '' || $content === false) {
                throw new moodle_exception('err_badfile', 'local_coursesync', '', s($file['filename']));
            }
            $decoded[$filename] = $content;
        }
        return $decoded;
    }

    /**
     * Make a file area contain exactly the given files (flat, filepath "/").
     *
     * @param int $contextid
     * @param string $component
     * @param string $filearea
     * @param array $files filename => binary content
     * @return bool true if the area was changed
     */
    public static function sync_file_area(int $contextid, string $component, string $filearea, array $files): bool {
        $fs = get_file_storage();

        $current = [];
        foreach ($fs->get_area_files($contextid, $component, $filearea, 0, 'filename', false) as $f) {
            $current[$f->get_filepath() . $f->get_filename()] = $f->get_contenthash();
        }
        $wanted = [];
        foreach ($files as $filename => $content) {
            $wanted['/' . $filename] = \file_storage::hash_from_string($content);
        }
        ksort($current);
        ksort($wanted);
        if ($current === $wanted) {
            return false;
        }

        $fs->delete_area_files($contextid, $component, $filearea, 0);
        foreach ($files as $filename => $content) {
            $fs->create_file_from_string([
                'contextid' => $contextid,
                'component' => $component,
                'filearea'  => $filearea,
                'itemid'    => 0,
                'filepath'  => '/',
                'filename'  => $filename,
            ], $content);
        }
        return true;
    }

    /**
     * Map the simple completion mode used by the sync script to Moodle completion fields.
     *
     * @param string $mode none | manual | view
     * @return array [completion, completionview]
     */
    public static function completion_fields(string $mode): array {
        switch ($mode) {
            case 'manual':
                return [COMPLETION_TRACKING_MANUAL, COMPLETION_VIEW_NOT_REQUIRED];
            case 'view':
                return [COMPLETION_TRACKING_AUTOMATIC, COMPLETION_VIEW_REQUIRED];
            default:
                return [COMPLETION_TRACKING_NONE, COMPLETION_VIEW_NOT_REQUIRED];
        }
    }

    /**
     * Resolve course-module idnumbers to cmids, failing on unknown ones.
     *
     * @param int $courseid
     * @param array $idnumbers
     * @return int[] cmids, in the same order
     */
    public static function cmids_from_idnumbers(int $courseid, array $idnumbers): array {
        $cmids = [];
        foreach ($idnumbers as $idnumber) {
            $cm = self::find_cm($courseid, $idnumber);
            if (!$cm) {
                throw new moodle_exception('err_unknownidnumber', 'local_coursesync', '', $idnumber);
            }
            $cmids[] = (int) $cm->id;
        }
        return $cmids;
    }

    /**
     * Put the given course modules in a section (regular or delegated), at its end and in the given order.
     *
     * Modules of the section that are not listed are left where they are. Nothing is moved when the
     * listed modules are already in the section in the right relative order.
     *
     * @param stdClass $course
     * @param int $sectionnum
     * @param int[] $cmids
     * @return int number of modules moved
     */
    public static function order_section_cms(stdClass $course, int $sectionnum, array $cmids): int {
        $sectioninfo = get_fast_modinfo($course)->get_section_info($sectionnum, MUST_EXIST);
        $sequence = array_map('intval', array_filter(explode(',', (string) $sectioninfo->sequence)));
        $currentorder = array_values(array_filter($sequence, fn($id) => in_array($id, $cmids, true)));
        if ($currentorder === $cmids) {
            return 0;
        }
        // Send each listed module to the end of the section, in order. Only "move to end" is used because
        // in Moodle 5.2 cmactions::move_before() does not rebuild the course cache, so consecutive calls
        // work on stale positions and scramble the order.
        foreach ($cmids as $cmid) {
            $sectioninfo = get_fast_modinfo($course)->get_section_info($sectionnum, MUST_EXIST);
            self::move_cm_to_end($course, $cmid, $sectioninfo);
        }
        rebuild_course_cache($course->id, true);
        return count($cmids);
    }

    /**
     * Move a course module to the end of a section.
     *
     * Uses the course format actions API when available (Moodle 5.2+) and falls back to moveto_module().
     *
     * @param stdClass $course
     * @param int $cmid
     * @param \section_info $section
     */
    public static function move_cm_to_end(stdClass $course, int $cmid, \section_info $section): void {
        global $CFG, $DB;
        if (class_exists('\core_courseformat\formatactions')
                && method_exists('\core_courseformat\formatactions', 'cm')
                && method_exists(\core_courseformat\formatactions::cm($course), 'move_end_section')) {
            \core_courseformat\formatactions::cm($course)->move_end_section($cmid, $section->id);
            return;
        }
        require_once($CFG->dirroot . '/course/lib.php');
        // Legacy API (Moodle < 5.2): works on plain DB records.
        $cmrecord = $DB->get_record('course_modules', ['id' => $cmid], '*', MUST_EXIST);
        $cmrecord->modname = $DB->get_field('modules', 'name', ['id' => $cmrecord->module]);
        $sectionrecord = $DB->get_record('course_sections', ['id' => $section->id], '*', MUST_EXIST);
        moveto_module($cmrecord, $sectionrecord, null);
        rebuild_course_cache($course->id, true);
    }
}
