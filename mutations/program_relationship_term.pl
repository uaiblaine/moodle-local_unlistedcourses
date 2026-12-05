# Drop the program term from the relationship: a locked course is hidden again.
s/            && \(self::get_program_courses\(\[\$courseid\]\)\[\$courseid\]\[\x27locked\x27\] \?\? false\)\n/            && false\n/;
