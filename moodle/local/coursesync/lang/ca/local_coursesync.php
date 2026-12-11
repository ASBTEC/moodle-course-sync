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
 * Catalan strings for local_coursesync.
 *
 * @package    local_coursesync
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Sincronització de cursos des de repositoris';
$string['err_notapage'] = 'El mòdul amb idnumber "{$a}" existeix però no és una activitat Pàgina.';
$string['err_duplicateidnumber'] = 'Hi ha més d\'un mòdul en aquest curs amb l\'idnumber "{$a}".';
$string['err_unknownidnumber'] = 'No existeix cap mòdul amb l\'idnumber "{$a}" en aquest curs.';
$string['err_wrongtype'] = 'El mòdul amb idnumber "{$a->idnumber}" existeix però no és una activitat de tipus {$a->type}.';
$string['err_nosubsections'] = 'L\'activitat Subsecció (mod_subsection, Moodle 5.0+) no està instal·lada o està desactivada en aquest lloc.';
$string['err_nodelegatedsection'] = 'La subsecció amb idnumber "{$a}" no té secció pròpia.';
$string['err_badfile'] = 'El fitxer "{$a}" no és base64 vàlid.';
$string['privacy:metadata'] = 'El connector de sincronització de cursos no desa cap dada personal.';
