<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/security/Credential.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Credential
 *
 * @brief One named credential of an agent: the account it acts as, the journals and tools it
 *  may use. It can only narrow what the account may do in OJS, never widen it.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\security;

class Credential
{
    /**
     * @param int[] $contextIds
     * @param string[] $tools
     */
    public function __construct(
        public int $id,
        public int $userId,
        public string $name,
        public string $tokenHint,
        public array $contextIds,
        public array $tools,
        public bool $confirmWrites,
        public ?string $expiresAt,
        public string $createdAt,
        public int $createdBy,
        public ?string $lastUsedAt,
        public ?string $lastUsedIp,
        public ?string $revokedAt,
        public ?int $revokedBy,
    ) {
    }

    public static function fromRow(object $row, array $contextIds): self
    {
        $tools = json_decode((string) $row->tools, true);
        return new self(
            (int) $row->credential_id,
            (int) $row->user_id,
            (string) $row->name,
            (string) $row->token_hint,
            array_map(intval(...), $contextIds),
            is_array($tools) ? array_values(array_filter($tools, is_string(...))) : [],
            (bool) $row->confirm_writes,
            $row->expires_at,
            (string) $row->created_at,
            (int) $row->created_by,
            $row->last_used_at,
            $row->last_used_ip,
            $row->revoked_at,
            $row->revoked_by !== null ? (int) $row->revoked_by : null,
        );
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt !== null && strtotime($this->expiresAt) <= time();
    }

    public function isActive(): bool
    {
        return !$this->isRevoked() && !$this->isExpired();
    }

    public function allowsTool(string $tool): bool
    {
        return in_array($tool, $this->tools, true);
    }

    public function allowsContext(int $contextId): bool
    {
        return in_array($contextId, $this->contextIds, true);
    }

    /** Status shown on the management page. */
    public function getStatus(): string
    {
        return $this->isRevoked() ? 'revoked' : ($this->isExpired() ? 'expired' : 'active');
    }
}
