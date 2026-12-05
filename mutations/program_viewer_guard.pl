# Let a visitor or the guest account reach the program statements.
s/        if \(self::refuses_viewer\(\)\) \{\n            return \[\];\n        \}\n        \$viewer = \(int\) \$USER->id;\n        if \(!array_key_exists\(\$viewer, self::\$programs\)\)/        \$viewer = (int) \$USER->id;\n        if (!array_key_exists(\$viewer, self::\$programs))/;
