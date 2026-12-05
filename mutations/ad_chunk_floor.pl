# Accept a chunk size below one.
s/if \(\$chunksize < 1\) \{/if (false) {/;
