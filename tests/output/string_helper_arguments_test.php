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

namespace local_unlistedcourses\output;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * No template hands a variable to the string helpers.
 *
 * Core's `{{#str}}` and `{{#cleanstr}}` render their argument, decode it as JSON when it is written as an object
 * and print the lang string they build unescaped, so a value that is not plain, or a JSON escape such as `<`,
 * becomes markup. The exporter, output class or module builds the sentence from the plain value and the template
 * prints it with a double stash, escaped once (fleet D200, defect shape K41).
 *
 * @package    local_unlistedcourses
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class string_helper_arguments_test extends \advanced_testcase {
    /**
     * Every template under templates/, at any depth, so a new one is checked the day it is added.
     *
     * @return array Template path relative to the plugin root => [path].
     */
    public static function template_provider(): array {
        $root = dirname(__DIR__, 2);
        $cases = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $root . '/templates',
            \FilesystemIterator::SKIP_DOTS
        ));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'mustache') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $cases[$relative] = [$relative];
        }
        ksort($cases);
        return $cases;
    }

    /**
     * No `{{#str}}` or `{{#cleanstr}}` argument carries a variable.
     *
     * @param string $relative Template path relative to the plugin root.
     * @return void
     */
    #[DataProvider('template_provider')]
    public function test_no_string_helper_takes_a_variable(string $relative): void {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
        foreach (self::arguments_of($source) as $argument) {
            $this->assertStringNotContainsString('{{', $argument, "$relative: a string helper argument holds a variable");
        }
    }

    /**
     * Every spelling of the helper the scan must read, and what it must not take for one.
     *
     * @return array Data sets of [template source, the arguments in it].
     */
    public static function spelling_provider(): array {
        return [
            'no spaces' => ['{{#str}}key, component, {{name}}{{/str}}', ['key, component, {{name}}']],
            'spaces inside the tags' => ['{{# str }}key, component, {{name}}{{/ str }}', ['key, component, {{name}}']],
            'cleanstr, spaced' => ['{{# cleanstr }}key, component, {{name}}{{/ cleanstr }}', ['key, component, {{name}}']],
            'spaces in one tag only' => ['{{#str}}key, component{{/ str }}', ['key, component']],
            'two helpers' => ['{{# str }}one, component{{/ str }}{{name}}{{#str}}two, component{{/str}}',
                ['one, component', 'two, component']],
            'another helper' => ['{{# quote }}{{name}}{{/ quote }}', []],
        ];
    }

    /**
     * The scan reads the helper as Mustache does, which allows spaces around its name.
     *
     * @param string $source A template's source.
     * @param array $expected The arguments in it, in order.
     * @return void
     */
    #[DataProvider('spelling_provider')]
    public function test_the_scan_reads_every_spelling_of_the_helper(string $source, array $expected): void {
        $this->assertSame($expected, self::arguments_of($source));
    }

    /**
     * What a template hands to `{{#str}}` and `{{#cleanstr}}`.
     *
     * @param string $source The template's source.
     * @return array The argument of each call, in order.
     */
    private static function arguments_of(string $source): array {
        preg_match_all('~\{\{#\s*(str|cleanstr)\s*\}\}(.*?)\{\{/\s*\1\s*\}\}~s', $source, $matches);
        return $matches[2];
    }
}
