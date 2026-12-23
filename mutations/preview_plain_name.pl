# Export the cohort name in the escaped spelling. The template puts it in a
# double stash, so an ampersand in a cohort name is then escaped twice and the
# preview names a cohort nobody created.
#
# Anchored on the whole assignment, so a second formatted name added above this one
# cannot steal the substitution.
s|'name' => \\local_unlistedcourses\\local\\plaintext::format\(\$cohort->name, \$this->context\),|'name' => format_string(\$cohort->name, true, ['context' => \$this->context]),|;
