<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Course discoverability - Where the program page sends the current user for a course
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_unlistedcourses\local;

use local_unlistedcourses\access;

/**
 * The decision of program.php, for the current user and one course id.
 *
 * Three outcomes, read from the viewer's own program entries for the course
 * ({@see access::get_program_courses()}), locked or not:
 *
 * - none: the course page. The course is not read here: a missing course, an unlisted one and one
 *   the viewer has no tie to get the same answer, and the course page decides what they see.
 * - one: that program's page in tool_muprog.
 * - several: the list of those programs, each with its program's context, for the page to render.
 *
 * A visitor and the guest account have no entry, so they get the course page; program.php refuses
 * them before it asks.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class program_page {
    /**
     * Where the page goes for this course, or the programs it lists.
     *
     * @param int $courseid The course id, as posted.
     * @return array {redirect: \core\url|null, programs: list of the entries of
     *         {@see access::get_program_courses()} with contextid: int added, empty unless redirect is null}.
     */
    public static function outcome(int $courseid): array {
        global $DB;

        $programs = access::get_program_courses([$courseid])[$courseid]['programs'] ?? [];
        if (!$programs) {
            return ['redirect' => new \core\url('/course/view.php', ['id' => $courseid]), 'programs' => []];
        }
        if (count($programs) === 1) {
            return ['redirect' => self::program_url($programs[0]['programid']), 'programs' => []];
        }

        // The contexts of the viewer's own programs, which their names are formatted in.
        $contexts = $DB->get_records_list(
            'tool_muprog_program',
            'id',
            array_column($programs, 'programid'),
            '',
            'id, contextid'
        );
        $listed = [];
        foreach ($programs as $program) {
            $program['contextid'] = (int) ($contexts[$program['programid']]->contextid ?? 0);
            $listed[] = $program;
        }
        return ['redirect' => null, 'programs' => $listed];
    }

    /**
     * The learner's page of one program in tool_muprog.
     *
     * @param int $programid The program id.
     * @return \core\url The address.
     */
    public static function program_url(int $programid): \core\url {
        return new \core\url('/admin/tool/muprog/my/program.php', ['id' => $programid]);
    }
}
