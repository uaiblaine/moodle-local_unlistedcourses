# Drop every program row that carries an end, one still ahead included.
s/                AND \(ue\.timeend = 0 OR ue\.timeend > :rowend\)\n/                AND (ue.timeend = 0 OR (ue.timeend > :rowend AND 1 = 0))\n/;
