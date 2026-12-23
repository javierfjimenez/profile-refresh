<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class WorkloadReport extends Command
{
    protected $signature = 'demo:report';

    protected $description = 'Markdown report of every saved demo:workload run';

    private const METRICS = [
        'declared_successes' => 'declared successes',
        'verified_updates' => 'verified updates',
        'profiles_left_at_zero' => 'profiles left at 0 likes',
        'upstream_calls' => 'upstream calls',
        'upstream_429s' => 'of which 429',
        'attempts_per_verified_update' => 'attempts per verified update',
        'max_oldest_waiting_job_s' => 'oldest waiting job, max (s)',
        'drain_time_s' => 'last refresh finished (s)',
        'failed' => 'refreshes failed',
        'still_pending' => 'still pending at end',
    ];

    public function handle(): int
    {
        $runs = collect(glob(config('demo.results_path').'/*.json'))
            ->map(fn ($f) => json_decode(file_get_contents($f), true))
            ->sortBy(fn ($r) => [$r['mode'] === 'before' ? 0 : 1, $r['run']])
            ->values();

        if ($runs->isEmpty()) {
            $this->error('No runs saved. Run demo:workload first.');

            return self::FAILURE;
        }

        $o = $runs[0]['options'];
        $this->line('# Before / after workload');
        $this->line('');
        $this->line("Setup: account a = {$o['a_jobs']} jobs, 429 without Retry-After for {$o['rate_limit_seconds']} s then 200; account b = {$o['b_jobs']} jobs, always 200.");
        $this->line("Fake upstream latency {$o['latency_ms']} ms. Horizon: {$o['horizon_processes']} processes, one queue. Account a jobs queued first.");
        $this->line("Every profile starts at 120000 likes / revision 1. Machine: {$runs[0]['machine']}.");
        $this->line('"Verified" = stored likes and revision equal the last valid response the fake upstream sent for that profile.');

        foreach (['a', 'b'] as $account) {
            $this->line('');
            $this->line("## Account {$account}");
            $this->line('');
            $header = $runs->map(fn ($r) => "{$r['mode']} #{$r['run']}")->all();
            $this->line('| metric | '.implode(' | ', $header).' |');
            $this->line('|---|'.str_repeat('---:|', count($header)));
            foreach (self::METRICS as $key => $label) {
                $values = $runs->map(fn ($r) => $r['accounts'][$account][$key] ?? '-')->map(fn ($v) => $v === null ? '-' : $v)->all();
                $this->line("| {$label} | ".implode(' | ', $values).' |');
            }
        }

        foreach ($runs->groupBy('mode') as $mode => $group) {
            $run = $group->first();
            $this->line('');
            $this->line("## Queue over time: {$mode} #{$run['run']} (pending refreshes and oldest waiting age in s, sampled every second)");
            $this->line('');
            $this->line('| t (s) | a pending | a oldest | b pending | b oldest |');
            $this->line('|---:|---:|---:|---:|---:|');
            foreach ($run['samples'] as $s) {
                $this->line("| {$s['t']} | {$s['a_pending']} | {$s['a']} | {$s['b_pending']} | {$s['b']} |");
            }
        }

        return self::SUCCESS;
    }
}
