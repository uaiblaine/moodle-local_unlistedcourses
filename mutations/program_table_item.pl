# Read the item table without asking whether it exists.
s/            && \$dbman->table_exists\(\x27tool_muprog_item\x27\)\n//;
