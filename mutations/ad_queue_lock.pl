# Look for a queued task and queue without the lock: two confirmations at once both find none.
s/\$lock = state_lock::backfill_queue\(\);/\$lock = new class { public function release(): void { } };/;
