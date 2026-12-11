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
 * English strings for local_coursesync.
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Course sync from repositories';
$string['err_notapage'] = 'The course module with idnumber "{$a}" exists but is not a Page activity.';
$string['err_duplicateidnumber'] = 'More than one course module in this course uses idnumber "{$a}".';
$string['err_unknownidnumber'] = 'No course module with idnumber "{$a}" exists in this course.';
$string['err_wrongtype'] = 'The course module with idnumber "{$a->idnumber}" exists but is not a {$a->type} activity.';
$string['err_nosubsections'] = 'The Subsection activity (mod_subsection, Moodle 5.0+) is not installed or is disabled on this site.';
$string['err_nodelegatedsection'] = 'The subsection with idnumber "{$a}" has no section of its own.';
$string['err_badfile'] = 'File "{$a}" is not valid base64.';
$string['privacy:metadata'] = 'The Course sync plugin does not store any personal data.';
