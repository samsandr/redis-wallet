<?php

declare(strict_types=1);

/**
 * A prepaid balance in Redis that many requests can charge at the same time.
 *
 * Reading the balance in PHP, subtracting and saving it back loses money: two
 * requests both read $1.000, both save $0.999, and one charge is gone. A
 * top-up that lands in between can be lost the same way.
 *
 * Here every change is a Lua script. Redis runs a script in one step, so
 * nothing can happen between the read and the write.
 */
final class Wallet
{
    /** Added to the first top-up of a wallet that was never used. */
    public const WELCOME_BONUS = 10;

    /**
     * money() is how a balance is stored: rounded to 6 decimals, without
     * trailing zeros (9.999, 10, -0.002), so thousands of $0.001 charges never
     * add up float noise.
     */
    private const LUA_HELPERS = <<<'LUA'
        local function number(value) return tonumber(value) or 0 end
        local function money(dollars)
            local text = string.format('%.6f', dollars):gsub('0+$', ''):gsub('%.$', '')
            if text == '-0' then return '0' end
            return text
        end

        LUA;

    /** ARGV: dollars to take, requests to count. */
    private const LUA_CHARGE = <<<'LUA'
        if redis.call('EXISTS', KEYS[1]) == 0 then return false end
        local balance = money(number(redis.call('HGET', KEYS[1], 'balance')) - tonumber(ARGV[1]))
        redis.call('HSET', KEYS[1], 'balance', balance)
        redis.call('HINCRBY', KEYS[1], 'requests', ARGV[2])
        return balance
        LUA;

    /**
     * ARGV: dollars to add, the welcome bonus. Whether the bonus is due is
     * decided in the same step, so parallel first top-ups pay it once.
     */
    private const LUA_TOP_UP = <<<'LUA'
        if redis.call('EXISTS', KEYS[1]) == 0 then return false end
        local balance = number(redis.call('HGET', KEYS[1], 'balance'))
        if balance == 0 and number(redis.call('HGET', KEYS[1], 'requests')) == 0 then
            balance = balance + tonumber(ARGV[2])
        end
        balance = money(balance + tonumber(ARGV[1]))
        redis.call('HSET', KEYS[1], 'balance', balance)
        return balance
        LUA;

    public function __construct(private Redis $redis, private string $key)
    {
    }

    public static function create(Redis $redis, string $key, float $balance = 0): self
    {
        $redis->hMSet($key, ['balance' => self::dollars($balance), 'requests' => 0]);

        return new self($redis, $key);
    }

    /**
     * Bills a call: takes $cost from the balance and counts its requests.
     *
     * @return string|null the new balance, or null if the wallet was deleted during the call
     */
    public function charge(float $cost, int $requests = 1): ?string
    {
        return $this->run(self::LUA_CHARGE, [self::dollars($cost), $requests]);
    }

    /**
     * @return string|null the new balance, or null if there is no such wallet
     */
    public function topUp(float $sum): ?string
    {
        return $this->run(self::LUA_TOP_UP, [self::dollars($sum), self::dollars(self::WELCOME_BONUS)]);
    }

    public function balance(): float
    {
        return (float) $this->redis->hGet($this->key, 'balance');
    }

    public function requests(): int
    {
        return (int) $this->redis->hGet($this->key, 'requests');
    }

    private function run(string $script, array $args): ?string
    {
        $this->redis->clearLastError();
        $reply = $this->redis->eval(self::LUA_HELPERS . $script, [$this->key, ...$args], 1);
        // false is the scripts' answer for a missing wallet, but also what phpredis returns on an error
        if ($reply === false && ($error = $this->redis->getLastError()) !== null) {
            throw new RuntimeException('Wallet script failed: ' . $error);
        }

        return $reply === false ? null : (string) $reply;
    }

    /** Plain decimals for the scripts, whatever the locale. */
    private static function dollars(float $amount): string
    {
        return sprintf('%.6F', $amount);
    }
}
