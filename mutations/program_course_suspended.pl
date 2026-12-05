# Let the program lock a course another enrolment already opens.
s/\x27locked\x27 => \$state === self::RELATIONSHIP_SUSPENDED && \$anylocked,/\x27locked\x27 => \$anylocked,/;
