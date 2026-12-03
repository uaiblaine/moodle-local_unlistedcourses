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
 * Seed the English demo data behind the CAMP screenshots (development sites only, CLI).
 *
 * Builds a "Professional development" category (idnumber UCDEMO-PD) with four courses (two listed,
 * one public, one unlisted) and an unlisted "Leadership programme 2027" subcategory (UCDEMO-LEAD)
 * with two unlisted courses and a cohort defined in that category's own context with four demo
 * learners as members, so the category page's preview reads real numbers. One learner is enrolled
 * in the unlisted Negotiation course, and a fifth, outside the cohort, in a listed course. States
 * are set through the plugin's own set_state() methods as admin, on the records this script made.
 *
 * Prefix UCDEMO: category and cohort idnumbers UCDEMO-*, course shortnames UCDEMO-*, usernames
 * ucdemo.*. Idempotent and additive: each record is found again by that prefix and created only
 * when missing; a record it did not create is never updated or deleted.
 *
 * Usage, piped to the stack's PHP CLI:
 *   docker exec -i -u www-data m503-webserver-1 php < docs/screenshots/tools/seed_camp_demo.php
 *
 * @package    local_unlistedcourses
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require('/var/www/html/config.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->dirroot . '/cohort/lib.php');

use local_unlistedcourses\category_discoverability;
use local_unlistedcourses\discoverability;

\core\session\manager::set_user(get_admin());
$generator = new testing_data_generator();

/**
 * Find a category by idnumber or create it.
 *
 * @param testing_data_generator $generator Core's generator.
 * @param string $idnumber The UCDEMO idnumber.
 * @param string $name The category name.
 * @param string $description The category description.
 * @param int $parent The parent category id.
 * @return int The category id.
 */
function ucdemo_category(
    testing_data_generator $generator,
    string $idnumber,
    string $name,
    string $description,
    int $parent
): int {
    global $DB;
    $id = $DB->get_field('course_categories', 'id', ['idnumber' => $idnumber]);
    echo ($id ? 'found   ' : 'created ') . "category {$idnumber}\n";
    if (!$id) {
        $id = $generator->create_category([
            'name' => $name,
            'idnumber' => $idnumber,
            'parent' => $parent,
            'description' => $description,
        ])->id;
    } else if (str_contains((string) $DB->get_field('course_categories', 'description', ['id' => $id]), 'Lorem ipsum')) {
        // Only a UCDEMO category still carrying the generator's placeholder text is touched.
        $DB->set_field('course_categories', 'description', $description, ['id' => $id]);
        echo "updated category {$idnumber} description\n";
    }
    return (int) $id;
}

/**
 * Find a course by shortname or create it.
 *
 * @param testing_data_generator $generator Core's generator.
 * @param string $shortname The UCDEMO shortname.
 * @param string $fullname The course name.
 * @param string $summary The course summary.
 * @param int $category The category id.
 * @return int The course id.
 */
function ucdemo_course(
    testing_data_generator $generator,
    string $shortname,
    string $fullname,
    string $summary,
    int $category
): int {
    global $DB;
    $id = $DB->get_field('course', 'id', ['shortname' => $shortname]);
    echo ($id ? 'found   ' : 'created ') . "course {$shortname}\n";
    if (!$id) {
        $id = $generator->create_course([
            'fullname' => $fullname,
            'shortname' => $shortname,
            'summary' => $summary,
            'category' => $category,
        ])->id;
    }
    return (int) $id;
}

/**
 * Find a user by username or create it.
 *
 * @param testing_data_generator $generator Core's generator.
 * @param string $username The ucdemo.* username.
 * @param string $first The first name.
 * @param string $last The last name.
 * @return int The user id.
 */
function ucdemo_user(testing_data_generator $generator, string $username, string $first, string $last): int {
    global $DB;
    $id = $DB->get_field('user', 'id', ['username' => $username]);
    echo ($id ? 'found   ' : 'created ') . "user {$username}\n";
    if (!$id) {
        $id = $generator->create_user([
            'username' => $username,
            'firstname' => $first,
            'lastname' => $last,
            'email' => $username . '@example.com',
        ])->id;
    }
    return (int) $id;
}

$pd = ucdemo_category($generator, 'UCDEMO-PD', 'Professional development', 'Short courses for people at work.', 0);
$lead = ucdemo_category(
    $generator,
    'UCDEMO-LEAD',
    'Leadership programme 2027',
    'A programme for the 2027 cohort of team leads.',
    $pd
);

$courses = [
    ['UCDEMO-PM', 'Project management essentials', 'Plan, run and close a small project.', $pd, discoverability::STATE_DEFAULT],
    ['UCDEMO-WRITE', 'Writing for impact', 'Clear emails, briefs and reports.', $pd, discoverability::STATE_DEFAULT],
    ['UCDEMO-DATA', 'Data literacy for managers', 'Read a dashboard without being misled.', $pd, discoverability::STATE_PUBLIC],
    ['UCDEMO-NEGOT', 'Negotiation for team leads', 'Prepare, bargain and agree.', $pd, discoverability::STATE_UNLISTED],
    ['UCDEMO-CHANGE', 'Leading through change', 'Carry a team through a reorganisation.', $lead, discoverability::STATE_UNLISTED],
    ['UCDEMO-COACH', 'Coaching conversations', 'Ask better questions of your team.', $lead, discoverability::STATE_UNLISTED],
];
$courseids = [];
foreach ($courses as [$shortname, $fullname, $summary, $category, $state]) {
    $courseids[$shortname] = ucdemo_course($generator, $shortname, $fullname, $summary, $category);
    if (discoverability::get_state($courseids[$shortname]) !== $state) {
        discoverability::set_state($courseids[$shortname], $state);
        echo "state   {$shortname} -> {$state}\n";
    }
}

$people = [
    'ucdemo.maya.chen' => ['Maya', 'Chen'],
    'ucdemo.liam.okafor' => ['Liam', 'Okafor'],
    'ucdemo.sofia.reyes' => ['Sofia', 'Reyes'],
    'ucdemo.noah.bennett' => ['Noah', 'Bennett'],
    'ucdemo.ava.thompson' => ['Ava', 'Thompson'],
];
$userids = [];
foreach ($people as $username => [$first, $last]) {
    $userids[$username] = ucdemo_user($generator, $username, $first, $last);
}

// The programme's cohort lives in the category's own context.
$contextid = \core\context\coursecat::instance($lead)->id;
global $DB;
$cohortid = $DB->get_field('cohort', 'id', ['idnumber' => 'UCDEMO-LEAD-COHORT', 'contextid' => $contextid]);
echo ($cohortid ? 'found   ' : 'created ') . "cohort UCDEMO-LEAD-COHORT\n";
if (!$cohortid) {
    $cohortid = $generator->create_cohort([
        'contextid' => $contextid,
        'name' => 'Leadership programme 2027 participants',
        'idnumber' => 'UCDEMO-LEAD-COHORT',
    ])->id;
}
foreach (['ucdemo.maya.chen', 'ucdemo.liam.okafor', 'ucdemo.sofia.reyes', 'ucdemo.noah.bennett'] as $username) {
    if (!$DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userids[$username]])) {
        cohort_add_member($cohortid, $userids[$username]);
        echo "created cohort member {$username}\n";
    }
}

// Enrolments: one learner in the unlisted course, one outside the cohort in a listed course.
foreach ([['ucdemo.maya.chen', 'UCDEMO-NEGOT'], ['ucdemo.ava.thompson', 'UCDEMO-PM']] as [$username, $shortname]) {
    $context = \core\context\course::instance($courseids[$shortname]);
    if (!is_enrolled($context, $userids[$username])) {
        $generator->enrol_user($userids[$username], $courseids[$shortname], 'student');
        echo "created enrolment {$username} in {$shortname}\n";
    }
}

if (category_discoverability::get_state($lead) !== category_discoverability::STATE_UNLISTED) {
    category_discoverability::set_state($lead, category_discoverability::STATE_UNLISTED);
    echo "state   UCDEMO-LEAD -> unlisted\n";
}
echo "category {$pd} course ids: " . implode(',', $courseids) . " lead category {$lead}\n";
