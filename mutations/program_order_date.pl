# Order the programs by name alone, the dated ones mixed in.
s/return \[\$entry\[\x27opensat\x27\], \$entry\[\x27name\x27\], \$entry\[\x27programid\x27\]\];/return [\$entry[\x27name\x27], \$entry[\x27programid\x27]];/;
