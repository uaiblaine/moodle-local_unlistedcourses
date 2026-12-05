# Name the recorded administrator on the rows even when they were deleted before the cron ran, or the id names no user.
s/if \(!default_backfill::user_is_live\(\$userid\)\) \{/if (false) {/;
