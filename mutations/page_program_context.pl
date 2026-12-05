# List every program in no context of its own.
s/\$program\[\x27contextid\x27\] = \(int\) \(\$contexts\[\$program\[\x27programid\x27\]\]->contextid \?\? 0\);/\$program[\x27contextid\x27] = 0;/;
