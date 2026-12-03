<?php
declare(strict_types=1);
namespace Lunixi\Symfony;

use Lunixi\Sdk\Commerce\SecretBox;
use Lunixi\Sdk\Exception\ConfigurationException;
use Lunixi\Sdk\Wallet\Portal\CustomerSessionTokens;
use Lunixi\Sdk\Wallet\Portal\CustomerTokenStoreInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Wallet customer sessions in a private PSR-6 cache pool, sealed with a
 * separate 32-byte key (`wallet_customer_session.encryption_key`). The item key
 * is a hash of the customer key and the sealed value carries that hash, so a
 * record copied under another customer reads as "no session"; so does one
 * that cannot be opened (key rotation, damage). An item lives until its
 * refresh token expires. A refresh skew above the SDK's 30 seconds is applied
 * when a session is read; the stored expiry is never changed.
 */
final class WalletCustomerTokenStore implements CustomerTokenStoreInterface
{
    public const KEY_PREFIX = 'lunixi.wallet_customer_session.';
    private const FORMAT = 1;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock Epoch seconds (tests pin it). */
    public function __construct(private readonly CacheItemPoolInterface $pool, private readonly SecretBox $box, private readonly int $refreshSkew = CustomerSessionTokens::ACCESS_SKEW_SECONDS, ?\Closure $clock = null)
    {
        if ($refreshSkew < CustomerSessionTokens::ACCESS_SKEW_SECONDS || $refreshSkew > 600) { throw new ConfigurationException('Lunixi wallet refresh_skew must be between 30 and 600 seconds.'); }
        $this->clock = $clock ?? static fn (): int => time();
    }
    public static function itemKey(string $customerKey): string { return self::KEY_PREFIX . hash('sha256', $customerKey); }
    public function load(string $customerKey): ?CustomerSessionTokens
    {
        $item = $this->pool->getItem(self::itemKey($customerKey));
        $sealed = $item->isHit() ? $item->get() : null;
        if (!is_string($sealed) || $sealed === '') { return null; }
        try {
            $record = json_decode($this->box->decrypt($sealed), true, 4, JSON_THROW_ON_ERROR);
        } catch (\RuntimeException | \JsonException) {
            return null;
        }
        if (!is_array($record) || ($record['format'] ?? null) !== self::FORMAT || !is_string($record['customer'] ?? null) || !hash_equals(hash('sha256', $customerKey), $record['customer'])) { return null; }
        $tokens = CustomerSessionTokens::fromArray($record['tokens'] ?? null);
        return $tokens === null ? null : $this->withSkew($tokens);
    }
    /** @throws \RuntimeException when the pool does not take the value: the new pair would be lost and the session with it. */
    public function save(string $customerKey, CustomerSessionTokens $tokens): void
    {
        $ttl = $tokens->refreshExpiresAt() - ($this->clock)();
        if ($ttl <= 0) { $this->clear($customerKey); return; }
        $sealed = $this->box->encrypt(json_encode(['format' => self::FORMAT, 'customer' => hash('sha256', $customerKey), 'tokens' => $tokens->toArray()], JSON_THROW_ON_ERROR));
        $item = $this->pool->getItem(self::itemKey($customerKey));
        $item->set($sealed)->expiresAfter($ttl);
        if (!$this->pool->save($item)) { throw new \RuntimeException('The wallet customer session could not be written to the cache pool.'); }
    }
    public function clear(string $customerKey): void { $this->pool->deleteItem(self::itemKey($customerKey)); }
    private function withSkew(CustomerSessionTokens $tokens): CustomerSessionTokens
    {
        $extra = $this->refreshSkew - CustomerSessionTokens::ACCESS_SKEW_SECONDS;
        return $extra === 0 ? $tokens : new CustomerSessionTokens($tokens->accessToken(), $tokens->refreshToken(), $tokens->sessionId(), $tokens->accessExpiresAt() - $extra, $tokens->refreshExpiresAt());
    }
}
