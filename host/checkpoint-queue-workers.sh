#!/bin/bash
# Eight independent, singleton-fenced savers. Repeated cron launches are safe.
root="$(cd "$(dirname "$0")" && pwd)"
for worker in {0..7}; do
  /usr/local/bin/php "$root/checkpoint-queue-drain.php" --worker="$worker" >>"$root/checkpoint-saver-$worker.log" 2>&1 &
done
wait
