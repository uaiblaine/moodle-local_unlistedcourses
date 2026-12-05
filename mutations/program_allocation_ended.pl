# Count an allocation whose end date has passed.
s/AND \(a\.timeend IS NULL OR a\.timeend > :now\)/AND (a.timeend IS NULL OR a.timeend > :now OR 1 = 1)/;
