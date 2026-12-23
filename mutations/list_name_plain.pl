# Format the program name escaped, so the template escapes it a second time.
s/\\local_unlistedcourses\\local\\plaintext::format\(\$program\[\x27name\x27\], \$context\)/format_string(\$program[\x27name\x27], true, [\x27context\x27 => \$context])/;
