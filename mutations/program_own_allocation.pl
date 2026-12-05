# Join any allocation to the program, not the viewer's own.
s/                AND a\.userid = ue\.userid\n/                AND 1 = 1\n/;
