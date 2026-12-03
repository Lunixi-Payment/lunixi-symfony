<?php
declare(strict_types=1);
namespace Lunixi\Symfony\Tests;

use Lunixi\Sdk\Commerce\SecretBox;
use Lunixi\Sdk\Exception\ConfigurationException;
use Lunixi\Sdk\Wallet\Portal\CustomerSessionKeeper;
use Lunixi\Sdk\Wallet\Portal\CustomerSessionTokens;
use Lunixi\Sdk\Wallet\Portal\WalletPortalClient;
use Lunixi\Symfony\WalletClientInstanceId;
use Lunixi\Symfony\WalletCustomers;
use Lunixi\Symfony\WalletCustomerSessionLock;
use Lunixi\Symfony\WalletCustomerTokenStore;
use Lunixi\Symfony\LunixiBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class WalletCustomerSessionTest extends TestCase
{
    private const CUSTOMER = 'program-1:customer-42';
    private const NOW = 1_900_000_000;
    private ?TestKernel $kernel = null;
    private string $directory;

    protected function setUp(): void { $this->directory = sys_get_temp_dir() . '/lunixi-symfony-wallet-' . bin2hex(random_bytes(6)); }
    protected function tearDown(): void
    {
        if ($this->kernel !== null) { $this->kernel->shutdown(); (new Filesystem())->remove($this->kernel->testDirectory()); }
        (new Filesystem())->remove($this->directory);
    }

    public function testStoreRoundTripIsSealedAndKeyedByHash(): void
    {
        $pool = new ArrayAdapter();
        $store = $this->store($pool);
        $tokens = new CustomerSessionTokens('at_cust_round_trip', 'at_custr_round_trip', 'sess-1', self::NOW + 900, self::NOW + 86400);
        $store->save(self::CUSTOMER, $tokens);
        $raw = $pool->getItem(WalletCustomerTokenStore::itemKey(self::CUSTOMER))->get();
        self::assertIsString($raw);
        self::assertStringNotContainsString('at_custr_round_trip', $raw);
        self::assertStringNotContainsString(self::CUSTOMER, WalletCustomerTokenStore::itemKey(self::CUSTOMER));
        self::assertSame($tokens->toArray(), $store->load(self::CUSTOMER)?->toArray());
        $store->clear(self::CUSTOMER);
        self::assertNull($store->load(self::CUSTOMER));
    }

    public function testMovedDamagedOrForeignKeyRecordsReadAsNoSession(): void
    {
        $pool = new ArrayAdapter();
        $store = $this->store($pool);
        $store->save(self::CUSTOMER, new CustomerSessionTokens('at_cust_a', 'at_custr_a', 'sess-1', self::NOW + 900, self::NOW + 86400));
        $sealed = $pool->getItem(WalletCustomerTokenStore::itemKey(self::CUSTOMER))->get();
        $moved = $pool->getItem(WalletCustomerTokenStore::itemKey('program-1:someone-else'))->set($sealed);
        $pool->save($moved);
        self::assertNull($store->load('program-1:someone-else'));
        $otherKey = new WalletCustomerTokenStore($pool, new SecretBox(str_repeat('z', 32)), 30, static fn (): int => self::NOW);
        self::assertNull($otherKey->load(self::CUSTOMER));
        $pool->save($pool->getItem(WalletCustomerTokenStore::itemKey(self::CUSTOMER))->set('damaged'));
        self::assertNull($store->load(self::CUSTOMER));
    }

    public function testRefreshSkewAndExpiredRefreshToken(): void
    {
        $pool = new ArrayAdapter();
        $tokens = new CustomerSessionTokens('at_cust_s', 'at_custr_s', 'sess-1', self::NOW + 100, self::NOW + 86400);
        $this->store($pool)->save(self::CUSTOMER, $tokens);
        self::assertFalse($this->store($pool)->load(self::CUSTOMER)?->accessExpired(self::NOW));
        self::assertTrue($this->store($pool, 120)->load(self::CUSTOMER)?->accessExpired(self::NOW));
        $this->store($pool)->save(self::CUSTOMER, new CustomerSessionTokens('at_cust_s', 'at_custr_s', 'sess-1', self::NOW - 60, self::NOW));
        self::assertFalse($pool->getItem(WalletCustomerTokenStore::itemKey(self::CUSTOMER))->isHit());
        $this->expectException(ConfigurationException::class);
        $this->store($pool, 10);
    }

    public function testLockExcludesSecondHolderUntilReleased(): void
    {
        $factory = new LockFactory(new InMemoryStore());
        $lock = new WalletCustomerSessionLock($factory);
        $other = new WalletCustomerSessionLock($factory);
        self::assertTrue($lock->acquire(self::CUSTOMER, 20));
        self::assertFalse($other->acquire(self::CUSTOMER, 20));
        self::assertTrue($other->acquire('program-1:another-customer', 20));
        $other->release(self::CUSTOMER);
        self::assertFalse($other->acquire(self::CUSTOMER, 20), 'Only the holder releases the lock.');
        $lock->release(self::CUSTOMER);
        self::assertTrue($other->acquire(self::CUSTOMER, 20));
    }

    public function testKernelWiresSessionServicesAndRefreshWaitsForTheHolder(): void
    {
        $this->kernel = new TestKernel(true);
        $this->kernel->boot();
        $c = $this->kernel->getContainer();
        $customers = $c->get('test.wallet_customers');
        self::assertInstanceOf(WalletCustomers::class, $customers);
        self::assertInstanceOf(WalletCustomerTokenStore::class, $c->get('test.wallet_store'));
        self::assertInstanceOf(WalletCustomerSessionLock::class, $c->get('test.wallet_lock'));
        self::assertSame('Example Store', $customers->clientLabel());
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $customers->clientInstanceId());
        self::assertSame(['programId' => 'p', 'externalCustomerId' => 'c', 'clientInstanceId' => $customers->clientInstanceId()], $customers->target('p', 'c'));
        self::assertInstanceOf(WalletPortalClient::class, $customers->portal(self::CUSTOMER));

        $store = $c->get('test.wallet_store');
        $store->save(self::CUSTOMER, new CustomerSessionTokens('at_cust_stale', 'at_custr_stale', 'sess-1', time() - 1, time() + 86400));
        $holder = $c->get('test.wallet_lock');
        self::assertTrue($holder->acquire(self::CUSTOMER, 20));
        // A second worker with the application's own lock store (the framework's flock directory is per project).
        $waiter = new WalletCustomerSessionLock($c->get('test.lock_factory'));
        $rotated = false;
        $sleep = function () use (&$rotated, $store, $holder): void {
            if (!$rotated) { $store->save(self::CUSTOMER, new CustomerSessionTokens('at_cust_fresh', 'at_custr_fresh', 'sess-1', time() + 900, time() + 86400)); $holder->release(self::CUSTOMER); $rotated = true; }
        };
        $keeper = new CustomerSessionKeeper($c->get('test.client')->wallet()->customerSessions, $store, $waiter, null, $sleep);
        self::assertSame('at_cust_fresh', $keeper->accessToken(self::CUSTOMER));
        self::assertCount(0, $c->get('test.http')->calls, 'The refresh token is never sent while another holder rotates it.');
    }

    public function testConfigurationDefaultsLeaveSessionsDisabled(): void
    {
        $extension = (new LunixiBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $builder = new ContainerBuilder();
        $configuration = $extension->getConfiguration([], $builder);
        self::assertNotNull($configuration);
        $config = (new Processor())->processConfiguration($configuration, [['key_id' => 'synthetic-key', 'private_key' => 'synthetic-private-key']]);
        self::assertSame(['enabled' => false, 'client_instance_id' => null, 'client_instance_id_file' => '%kernel.project_dir%/var/lunixi/wallet-client-instance-id', 'client_label' => '', 'refresh_skew' => 30, 'cache_pool' => 'cache.app', 'lock_factory' => 'lock.factory', 'encryption_key' => ''], $config['wallet_customer_session']);
    }

    public function testClientInstanceIdIsGeneratedOnceAndConfiguredIdWins(): void
    {
        $path = $this->directory . '/wallet-client-instance-id';
        $first = (new WalletClientInstanceId(null, $path))->get();
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $first);
        self::assertSame($first, (new WalletClientInstanceId(null, $path))->get());
        self::assertSame($first . "\n", file_get_contents($path));
        self::assertSame('shop-eu-1.primary', (new WalletClientInstanceId('shop-eu-1.primary', $this->directory . '/other'))->get());
        self::assertFileDoesNotExist($this->directory . '/other');
        $this->expectException(ConfigurationException::class);
        (new WalletClientInstanceId('bad id', $path))->get();
    }

    private function store(ArrayAdapter $pool, int $skew = 30): WalletCustomerTokenStore
    {
        return new WalletCustomerTokenStore($pool, new SecretBox(str_repeat('w', 32)), $skew, static fn (): int => self::NOW);
    }
}
