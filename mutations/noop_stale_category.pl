# Remember the state a call that changes nothing read without resetting the answers composed from an older one.
s/if \(array_key_exists\(\$categoryid, self::\$states\) && self::\$states\[\$categoryid\] !== \$state\) \{/if (false) {/;
