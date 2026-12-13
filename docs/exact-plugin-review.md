# Exact plugin updates

A detailed inventory is available without enabling installations. Single-site exact updates also require two local adapter filters. Both are absent by default. Install adapters only after testing the site host's backup and health facilities on a disposable site.

- `td_exact_checkpoint` receives null and the run UUID. Return a short opaque restore-point ID only after confirming that a recent, restorable checkpoint covering this site's files and database is available. Return null on uncertainty. Keep provider credentials and provider responses on the site.
- `td_exact_health` receives false and the run UUID. Return boolean true only after a successful read-only, uncached check appropriate to this site's WordPress application and critical plugin function. It runs before and after installation. Any other result blocks admission or requires review.
- Other update tools, including host-initiated maintenance, must be excluded from the maintenance window. This plugin's execution lock coordinates its own handlers.
- A run with missing acknowledgement can be checked from the dashboard without resubmitting the installation. A crash can leave a lock and an unknown run. Inspect installed version, activation, health and checkpoint before an operator clears a stranded lock or resolves an ambiguous run. There is no automatic restore. A licence hold can be reassessed explicitly through the dashboard.
