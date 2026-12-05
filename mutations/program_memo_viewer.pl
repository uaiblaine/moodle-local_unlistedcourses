# Drop the viewer from the program memo: the first viewer of a request answers for every later one.
s/array_key_exists\(\$viewer, self::\$programs\)/array_key_exists(0, self::\$programs)/;
s/self::\$programs\[\$viewer\]/self::\$programs[0]/g;
