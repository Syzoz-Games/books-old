# Eight catalog savers

The host runs checkpoint-queue-workers.sh from the existing five-minute cron. It starts slots 0–7, each protected by its own singleton lock. Heartbeats and logs are separate per slot. HTTPS and restricted SSH share eight writer admission locks; Steam saves synchronously through these slots. Google Play uses eight durable queue drainers.

Checkpoint sessions use READ COMMITTED to avoid range-gap contention between unrelated batches. Explicit transaction locks, batch identity, lease tokens, atomic receipts, and deadlock rollback/retry remain in place. Queue claim uses FOR UPDATE SKIP LOCKED; a busy batch does not block other savers. Only saver zero performs periodic receipt cleanup. No catalog reset is needed.

Deployment: pause the pipeline, cancel the old GitHub run, stop the old singleton drainer, back up files and crontab, deploy the changed receivers/queue files, change cron to /bin/bash checkpoint-queue-workers.sh, resume the existing cycle, start the launcher, and dispatch through the server scheduler.

Validated 2026-12-08 in syzondmr_capacity_test: eight concurrent Play processes committed 100 batches / 5,000 games in 10.84 seconds. All 5,000 histories and 100 receipts verified; existing unknown release dates preserved under current policy. Eight concurrent Steam requests committed 16 batches / 800 games, and exact replay returned the original receipt. Initial repeatable-read test exposed contention; do not deploy only a higher slot count without the isolation and queue-claim changes.

Production backups: catalog-migration/backups/eight-savers-20261208. Initial live heartbeat: all eight savers committing, zero retry errors. Synthetic timings are not a guaranteed production throughput multiplier.

Live follow-up: the database account reported max_user_connections=30. Intake admission is now 16 (HTTPS/SSH shared), leaving eight for savers and six for other activity; it is not the previously assumed 50-connection allowance.
