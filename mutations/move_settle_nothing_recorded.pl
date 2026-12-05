# Take the site-wide lock for every deletion with a move, even one that recorded nothing.
s/ \|\| \(!\$recorded\['courses'\] && !\$recorded\['categories'\]\)//;
