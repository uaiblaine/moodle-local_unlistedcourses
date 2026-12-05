# Let an enrol_apply row on a disabled instance through to the pending and waitlisted branches.
s/if \(\(int\) \$row->instancestatus !== ENROL_INSTANCE_ENABLED\) \{/if ((int) \$row->instancestatus !== ENROL_INSTANCE_ENABLED && \$row->enrol !== 'apply') {/;
