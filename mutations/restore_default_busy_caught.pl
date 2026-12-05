# Stop catching a busy state when the restore default is written: the lock's timeout then fails the
# whole restore of a new course.
s/(get_restore_default\(\), \$userid\);\s*\} catch \()state_busy_exception/$1\\coding_exception/;
