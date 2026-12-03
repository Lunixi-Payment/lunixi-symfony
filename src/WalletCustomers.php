<?php
declare(strict_types=1);
namespace Lunixi\Symfony;

use Lunixi\Sdk\Exception\ConfigurationException;
use Lunixi\Sdk\LunixiClient;
use Lunixi\Sdk\Wallet\Portal\CustomerSessionLockInterface;
use Lunixi\Sdk\Wallet\Portal\CustomerSessionTokens;
use Lunixi\Sdk\Wallet\Portal\CustomerTokenStoreInterface;
use Lunixi\Sdk\Wallet\Portal\WalletPortalClient;
use Lunixi\Sdk\Wallet\WalletRoutes;

/**
 * Wallet customer sessions in Symfony: this installation's `clientInstanceId`
 * and `clientLabel`, the sealed session store, the refresh lock and a portal
 * client per customer. `$customerKey` is your own stable id of the signed-in
 * customer (for example `$programId . ':' . $externalCustomerId`), never a value
 * from the request. The bundle adds no routes or controllers.
 *
 *   $target = $customers->target($programId, $externalCustomerId);
 *   $start = $lunixi->wallet()->customerSessions->start($target + ['clientLabel' => $customers->clientLabel(), 'locale' => 'tr'], $key);
 *   $customers->saveSession($customerKey, $lunixi->wallet()->customerSessions->complete($target + ['challengeId' => $id, 'code' => $code]));
 *   $balances = $customers->portal($customerKey)->balances();
 */
final class WalletCustomers
{
    public function __construct(private readonly LunixiClient $lunixi, private readonly CustomerTokenStoreInterface $store, private readonly CustomerSessionLockInterface $lock, private readonly WalletClientInstanceId $clientInstanceId, private readonly string $clientLabel) {}
    public function clientInstanceId(): string { return $this->clientInstanceId->get(); }
    /** @throws ConfigurationException when `client_label` is not set or not valid. */
    public function clientLabel(): string
    {
        $label = trim($this->clientLabel);
        if (preg_match(WalletRoutes::CLIENT_LABEL_PATTERN, $label) !== 1) { throw new ConfigurationException('Lunixi wallet client_label must be 2-64 characters starting with a letter or digit, without < > { } " or line breaks.'); }
        return $label;
    }
    /** @return array{programId:string,externalCustomerId:string,clientInstanceId:string} the fields start, resend, complete and revoke name the customer with. */
    public function target(string $programId, string $externalCustomerId): array
    {
        return ['programId' => $programId, 'externalCustomerId' => $externalCustomerId, 'clientInstanceId' => $this->clientInstanceId()];
    }
    /** @param array<string,mixed> $issued the answer of `customerSessions->complete()`. */
    public function saveSession(string $customerKey, array $issued): CustomerSessionTokens
    {
        $tokens = CustomerSessionTokens::fromIssued($issued);
        $this->store->save($customerKey, $tokens);
        return $tokens;
    }
    public function hasSession(string $customerKey): bool
    {
        $tokens = $this->store->load($customerKey);
        return $tokens !== null && !$tokens->refreshExpired(time());
    }
    /** Your sign-out: drops the stored session, revokes nothing at Lunixi (`customerSessions->revoke()` does). */
    public function forgetSession(string $customerKey): void { $this->store->clear($customerKey); }
    public function portal(string $customerKey): WalletPortalClient { return WalletPortalClient::forCustomer($this->lunixi, $customerKey, $this->store, $this->lock); }
}
