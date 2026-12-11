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
 * Web service definitions for local_coursesync.
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_coursesync_info' => [
        'classname'    => \local_coursesync\external\info::class,
        'description'  => 'Report the installed plugin version.',
        'type'         => 'read',
        'capabilities' => '',
    ],
    'local_coursesync_ensure_section' => [
        'classname'    => \local_coursesync\external\ensure_section::class,
        'description'  => 'Ensure a listed section exists at a position and set its name and summary.',
        'type'         => 'write',
        'capabilities' => 'moodle/course:update, moodle/course:manageactivities',
    ],
    'local_coursesync_upsert_page' => [
        'classname'    => \local_coursesync\external\upsert_page::class,
        'description'  => 'Create or update a Page activity identified by its course-module idnumber.',
        'type'         => 'write',
        'capabilities' => 'moodle/course:manageactivities',
    ],
    'local_coursesync_upsert_subsection' => [
        'classname'    => \local_coursesync\external\upsert_subsection::class,
        'description'  => 'Create or update a Subsection activity identified by its idnumber; returns its section number.',
        'type'         => 'write',
        'capabilities' => 'moodle/course:manageactivities',
    ],
    'local_coursesync_upsert_url' => [
        'classname'    => \local_coursesync\external\upsert_url::class,
        'description'  => 'Create or update a URL activity identified by its course-module idnumber.',
        'type'         => 'write',
        'capabilities' => 'moodle/course:manageactivities',
    ],
    'local_coursesync_order_section' => [
        'classname'    => \local_coursesync\external\order_section::class,
        'description'  => 'Order the given activities inside an existing section.',
        'type'         => 'write',
        'capabilities' => 'moodle/course:manageactivities',
    ],
    'local_coursesync_list_managed' => [
        'classname'    => \local_coursesync\external\list_managed::class,
        'description'  => 'List course modules whose idnumber starts with a given prefix.',
        'type'         => 'read',
        'capabilities' => 'moodle/course:manageactivities',
    ],
];

$services = [
    'Course sync from repositories' => [
        'shortname'       => 'coursesync',
        'functions'       => [
            'local_coursesync_info',
            'local_coursesync_ensure_section',
            'local_coursesync_upsert_page',
            'local_coursesync_upsert_subsection',
            'local_coursesync_upsert_url',
            'local_coursesync_order_section',
            'local_coursesync_list_managed',
            'core_course_edit_module',
            'core_webservice_get_site_info',
        ],
        'restrictedusers' => 1,
        'enabled'         => 1,
        'downloadfiles'   => 0,
        'uploadfiles'     => 0,
    ],
];
