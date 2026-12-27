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

namespace local_unlistedcourses\local;

use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Every search area of core is known: it asks for access to the course, or the guide says it names an unlisted one.
 *
 * Core's global search never asks this plugin, so an area that names courses to people with no tie to them can
 * only be documented (docs/developer-guide.md, section 7.3). An area core adds fails here until it is read.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class core_search_areas_test extends \basic_testcase {
    /** @var array Core's areas => whether a result can name a course its reader has no access to. */
    private const AREAS = [
        'core_course-course' => true,
        'core_course-customfield' => true,
        'core_course-section' => false, // Asks can_access_course().
        'core_message-message_received' => false, // Names no course.
        'core_message-message_sent' => false, // Names no course.
        'core_user-course_teacher' => true,
        'core_user-user' => false, // Names no course.
    ];

    /**
     * Core has no other area, and the guide names each one that leaks.
     *
     * @return void
     */
    public function test_every_core_area_is_known_and_the_leaking_ones_are_documented(): void {
        $areas = array_filter(
            array_keys(\core_search\manager::get_search_areas_list()),
            fn(string $areaid): bool => str_starts_with($areaid, 'core_')
        );
        $this->assertEqualsCanonicalizing(array_keys(self::AREAS), $areas);

        $guide = dirname(__DIR__, 2) . '/docs/developer-guide.md';
        if (!is_readable($guide)) {
            // The guide does not ship in the release package.
            return;
        }
        $text = file_get_contents($guide);
        foreach (array_keys(array_filter(self::AREAS)) as $areaid) {
            $classname = str_replace('-', '\\search\\', $areaid);
            // The whole class name, not the start of a longer one.
            $this->assertMatchesRegularExpression('/' . preg_quote($classname, '/') . '\b/', $text);
        }
    }
}
