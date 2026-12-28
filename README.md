# Redis wallet

A prepaid balance in plain PHP that many requests can charge at the same time. It is a cut-down version of the API billing in my own SaaS, with the framework code taken out.

## The problem

Each API request read the balance, did its work, subtracted the cost in PHP and saved the result. Requests that ran at the same time overwrote each other. On the old code, 20 parallel calls that should have cost $0.020 took only $0.005.

## The fix

Every change to the wallet is a short Lua script (`src/Wallet.php`). Redis runs a script in one step, so nothing can happen between the read and the write.

`HINCRBYFLOAT` is one step too, but it wasn't enough here:

- The first top-up gets a bonus only if the wallet is still unused, so the script has to read before it writes.
- A wallet deleted during a call must stay deleted, and `HINCRBYFLOAT` would create it again.

## The test

`tests/race.php` charges one wallet from 10 PHP processes at once and tops it up at the same time. It also runs the old way, to show the difference.

```
$ php tests/race.php
Read and saved in PHP: 200 charges of $0.001 took $0.020 instead of $0.200 and counted 20 requests.

ok    200 parallel charges of $0.001 take exactly $0.200 and count 200 requests
ok    3 top-ups of $5 during those charges are all kept
ok    6 parallel first top-ups of $5 pay the $10 bonus once
ok    1,000 charges of $0.001 leave exactly "9", without float noise
ok    a charge does not bring back a wallet that was deleted during the call

all passed
```

It needs PHP 8, the redis extension and a local Redis.

## How it was written

Claude Code wrote most of it. I set the task and the limits, checked the result and tested it.
