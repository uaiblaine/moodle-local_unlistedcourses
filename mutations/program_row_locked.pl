# Never call a program row locked.
s/\$locked = \(int\) \$entry->status !== ENROL_USER_ACTIVE;/\$locked = false;/;
