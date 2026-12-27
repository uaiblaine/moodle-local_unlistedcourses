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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every page, form and task, found in the tree, has its access checks stated here and present in its code.
 *
 * A new file fails until it is given its checks, or the reason it has none. This reads the code only:
 * what each check refuses is the business of the tests of its page or class.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class every_door_test extends \basic_testcase {
    /** @var string[] The globs that list the doors. The plugin has no web service; one added is a door. */
    private const GLOBS = [
        '*.php',
        'classes/external/*.php',
        'classes/form/*.php',
        'classes/local/form/*.php',
        'classes/task/*.php',
    ];

    /** Every file the globs list, with the checks it must hold in this order, or none with the reason it is no door. */
    private const DOORS = [
        'applydefault.php' => [
            '/admin_externalpage_setup\(\'local_unlistedcourses_applydefault\'\)/',
            '/require_sesskey\(\)/',
            '/default_backfill::queue\(/',
        ],
        'category.php' => [
            '/require_login\(\)/',
            '/category_access::require_discoverable\(\$id, category_discoverability::CAPABILITY_MANAGE\)/',
            '/set_heading\(\$category->get_formatted_name\(\)\)/', // Names the category.
            '/require_capability\(category_discoverability::CAPABILITY_MANAGE, \$context\)/',
            '/categorystate::save\(/',
        ],
        'lib.php' => ['/has_capability\(category_discoverability::CAPABILITY_MANAGE, \$context\)/', '/->add\(/'],
        // Answers about the viewer's own programs only, so it asks for a login and no capability.
        'program.php' => ['/require_login\(null, false\)/', '/isguestuser\(\)/', '/program_page::outcome\(/'],
        'settings.php' => ['/if \(\$hassiteconfig\)/', '/\'moodle\/site:config\'/'],
        'version.php' => [], // Not an entry script.
        'classes/local/form/categorystate.php' => ['/category_discoverability::set_state\(/'], // Which checks every change.
        'classes/task/apply_default_state.php' => [], // Queued by applydefault.php, whose confirmation asked the capability.
    ];

    /**
     * Every door with a check.
     *
     * @return array Data sets of [path relative to the plugin root].
     */
    public static function door_provider(): array {
        $cases = [];
        foreach (array_keys(array_filter(self::DOORS)) as $relative) {
            $cases[$relative] = [$relative];
        }
        return $cases;
    }

    /**
     * The list above is the tree's.
     *
     * @return void
     */
    public function test_every_door_is_listed(): void {
        $root = self::root();
        $found = [];
        foreach (self::GLOBS as $glob) {
            foreach (glob($root . '/' . $glob) as $file) {
                $found[] = substr($file, strlen($root) + 1);
            }
        }
        $this->assertEqualsCanonicalizing(array_keys(self::DOORS), $found);
    }

    /**
     * Each door holds its checks, in code and in order, the effect they guard last.
     *
     * @param string $relative The door, relative to the plugin root.
     * @return void
     */
    #[DataProvider('door_provider')]
    public function test_every_door_holds_its_checks(string $relative): void {
        $code = self::code_of($relative);
        $offset = 0;
        foreach (self::DOORS[$relative] as $check) {
            $found = preg_match($check, $code, $matches, PREG_OFFSET_CAPTURE, $offset);
            $this->assertSame(1, $found, "{$relative} does not hold {$check}, or not in its place.");
            $offset = $matches[0][1] + strlen($matches[0][0]);
        }
    }

    /**
     * A file's PHP with its comments taken out, so a check named in a comment counts for nothing.
     *
     * @param string $relative The file, relative to the plugin root.
     * @return string The code.
     */
    private static function code_of(string $relative): string {
        $code = '';
        foreach (token_get_all(file_get_contents(self::root() . '/' . $relative)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }

    /**
     * The plugin's root directory.
     *
     * @return string Its absolute path.
     */
    private static function root(): string {
        return dirname(__DIR__, 2);
    }
}
