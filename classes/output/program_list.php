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
 * Course discoverability - The list of the current user's programs for one course
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_unlistedcourses\output;

use local_unlistedcourses\local\program_page;

/**
 * The programs program.php lists when a course is a step in more than one of the viewer's programs.
 *
 * Each program links to its page in tool_muprog with its state line. The course is neither read
 * nor named. A program's name is formatted in the program's own context, in its plain spelling
 * (escape off): the template's double stash escapes it once.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class program_list implements \core\output\renderable, \core\output\templatable {
    /**
     * Keep the entries to list.
     *
     * @param array $programs The programs of {@see program_page::outcome()}: programid, name, locked, opensat, contextid.
     */
    public function __construct(
        /** @var array The programs to list, in the order given. */
        private readonly array $programs
    ) {
    }

    /**
     * The template's context.
     *
     * @param \core\output\renderer_base $output The renderer.
     * @return array {programs: list of {name, url, state}}.
     */
    public function export_for_template(\core\output\renderer_base $output): array {
        $programs = [];
        foreach ($this->programs as $program) {
            $context = \core\context::instance_by_id((int) $program['contextid'], IGNORE_MISSING)
                ?: \core\context\system::instance();
            $programs[] = [
                'name' => format_string($program['name'], true, ['context' => $context, 'escape' => false]),
                'url' => program_page::program_url((int) $program['programid'])->out(false),
                'state' => self::state_line($program),
            ];
        }
        return ['programs' => $programs];
    }

    /**
     * The state line of one program entry.
     *
     * @param array $program A program entry: locked, opensat.
     * @return string The translated line.
     */
    private static function state_line(array $program): string {
        if (!$program['locked']) {
            return get_string('programstate_available', 'local_unlistedcourses');
        }
        if ($program['opensat'] > 0) {
            return get_string(
                'programstate_opens',
                'local_unlistedcourses',
                userdate($program['opensat'], get_string('strftimedatetime', 'langconfig'))
            );
        }
        return get_string('programstate_afterprevious', 'local_unlistedcourses');
    }
}
