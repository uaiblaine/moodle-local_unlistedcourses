# Keep a program row whose own end has passed.
s/                AND \(ue\.timeend = 0 OR ue\.timeend > :rowend\)\n/                AND (ue.timeend = 0 OR ue.timeend < :rowend OR 1 = 1)\n/;
