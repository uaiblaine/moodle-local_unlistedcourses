# Read the program tables with enrol_muprog disabled on the site.
s/return enrol_is_enabled\(self::PROGRAM_ENROL\)\n            && /return /;
