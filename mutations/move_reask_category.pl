# Demote every recorded subcategory without asking again after the move.
s/\$categories = self::activated\(\$categoryanswers\);/\$categories = \$recorded['categories'];/;
