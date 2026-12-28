<?php

declare(strict_types=1);

/**
 * Charges and tops up one wallet from many PHP processes at once, then checks
 * that no cent was lost. Needs the redis extension and a local Redis:
 *
 *   php tests/race.php
 *
 * REDIS_HOST and REDIS_PORT change where Redis is. The test makes its own keys
 * and deletes them at the end. Exit code 0 when every check passed.
 */

require __DIR__ . '/../src/Wallet.php';

$redis = new Redis();
$redis->connect(getenv('REDIS_HOST') ?: '127.0.0.1', (int) (getenv('REDIS_PORT') ?: 6379));

if (($argv[1] ?? '') === 'child') {
    child($redis, json_decode($argv[2], true));
    exit(0);
}

$prefix = 'wallet-test:' . bin2hex(random_bytes(6)) . ':';
register_shutdown_function(function () use ($redis, $prefix) {
    foreach (['naive', 'charges', 'mixed', 'bonus', 'cents', 'deleted'] as $name) {
        $redis->del($prefix . $name);
    }
});
$failed = 0;

// How it worked before: every process reads the balance, does its work and saves it.
$naive = Wallet::create($redis, $prefix . 'naive', 1);
race(array_fill(0, 10, ['do' => 'naive', 'key' => $prefix . 'naive', 'times' => 20]));
printf(
    "Read and saved in PHP: 200 charges of \$0.001 took \$%.3f instead of \$0.200 and counted %d requests.\n\n",
    1 - $naive->balance(),
    $naive->requests()
);

$wallet = Wallet::create($redis, $prefix . 'charges', 1);
race(array_fill(0, 10, ['do' => 'charge', 'key' => $prefix . 'charges', 'times' => 20]));
check(
    '200 parallel charges of $0.001 take exactly $0.200 and count 200 requests',
    same($wallet->balance(), 0.8) && $wallet->requests() === 200,
    $wallet
);

$wallet = Wallet::create($redis, $prefix . 'mixed', 1);
race(array_merge(
    array_fill(0, 10, ['do' => 'charge', 'key' => $prefix . 'mixed', 'times' => 20]),
    array_fill(0, 3, ['do' => 'topUp', 'key' => $prefix . 'mixed', 'times' => 1])
));
check('3 top-ups of $5 during those charges are all kept', same($wallet->balance(), 15.8), $wallet);

$wallet = Wallet::create($redis, $prefix . 'bonus');
race(array_fill(0, 6, ['do' => 'topUp', 'key' => $prefix . 'bonus', 'times' => 1]));
check('6 parallel first top-ups of $5 pay the $10 bonus once', same($wallet->balance(), 40), $wallet);

$wallet = Wallet::create($redis, $prefix . 'cents', 10);
for ($i = 0; $i < 1000; $i++) {
    $last = $wallet->charge(0.001);
}
check('1,000 charges of $0.001 leave exactly "9", without float noise', $last === '9', $wallet);

$wallet = Wallet::create($redis, $prefix . 'deleted', 1);
$redis->del($prefix . 'deleted');
check(
    'a charge does not bring back a wallet that was deleted during the call',
    $wallet->charge(0.001) === null && !$redis->exists($prefix . 'deleted'),
    $wallet
);

echo $failed ? "\n$failed failed\n" : "\nall passed\n";
exit($failed ? 1 : 0);

function check(string $what, bool $ok, Wallet $wallet): void
{
    global $failed;
    $failed += $ok ? 0 : 1;
    echo $ok ? "ok    $what\n" : sprintf("FAIL  %s: balance %.6f, %d requests\n", $what, $wallet->balance(), $wallet->requests());
}

function same(float $a, float $b): bool
{
    return abs($a - $b) < 0.0000005;
}

/** Runs every job in a PHP process of its own; they all start working at the same moment. */
function race(array $jobs): void
{
    $at = microtime(true) + 0.5;
    $processes = [];
    foreach ($jobs as $job) {
        $processes[] = proc_open([PHP_BINARY, __FILE__, 'child', json_encode($job + ['at' => $at])], [], $pipes);
    }
    foreach ($processes as $process) {
        if (proc_close($process) !== 0) {
            throw new RuntimeException('A child process failed.');
        }
    }
}

function child(Redis $redis, array $job): void
{
    $wallet = new Wallet($redis, $job['key']);
    while (microtime(true) < $job['at']) {
        usleep(200);
    }
    for ($i = 0; $i < $job['times']; $i++) {
        match ($job['do']) {
            'charge' => $wallet->charge(0.001),
            'topUp' => $wallet->topUp(5),
            'naive' => naiveCharge($redis, $job['key'], 0.001),
        };
    }
}

function naiveCharge(Redis $redis, string $key, float $cost): void
{
    $wallet = $redis->hGetAll($key);
    usleep(1000); // the request does its work here
    $redis->hMSet($key, ['balance' => $wallet['balance'] - $cost, 'requests' => $wallet['requests'] + 1]);
}
