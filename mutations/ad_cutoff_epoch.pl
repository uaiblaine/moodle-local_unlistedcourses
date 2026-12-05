# Accept a cutoff at or before the epoch when no record holds the current default.
s/return \$cutoff > 0 && \$cutoff <= /return \$cutoff <= /;
