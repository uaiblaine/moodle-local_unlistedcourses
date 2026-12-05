# Read the program table without asking whether it exists (field_exists() throws on a missing table).
s/            && \$dbman->table_exists\(\x27tool_muprog_program\x27\)\n//;
