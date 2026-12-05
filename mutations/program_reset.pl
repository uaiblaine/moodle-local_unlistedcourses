# Keep the program memo across reset_caches(): an allocation archived meanwhile still reads as live.
s/        self::\$programs = \[\];\n        discoverability::reset_caches\(\);/        discoverability::reset_caches();/;
