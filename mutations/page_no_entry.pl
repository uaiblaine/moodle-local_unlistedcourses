# Without a program entry, list nothing instead of going to the course page.
s/        if \(!\$programs\) \{/        if (false) {/;
