<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/security/CredentialRepository.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class CredentialRepository
 *
 * @brief Creates, finds and revokes credentials. A token is 256 random bits, shown once when it
 *  is created; only its SHA-256 hash is stored and looked up (a token of that entropy needs no
 *  slow hash: there is nothing to guess).
 */

namespace APP\plugins\generic\ojsbrMcp\classes\security;

use APP\plugins\generic\ojsbrMcp\classes\migration\SchemaMigration;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;

class CredentialRepository
{
    /** Prefix of every token, so secret scanners and people recognise it. */
    public const TOKEN_PREFIX = 'ojsmcp_';

    /** A token: the prefix and 43 characters of base64url (32 random bytes). */
    public static function generateToken(): string
    {
        return self::TOKEN_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** What is shown of a token after its creation: enough to tell two apart, nothing to use. */
    public static function hintOf(string $token): string
    {
        $secret = substr($token, strlen(self::TOKEN_PREFIX));
        return self::TOKEN_PREFIX . substr($secret, 0, 4) . '…' . substr($secret, -4);
    }

    /** The shape of a token, checked before any query. */
    public static function looksLikeToken(string $token): bool
    {
        return (bool) preg_match('/^' . preg_quote(self::TOKEN_PREFIX, '/') . '[A-Za-z0-9_-]{43}$/', $token);
    }

    /**
     * Create a credential.
     *
     * @param int[] $contextIds
     * @param string[] $tools
     *
     * @return array{0: Credential, 1: string} The credential and its token (the only time it exists).
     */
    public function create(int $userId, string $name, array $contextIds, array $tools, bool $confirmWrites, ?string $expiresAt, int $createdBy): array
    {
        $token = self::generateToken();
        $id = DB::transaction(function () use ($userId, $name, $contextIds, $tools, $confirmWrites, $expiresAt, $createdBy, $token) {
            $id = (int) DB::table(SchemaMigration::TABLE_CREDENTIALS)->insertGetId([
                'user_id' => $userId,
                'name' => mb_substr(trim($name), 0, 255),
                'token_hash' => self::hashToken($token),
                'token_hint' => self::hintOf($token),
                'tools' => json_encode(array_values(array_unique($tools))),
                'confirm_writes' => $confirmWrites ? 1 : 0,
                'expires_at' => $expiresAt,
                'created_at' => Core::getCurrentDate(),
                'created_by' => $createdBy,
            ], 'credential_id');
            foreach (array_unique(array_map(intval(...), $contextIds)) as $contextId) {
                DB::table(SchemaMigration::TABLE_CREDENTIAL_CONTEXTS)->insert(['credential_id' => $id, 'context_id' => $contextId]);
            }
            return $id;
        });

        return [$this->get($id), $token];
    }

    public function get(int $id): ?Credential
    {
        $row = DB::table(SchemaMigration::TABLE_CREDENTIALS)->where('credential_id', $id)->first();
        return $row ? Credential::fromRow($row, $this->contextIdsOf([$id])[$id] ?? []) : null;
    }

    /** The credential of a token, whatever its state (the caller decides what a revoked one gets). */
    public function findByToken(string $token): ?Credential
    {
        if (!self::looksLikeToken($token)) {
            return null;
        }
        $row = DB::table(SchemaMigration::TABLE_CREDENTIALS)->where('token_hash', self::hashToken($token))->first();
        if (!$row || !hash_equals((string) $row->token_hash, self::hashToken($token))) {
            return null;
        }
        return Credential::fromRow($row, $this->contextIdsOf([(int) $row->credential_id])[(int) $row->credential_id] ?? []);
    }

    /**
     * Credentials that include one of the journals, or that belong to the user.
     *
     * @param int[]|null $contextIds null: every credential (site administrators)
     *
     * @return Credential[]
     */
    public function getMany(?array $contextIds, ?int $userId = null): array
    {
        $query = DB::table(SchemaMigration::TABLE_CREDENTIALS . ' AS c')->orderByDesc('c.credential_id');
        if ($contextIds !== null) {
            $query->where(function ($q) use ($contextIds, $userId) {
                $q->whereIn('c.credential_id', DB::table(SchemaMigration::TABLE_CREDENTIAL_CONTEXTS)
                    ->select('credential_id')
                    ->whereIn('context_id', $contextIds ?: [0]));
                if ($userId) {
                    $q->orWhere('c.user_id', $userId);
                }
            });
        }
        $rows = $query->get(['c.*']);
        $contexts = $this->contextIdsOf($rows->pluck('credential_id')->map(intval(...))->all());
        return $rows->map(fn ($row) => Credential::fromRow($row, $contexts[(int) $row->credential_id] ?? []))->all();
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, int[]>
     */
    protected function contextIdsOf(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $map = [];
        foreach (DB::table(SchemaMigration::TABLE_CREDENTIAL_CONTEXTS)->whereIn('credential_id', $ids)->get() as $row) {
            $map[(int) $row->credential_id][] = (int) $row->context_id;
        }
        return $map;
    }

    /** Revoke: the next call with the token is refused. The row stays, for the audit log. */
    public function revoke(int $id, int $revokedBy): bool
    {
        return DB::table(SchemaMigration::TABLE_CREDENTIALS)
            ->where('credential_id', $id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => Core::getCurrentDate(), 'revoked_by' => $revokedBy]) > 0;
    }

    /** Take one journal out of a credential (a manager cutting access to their journal only). */
    public function removeContext(int $id, int $contextId): bool
    {
        return DB::table(SchemaMigration::TABLE_CREDENTIAL_CONTEXTS)
            ->where('credential_id', $id)
            ->where('context_id', $contextId)
            ->delete() > 0;
    }

    /** Last use, written at most once a minute per credential. */
    public function touch(Credential $credential, ?string $ip): void
    {
        if ($credential->lastUsedAt && strtotime($credential->lastUsedAt) > time() - 60 && $credential->lastUsedIp === $ip) {
            return;
        }
        DB::table(SchemaMigration::TABLE_CREDENTIALS)
            ->where('credential_id', $credential->id)
            ->update(['last_used_at' => Core::getCurrentDate(), 'last_used_ip' => $ip ? mb_substr($ip, 0, 64) : null]);
    }
}
