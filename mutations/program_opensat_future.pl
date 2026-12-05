# Date a locked entry with a start date already past.
s/\(\$locked && \$timestart > \$now\) \? \$timestart : 0/\$locked ? \$timestart : 0/;
