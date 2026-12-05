# Settle without the site-wide relist lock, as if it were always busy: a relist of a category above
# that predicted before the move then writes after the settle, and the course it activates stays public.
s/\$sharedlock = state_lock::category_relist\(\);/\$sharedlock = throw new state_busy_exception();/;
