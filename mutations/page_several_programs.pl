# Go to the first program even when there are several.
s/count\(\$programs\) === 1/count(\$programs) >= 1/;
