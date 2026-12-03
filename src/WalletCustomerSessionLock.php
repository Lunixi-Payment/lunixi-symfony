<?php
declare(strict_types=1);
namespace Lunixi\Symfony;

use Lunixi\Sdk\Wallet\Portal\CustomerSessionLockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * The per-customer refresh lock on symfony/lock. Use a store shared by every
 * server (Redis, PDO, flock on one host); a lock a dead worker never releases
 * expires after the TTL the SDK asks for. Only the holder releases it.
 */
final class WalletCustomerSessionLock implements CustomerSessionLockInterface
{
    public const RESOURCE_PREFIX = 'lunixi.wallet_customer_session_lock.';
    /** @var array<string,LockInterface> customer key => lock this process holds */
    private array $held = [];
    public function __construct(private readonly LockFactory $locks) {}
    public static function resource(string $customerKey): string { return self::RESOURCE_PREFIX . hash('sha256', $customerKey); }
    public function acquire(string $customerKey, int $ttlSeconds): bool
    {
        $lock = $this->locks->createLock(self::resource($customerKey), (float) max(1, $ttlSeconds), false);
        if (!$lock->acquire(false)) { return false; }
        $this->held[$customerKey] = $lock;
        return true;
    }
    public function release(string $customerKey): void
    {
        $lock = $this->held[$customerKey] ?? null;
        unset($this->held[$customerKey]);
        $lock?->release();
    }
}
