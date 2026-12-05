# Read the program tables without asking whether they exist (enrol_muprog installs without tool_muprog).
s/            && \$dbman->table_exists\(\x27tool_muprog_allocation\x27\)\n//;
