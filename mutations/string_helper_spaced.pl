# Hand the string helper a variable, in the spelling with spaces inside the tag that Mustache reads too.
s/\{\{#str\}\}(preview_heading, local_unlistedcourses)\{\{\/str\}\}/{{# str }}$1, {{name}}{{\/ str }}/;
