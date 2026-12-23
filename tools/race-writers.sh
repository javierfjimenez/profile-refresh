#!/bin/zsh
# usage: tools/race-writers.sh <safe|broken>   (from project root)
# Two processes write 95 shuffled revisions each to a throwaway SQLite file.
db=$PWD/storage/framework/testing/race-evidence.sqlite
rm -f $db $db-wal $db-shm; mkdir -p ${db:h}; touch $db
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=$db CACHE_STORE=array QUEUE_CONNECTION=sync FANSAPI_KEY=
php tests/Concurrency/writer.php setup
start=$(php -r 'printf("%.3f", microtime(true)+1.5);')
php tests/Concurrency/writer.php write $1 $start 1 $(php -r 'echo implode(",", range(11,199,2));') & a=$!
php tests/Concurrency/writer.php write $1 $start 2 $(php -r 'echo implode(",", range(12,200,2));') & b=$!
wait $a $b
echo "final: $(php tests/Concurrency/writer.php show)"
rm -f $db $db-wal $db-shm
