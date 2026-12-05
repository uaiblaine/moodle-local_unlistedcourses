# Never print the opening date.
s/        if \(\$program\[\x27opensat\x27\] > 0\) \{/        if (false) {/;
