# Order the programs of one date by id instead of name.
s/return \[\$entry\[\x27opensat\x27\], \$entry\[\x27name\x27\], \$entry\[\x27programid\x27\]\];/return [\$entry[\x27opensat\x27], \$entry[\x27programid\x27]];/;
