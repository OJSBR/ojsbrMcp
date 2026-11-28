<?php

/**
 * @file plugins/generic/ojsbrMcp/classes/migration/SchemaMigration.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SchemaMigration
 *
 * @brief The tables of the plugin: the credentials (only a SHA-256 hash of each token is kept),
 *  the journals each credential may use, and the audit log. The audit log has no foreign keys:
 *  it must outlive the credentials, users and journals it mentions.
 */

namespace APP\plugins\generic\ojsbrMcp\classes\migration;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class SchemaMigration extends Migration
{
    public const TABLE_CREDENTIALS = 'ojsbr_mcp_credentials';
    public const TABLE_CREDENTIAL_CONTEXTS = 'ojsbr_mcp_credential_contexts';
    public const TABLE_AUDIT = 'ojsbr_mcp_audit';

    /** The tables exist (a plugin folder copied by hand never ran the migration). */
    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE_CREDENTIALS)
            && Schema::hasTable(self::TABLE_CREDENTIAL_CONTEXTS)
            && Schema::hasTable(self::TABLE_AUDIT);
    }

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE_CREDENTIALS)) {
            Schema::create(self::TABLE_CREDENTIALS, function (Blueprint $table) {
                $table->comment('OJSBR MCP: named credentials of AI agents, each bound to one OJS account.');
                $table->bigIncrements('credential_id');
                $table->bigInteger('user_id')->comment('The OJS account the credential acts as.');
                $table->string('name', 255);
                $table->char('token_hash', 64)->unique()->comment('SHA-256 of the token; the token itself is never stored.');
                $table->string('token_hint', 32)->comment('First and last characters of the token, to recognise it.');
                $table->text('tools')->comment('JSON array of the tool names the credential may use.');
                $table->boolean('confirm_writes')->default(true)->comment('Write tools need a second call with confirm=true.');
                $table->dateTime('expires_at')->nullable();
                $table->dateTime('created_at');
                $table->bigInteger('created_by');
                $table->dateTime('last_used_at')->nullable();
                $table->string('last_used_ip', 64)->nullable();
                $table->dateTime('revoked_at')->nullable();
                $table->bigInteger('revoked_by')->nullable();
                $table->index(['user_id'], 'ojsbr_mcp_credentials_user_id');
            });
        }

        if (!Schema::hasTable(self::TABLE_CREDENTIAL_CONTEXTS)) {
            Schema::create(self::TABLE_CREDENTIAL_CONTEXTS, function (Blueprint $table) {
                $table->comment('OJSBR MCP: the journals each credential may use.');
                $table->bigInteger('credential_id');
                $table->bigInteger('context_id');
                $table->primary(['credential_id', 'context_id']);
                $table->index(['context_id'], 'ojsbr_mcp_credential_contexts_context_id');
            });
        }

        if (!Schema::hasTable(self::TABLE_AUDIT)) {
            Schema::create(self::TABLE_AUDIT, function (Blueprint $table) {
                $table->comment('OJSBR MCP: every tool call, refused access and failure, and every change to a credential. Never holds tokens or editorial content.');
                $table->bigIncrements('audit_id');
                $table->dateTime('created_at');
                $table->bigInteger('credential_id')->nullable();
                $table->bigInteger('user_id')->nullable()->comment('Account bound to the credential.');
                $table->bigInteger('actor_id')->nullable()->comment('Manager who changed a credential (credential events).');
                $table->bigInteger('context_id')->nullable();
                $table->string('event', 32)->comment('tool, auth, credential.create, credential.revoke, credential.journal_removed');
                $table->string('tool', 64)->nullable();
                $table->bigInteger('submission_id')->nullable();
                $table->string('result', 16)->comment('success, preview, denied, error, invalid, unauthenticated, limited');
                $table->string('error_code', 64)->nullable();
                $table->string('message', 255)->nullable();
                $table->text('details')->nullable()->comment('JSON of identifiers and options only.');
                $table->string('ip', 64)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->integer('duration_ms')->nullable();
                $table->index(['context_id', 'created_at'], 'ojsbr_mcp_audit_context');
                $table->index(['credential_id', 'created_at'], 'ojsbr_mcp_audit_credential');
                $table->index(['created_at'], 'ojsbr_mcp_audit_created');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE_AUDIT);
        Schema::dropIfExists(self::TABLE_CREDENTIAL_CONTEXTS);
        Schema::dropIfExists(self::TABLE_CREDENTIALS);
    }
}
