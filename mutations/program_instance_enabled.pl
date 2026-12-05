# Count a row on a disabled program instance.
s/                AND e\.status = :enabled\n                AND a\.archived = 0/                AND (e.status = :enabled OR 1 = 1)\n                AND a.archived = 0/;
