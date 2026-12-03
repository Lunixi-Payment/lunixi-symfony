<?php

declare(strict_types=1);

namespace Lunixi\Symfony;

use Lunixi\Sdk\Exception\ConfigurationException;
use Lunixi\Sdk\Wallet\WalletRoutes;

/**
 * This installation's stable `clientInstanceId` for wallet customer sessions.
 *
 * A configured id wins. Otherwise a random id (32 hex characters) is created
 * once and kept in a file (default `var/lunixi/wallet-client-instance-id`);
 * concurrent first requests agree on one id (the file is created exclusively
 * and read under a shared lock). It is never
 * derived from the domain: domains change, while the sessions and revokes of
 * an installation must keep pointing at the same id.
 */
final class WalletClientInstanceId
{
    private const GENERATED_PATTERN = '/^[a-f0-9]{32}$/';
    private const WAIT_ATTEMPTS = 40;
    private const WAIT_STEP_MICROSECONDS = 50000;

    private ?string $resolved = null;

    public function __construct(
        private readonly ?string $configured,
        private readonly string $path
    ) {
    }

    /**
     * @throws ConfigurationException for a configured id outside the contract's
     *                                format, or when the id file cannot be written.
     */
    public function get(): string
    {
        return $this->resolved ??= $this->resolve();
    }

    private function resolve(): string
    {
        $configured = trim((string) $this->configured);
        if ($configured !== '') {
            if (preg_match(WalletRoutes::CLIENT_INSTANCE_ID_PATTERN, $configured) !== 1) {
                throw new ConfigurationException('Lunixi wallet client_instance_id must be 8-128 characters of [A-Za-z0-9._:-], starting with a letter or digit.');
            }

            return $configured;
        }

        $stored = $this->read();
        if ($stored !== null) {
            return $stored;
        }

        return $this->create();
    }

    private function read(): ?string
    {
        $value = $this->contents();

        return $value !== null && preg_match(self::GENERATED_PATTERN, $value) === 1 ? $value : null;
    }

    /** The trimmed file contents, read under a shared lock; null when there is no file. */
    private function contents(): ?string
    {
        if (!is_file($this->path)) {
            return null;
        }
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            throw new ConfigurationException('The Lunixi wallet client instance id file cannot be read.');
        }
        try {
            flock($handle, LOCK_SH);

            return trim((string) stream_get_contents($handle));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function create(): string
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new ConfigurationException('The Lunixi wallet client instance id directory cannot be created.');
        }

        $fresh = bin2hex(random_bytes(16));
        $handle = @fopen($this->path, 'xb');
        if ($handle === false) {
            return $this->awaitWinner($fresh);
        }

        try {
            flock($handle, LOCK_EX);
            $written = fwrite($handle, $fresh . "\n");
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        if ($written === false) {
            throw new ConfigurationException('The Lunixi wallet client instance id file cannot be written.');
        }
        @chmod($this->path, 0600);

        return $fresh;
    }

    /**
     * Another request created the file first: use its id once it is written.
     * An empty file is still being written; a malformed one (or one left empty)
     * was never handed out as an id, so replacing it moves no session.
     */
    private function awaitWinner(string $fresh): string
    {
        for ($attempt = 0; $attempt < self::WAIT_ATTEMPTS; $attempt++) {
            $current = $this->contents();
            if ($current === null) {
                break;
            }
            if (preg_match(self::GENERATED_PATTERN, $current) === 1) {
                return $current;
            }
            if ($current !== '') {
                return $this->replace($fresh);
            }
            usleep(self::WAIT_STEP_MICROSECONDS);
        }
        if ($this->contents() === '') {
            // Left empty by a request that died while writing it.
            return $this->replace($fresh);
        }

        throw new ConfigurationException('The Lunixi wallet client instance id file cannot be written.');
    }

    private function replace(string $fresh): string
    {
        $handle = @fopen($this->path, 'c+b');
        if ($handle === false) {
            throw new ConfigurationException('The Lunixi wallet client instance id file cannot be written.');
        }
        try {
            flock($handle, LOCK_EX);
            $current = trim((string) stream_get_contents($handle));
            if (preg_match(self::GENERATED_PATTERN, $current) === 1) {
                // Another request replaced it meanwhile: use its id.
                return $current;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $fresh . "\n");
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return $fresh;
    }
}
