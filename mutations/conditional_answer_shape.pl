# Call is_met() on whatever the engine returned.
s/\(!is_object\(\$result\) \|\| !is_callable\(\[\$result, 'is_met'\]\) \|\| \$result->is_met\(\) !== true\)/\$result->is_met() !== true/;
