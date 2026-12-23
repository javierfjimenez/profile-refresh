#!/bin/zsh
# usage: tools/run-workload.sh [runs=3]   (from project root, Redis up)
# Starts the fake upstream and Horizon, runs before/after N times each, prints the report.
set -e
runs=${1:-3}
logs=storage/logs/workload; mkdir -p $logs
rm -rf storage/app/workload

PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8099 tools/fake-upstream.php > $logs/fake-upstream.out 2>&1 &
fake=$!
php artisan horizon > $logs/horizon.out 2>&1 &
horizon=$!
# pkill: the built-in server's worker children outlive the parent pid.
trap 'php artisan horizon:terminate >/dev/null 2>&1; wait $horizon 2>/dev/null; pkill -f "php -S 127.0.0.1:8099 tools/fake-upstream.php"' EXIT
sleep 5

for i in $(seq 1 $runs); do
  for mode in before after; do
    echo "== $mode #$i"
    php artisan demo:workload $mode --run=$i
  done
done

php artisan demo:report
