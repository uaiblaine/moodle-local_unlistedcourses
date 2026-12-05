# Remember the state a call that changes nothing read without resetting the answers composed from an older one.
s/if \(array_key_exists\(\$courseid, self::\$states\) && self::\$states\[\$courseid\] !== \$state\) \{/if (false) {/;
