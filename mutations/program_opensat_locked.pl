# Date an entry that is not locked.
s/\(\$locked && \$timestart > \$now\)/(\$timestart > \$now)/;
