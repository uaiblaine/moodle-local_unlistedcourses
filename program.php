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
 * Course discoverability - Send the current user to their program for a course
 *
 * Read-only. Where it goes is {@see \local_unlistedcourses\local\program_page::outcome()}: the
 * course page when the viewer holds no program entry for the course, the one program's page, or a
 * list of their programs. The course is never read here, so a missing course, an unlisted one and
 * one the viewer has no tie to get the same answer.
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_unlistedcourses\access;
use local_unlistedcourses\local\program_page;
use local_unlistedcourses\output\program_list;

// Relative on purpose: the same path resolves on the pre-split and split layouts.
require(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);

$PAGE->set_url(access::program_page_url($courseid));
$PAGE->set_context(\core\context\system::instance());
$PAGE->set_pagelayout('standard');

// A visitor goes to the login page, never logged in as the guest account; the guest account goes home.
require_login(null, false);
if (isguestuser()) {
    redirect(new \core\url('/'));
}

$outcome = program_page::outcome($courseid);
if ($outcome['redirect'] !== null) {
    redirect($outcome['redirect']);
}

$title = get_string('programs_heading', 'local_unlistedcourses');
$PAGE->set_title($title);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
echo $OUTPUT->render(new program_list($outcome['programs']));
echo $OUTPUT->footer();
