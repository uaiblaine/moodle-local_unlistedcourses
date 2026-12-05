# Read a row of any enrol method whose customint1 carries a program id.
s/                AND e\.enrol = :plugin\n/                AND (e.enrol = :plugin OR 1 = 1)\n/;
