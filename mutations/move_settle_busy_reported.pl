# Stop reporting the rows still held back when the shared lock was busy.
s/if \(!\$locked\) \{/if (false) {/;
