<?php
/**
 * models/SetupToken.php
 *
 * Data access for tenant_setup_tokens (Module 3 / CRM-1.1 Part 2).
 * Only a SHA-256 hash of the raw token is ever persisted — the raw
 * value exists only long enough to be embedded in the setup link.
 */

declare(strict_types=1);

class SetupToken
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Hashes a raw token for lookup/storage. Never store the raw token. */
    public static function hash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    public function create(int $tenantId, int $userId, string $tokenHash, string $expiresAt): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO tenant_setup_tokens (tenant_id, user_id, token_hash, expires_at)
             VALUES (:tenant_id, :user_id, :token_hash, :expires_at)'
        );
        $stmt->execute([
            'tenant_id'  => $tenantId,
            'user_id'    => $userId,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function findByHash(string $tokenHash): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM tenant_setup_tokens WHERE token_hash = :hash LIMIT 1');
        $stmt->execute(['hash' => $tokenHash]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Atomically claims a token as used. Guards single-use with a
     * WHERE clause (not just an application-level check) so two
     * concurrent requests can never both "win" the same token.
     *
     * @return bool true if this call was the one that claimed it.
     */
    public function markUsed(int $id): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE tenant_setup_tokens
             SET used_at = NOW()
             WHERE id = :id AND used_at IS NULL AND expires_at > NOW()"
        );
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }
}
