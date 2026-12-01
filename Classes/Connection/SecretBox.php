<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Connection;

/**
 * Encrypts connection secrets at rest with libsodium, keyed from the install's
 * TYPO3 encryptionKey. Never log or render the decrypted values.
 */
final class SecretBox
{
    private const CONTEXT = 'nova_publishing.connection.v1';

    public function __construct(#[\SensitiveParameter] private readonly string $encryptionKey) {}

    public static function fromGlobals(): self
    {
        $key = (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '');
        if (strlen($key) < 32) {
            throw new \RuntimeException('TYPO3 encryptionKey is missing or too short.');
        }
        return new self($key);
    }

    public function seal(#[\SensitiveParameter] string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    public function open(string $sealed): string
    {
        if ($sealed === '') {
            return '';
        }
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Stored secret is malformed.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );
        if ($plain === false) {
            throw new \RuntimeException('Stored secret cannot be decrypted (encryptionKey changed?).');
        }
        return $plain;
    }

    private function key(): string
    {
        return hash_hkdf('sha256', $this->encryptionKey, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::CONTEXT);
    }
}
