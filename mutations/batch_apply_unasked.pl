# Let the batch ignore enrol_apply's refusal of an applicant who applied through a deciding method.
s/\$plugin->allow_apply\(\$instance\) !== true\) \{\n                    \$reason = self::BLOCKED_OFF;/false) {\n                    \$reason = self::BLOCKED_OFF;/;
