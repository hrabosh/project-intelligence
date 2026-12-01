<?php

declare(strict_types=1);

namespace App\Source;

use Doctrine\DBAL\Connection;

final class CredentialVault
{
    private const string PREFIX = '@dashboard:';

    private const string CIPHER = 'aes-256-gcm';
    private const int NONCE_LENGTH = 12;
    private const int TAG_LENGTH = 16;

    private readonly ?string $key;

    public function __construct(private readonly Connection $db, #[\SensitiveParameter] string $key)
    {
        $this->key = preg_match('/\A[0-9a-f]{64}\z/', $key) === 1 ? hex2bin($key) ?: null : null;
    }

    public static function newReference(): string
    {
        return self::PREFIX.bin2hex(random_bytes(16));
    }

    public static function isManaged(string $reference): bool
    {
        return str_starts_with($reference, self::PREFIX);
    }

    public function isEnabled(): bool
    {
        return $this->key !== null;
    }

    public function save(string $projectId, SourceProvider $source, string $reference, #[\SensitiveParameter] string $secret): void
    {
        if ($this->key === null) {
            throw new \RuntimeException('The integration encryption key is unavailable.');
        }

        $nonce = random_bytes(self::NONCE_LENGTH);
        $ciphertext = openssl_encrypt($secret, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag, self::context($projectId, $source, $reference), self::TAG_LENGTH);
        if ($ciphertext === false) {
            throw new \RuntimeException('Could not encrypt the integration credential.');
        }

        $this->db->executeStatement(
            <<<'SQL'
                INSERT INTO source_credential (project_id, source, reference, ciphertext) VALUES (?, ?, ?, ?)
                ON CONFLICT (project_id, source) DO UPDATE SET reference = EXCLUDED.reference, ciphertext = EXCLUDED.ciphertext
                SQL,
            [$projectId, $source->value, $reference, 'v1:'.base64_encode($nonce.$tag.$ciphertext)],
        );
    }

    public function readManaged(string $projectId, SourceProvider $source, string $reference): ?string
    {
        if (!self::isManaged($reference) || $this->key === null) {
            return null;
        }
        $stored = $this->db->fetchOne(
            'SELECT ciphertext FROM source_credential WHERE project_id = ? AND source = ? AND reference = ?',
            [$projectId, $source->value, $reference],
        );
        $envelope = is_string($stored) && str_starts_with($stored, 'v1:') ? base64_decode(substr($stored, 3), true) : false;
        if ($envelope === false || strlen($envelope) <= self::NONCE_LENGTH + self::TAG_LENGTH) {
            return null;
        }

        $secret = openssl_decrypt(
            substr($envelope, self::NONCE_LENGTH + self::TAG_LENGTH),
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            substr($envelope, 0, self::NONCE_LENGTH),
            substr($envelope, self::NONCE_LENGTH, self::TAG_LENGTH),
            self::context($projectId, $source, $reference),
        );

        return $secret === false ? null : $secret;
    }

    private static function context(string $projectId, SourceProvider $source, string $reference): string
    {
        return "project-intelligence/source-credential/v1\0".$projectId."\0".$source->value."\0".$reference;
    }
}
