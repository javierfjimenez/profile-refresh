#!/bin/zsh
# usage: tools/crash-test.sh   (from project root, Redis up, APP_ENV=local)
# SIGKILLs a Horizon worker after the write commits, before the ack, and shows the redelivery.
set -e
logs=storage/logs/workload; mkdir -p $logs
user="c-$(date +%s)"

PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8099 tools/fake-upstream.php > $logs/fake-upstream-crash.out 2>&1 &
php artisan horizon > $logs/horizon-crash.out 2>&1 &
horizon=$!
trap 'php artisan horizon:terminate >/dev/null 2>&1; wait $horizon 2>/dev/null; pkill -f "php -S 127.0.0.1:8099 tools/fake-upstream.php"' EXIT
sleep 5

state() { php artisan tinker --execute="$1" 2>/dev/null; }
workers() { pgrep -f "horizon:work" | sort | tr '\n' ' '; }

echo "timings: http=10s job=20s worker=30s retry_after=$(state 'echo config("queue.connections.redis.retry_after");')s overlap_lock=45s"
echo "workers before: $(workers)"
out=$(php artisan refresh:request $user --account=c --crash-after-commit)
echo "$out"
refresh=$(echo "$out" | sed -n 's/^queued refresh \([^ ]*\).*/\1/p')
start=$(date +%s)

while true; do
  now=$(( $(date +%s) - start ))
  line=$(state "\$r=App\Models\Refresh::find('$refresh'); echo \$r->status.' attempts_rows='.\$r->attempts()->count().' reserved_in_redis='.Illuminate\Support\Facades\Redis::zcard('queues:default:reserved');")
  echo "t=${now}s refresh=$line workers=$(workers)"
  grep -q "\"refresh.skipped\".*\"refresh_id\":\"$refresh\"" storage/logs/refresh.log && break
  (( now > 120 )) && { echo "TIMEOUT: no redelivery within 120 s"; exit 1; }
  sleep 5
done

echo
echo "## refresh.log for $refresh"
grep "\"refresh_id\":\"$refresh\"" storage/logs/refresh.log | php -r 'while($l=fgets(STDIN)){ $j=json_decode($l,true); $c=$j["context"]; printf("%s %-17s delivery=%-4s job=%s outcome=%s %s\n", substr($j["datetime"],11,12), $c["event"], $c["delivery"]??"-", substr($c["job_uuid"]??"-",0,8), $c["outcome"]??"-", $c["reason"]??""); }'
echo
echo "## upstream calls for $user (fake upstream log): $(grep -c "\"username\":\"$user\"" storage/app/fake-upstream.log)"
echo
php artisan profile:show $user
echo "workers after: $(workers)"
