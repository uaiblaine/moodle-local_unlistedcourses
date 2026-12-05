@local @local_unlistedcourses
Feature: The page that sends a user to their program for a course
  In order to find out when a course of one of my programs opens
  As a learner
  I need the program page to take me to the right place

  # No Background: the scenarios that need tool_muprog must be able to skip before anything else runs.

  Scenario: A visitor opening the program page is sent to the login page
    Given the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    When I am on the "C1" "local_unlistedcourses > Program" page
    Then "#loginbtn" "css_element" should exist
    And I should not see "Your programs"

  Scenario: A user with no program for the course ends on the course page
    Given the following "courses" exist:
      | fullname | shortname | format |
      | Course 1 | C1        | topics |
    And the following "users" exist:
      | username | firstname | lastname |
      | student1 | Sam       | Student  |
    And the following "course enrolments" exist:
      | user     | course | role    |
      | student1 | C1     | student |
    When I am on the "C1" "local_unlistedcourses > Program" page logged in as "student1"
    Then "body.path-course-view" "css_element" should exist
    And I should see "Course 1"
    And I should not see "Your programs"

  Scenario: A user with the course in two programs sees both and their state
    Given the "tool_muprog" plugin is installed
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "users" exist:
      | username | firstname | lastname |
      | student1 | Sam       | Student  |
    And the following "tool_muprog > programs" exist:
      | fullname   | idnumber | sources |
      | Onboarding | PR1      | manual  |
      | Compliance | PR2      | manual  |
    And the following "tool_muprog > program_items" exist:
      | program    | course   |
      | Onboarding | Course 1 |
      | Compliance | Course 1 |
    And the following "tool_muprog > program_allocations" exist:
      | program    | user     |
      | Onboarding | student1 |
      | Compliance | student1 |
    When I am on the "C1" "local_unlistedcourses > Program" page logged in as "student1"
    Then I should see "Your programs"
    And I should see "Available" in the "Onboarding" "list_item"
    And I should see "Available" in the "Compliance" "list_item"

  Scenario: A user with the course in exactly one program is sent to that program
    Given the "tool_muprog" plugin is installed
    And the following "courses" exist:
      | fullname | shortname |
      | Course 1 | C1        |
    And the following "users" exist:
      | username | firstname | lastname |
      | student1 | Sam       | Student  |
    And the following "tool_muprog > programs" exist:
      | fullname   | idnumber | sources |
      | Onboarding | PR1      | manual  |
    And the following "tool_muprog > program_items" exist:
      | program    | course   |
      | Onboarding | Course 1 |
    And the following "tool_muprog > program_allocations" exist:
      | program    | user     |
      | Onboarding | student1 |
    When I am on the "C1" "local_unlistedcourses > Program" page logged in as "student1"
    Then "body#page-admin-tool-muprog-my-program" "css_element" should exist
    And I should see "Onboarding"
    And I should not see "Your programs"
