# Read the draft column without asking whether this build of tool_muprog has it.
s/\n            && \$dbman->field_exists\(\x27tool_muprog_program\x27, \x27draft\x27\);/;/;
