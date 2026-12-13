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

namespace local_domaincohort;

/**
 * Adds users to the configured cohort when they log in with an address of a configured domain.
 *
 * @package    local_domaincohort
 * @copyright  2026 ASBTEC - Vocalia d'Informàtica
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Runs on every login, including the first one, when SSO has just created the account.
     *
     * @param \core\event\user_loggedin $event
     */
    public static function user_loggedin(\core\event\user_loggedin $event): void {
        global $CFG, $DB;

        $cohortid = (int) get_config('local_domaincohort', 'cohortid');
        $domains = (string) get_config('local_domaincohort', 'domains');
        if (!$cohortid || trim($domains) === '') {
            return;
        }
        $user = \core_user::get_user($event->objectid, 'id, email, confirmed, deleted, suspended');
        if (!$user || !$user->confirmed || $user->deleted || $user->suspended) {
            return;
        }
        if (!self::email_matches($user->email, $domains) || !$DB->record_exists('cohort', ['id' => $cohortid])) {
            return;
        }
        require_once($CFG->dirroot . '/cohort/lib.php');
        if (!cohort_is_member($cohortid, $user->id)) {
            cohort_add_member($cohortid, $user->id);
        }
    }

    /**
     * Whether the address belongs to exactly one of the domains (subdomains do not match).
     *
     * @param string $email
     * @param string $domains separated by spaces or commas
     * @return bool
     */
    public static function email_matches(string $email, string $domains): bool {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $list = preg_split('/[\s,]+/', strtolower($domains), -1, PREG_SPLIT_NO_EMPTY);
        return in_array(strtolower(substr($email, $at + 1)), $list, true);
    }
}
