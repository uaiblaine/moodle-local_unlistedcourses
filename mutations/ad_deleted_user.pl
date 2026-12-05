# Name the administrator on the rows even when they were deleted before the cron ran.
s/if \(\$userid > 0 && !default_backfill::user_is_live\(\$userid\)\) \{/if (false) {/;
