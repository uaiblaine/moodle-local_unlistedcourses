# Count a course the program no longer holds.
s/AND EXISTS \(SELECT 1 FROM \{tool_muprog_item\} i WHERE i\.programid = p\.id AND i\.courseid = e\.courseid\)/AND 1 = 1/;
