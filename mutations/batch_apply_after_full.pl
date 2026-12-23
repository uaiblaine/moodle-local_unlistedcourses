# Let the batch call an apply method full before enrol_apply's own refusal, which comes first.
s/if \(\$reason === null && \$applied && /if (\$reason === null \&\& \$applied \&\& ((int) \$instance->customint3 <= 0 || \$live < (int) \$instance->customint3) \&\& /;
