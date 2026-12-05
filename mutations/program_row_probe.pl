# The bulk probe never records a program row.
s/self::\$programrow\[\$key\] = self::holds_program_row\(\$bycourse\[\$courseid\] \?\? \[\]\);/self::\$programrow[\$key] = false;/;
