{**
 * plugins/generic/ojsbrMcp/templates/manage.tpl
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * The management page: credentials, new credential, audit log, connecting a client, settings.
 *}
{extends file="layouts/backend.tpl"}

{block name="page"}
<div class="ojsbrMcp">
	<h1 class="app__pageHeading">{$pageTitle|escape}</h1>
	<p class="ojsbrMcp__intro">{translate key="plugins.generic.ojsbrMcp.intro"}</p>

	{if $ojsUnsupported && $error != $ojsUnsupported}<div class="ojsbrMcp__message ojsbrMcp__message--error" role="alert">{$ojsUnsupported|escape}</div>{/if}
	{if $error}<div class="ojsbrMcp__message ojsbrMcp__message--error" role="alert">{$error|escape}</div>{/if}
	{if $notice}<div class="ojsbrMcp__message ojsbrMcp__message--notice" role="status">{$notice|escape}</div>{/if}

	{if $newToken}
		<div class="ojsbrMcp__token" role="alert">
			<h2>{translate key="plugins.generic.ojsbrMcp.token.title" name=$newCredential->name|escape}</h2>
			<p><strong>{translate key="plugins.generic.ojsbrMcp.token.once"}</strong></p>
			<div class="ojsbrMcp__copy">
				<input type="text" readonly value="{$newToken|escape}" id="ojsbrMcpToken" class="ojsbrMcp__mono" aria-label="{translate key="plugins.generic.ojsbrMcp.token.label"}">
				<button type="button" class="pkpButton" data-ojsbr-mcp-copy="ojsbrMcpToken">{translate key="plugins.generic.ojsbrMcp.copy"}</button>
			</div>
			<p>{translate key="plugins.generic.ojsbrMcp.token.next"}</p>
		</div>
	{/if}

	<nav class="ojsbrMcp__tabs" aria-label="{$pageTitle|escape}">
		{foreach from=["credentials","create","audit","connect","settings"] item=t}
			{if $t != "settings" || $isManager}
				<a href="{$pageUrl}?tab={$t}" class="ojsbrMcp__tab{if $tab == $t} ojsbrMcp__tab--current{/if}" {if $tab == $t}aria-current="page"{/if}>{translate key="plugins.generic.ojsbrMcp.tab.$t"}</a>
			{/if}
		{/foreach}
	</nav>

	{if $tab == "credentials"}
		<section class="ojsbrMcp__panel">
			<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.credentials.scope"}</p>
			{if !$rows}
				<p>{translate key="plugins.generic.ojsbrMcp.credentials.none"}</p>
			{else}
				<div class="ojsbrMcp__tableWrap">
				<table class="ojsbrMcp__table">
					<thead><tr>
						<th>{translate key="plugins.generic.ojsbrMcp.field.name"}</th>
						<th>{translate key="plugins.generic.ojsbrMcp.field.status"}</th>
						<th>{translate key="plugins.generic.ojsbrMcp.field.account"}</th>
						<th>{translate key="plugins.generic.ojsbrMcp.field.journals"}</th>
						<th>{translate key="plugins.generic.ojsbrMcp.field.tools"}</th>
						<th>{translate key="plugins.generic.ojsbrMcp.field.token"}</th>
						<th>{translate key="plugins.generic.ojsbrMcp.field.dates"}</th>
						<th><span class="pkp_screen_reader">{translate key="common.actions"}</span></th>
					</tr></thead>
					<tbody>
					{foreach from=$rows item=row}
						{assign var=c value=$row.credential}
						<tr class="ojsbrMcp__row--{$row.status}">
							<td><strong>{$c->name|escape}</strong> <span class="ojsbrMcp__muted">#{$c->id}</span></td>
							<td><span class="ojsbrMcp__badge ojsbrMcp__badge--{$row.status}">{translate key="plugins.generic.ojsbrMcp.status.`$row.status`"}</span>
								{if $c->confirmWrites}<br><span class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.confirmWrites.short"}</span>{/if}</td>
							<td>{$row.account|escape}</td>
							<td>{', '|implode:$row.journals|escape}</td>
							<td>{translate key="plugins.generic.ojsbrMcp.toolCount" tools=$row.toolCount writes=$row.writeCount}
								<details><summary>{translate key="plugins.generic.ojsbrMcp.show"}</summary><span class="ojsbrMcp__mono">{', '|implode:$c->tools|escape}</span></details></td>
							<td class="ojsbrMcp__mono">{$c->tokenHint|escape}</td>
							<td class="ojsbrMcp__small">
								{translate key="plugins.generic.ojsbrMcp.createdOn" date=$c->createdAt|escape name=$row.createdBy|escape}<br>
								{if $c->lastUsedAt}{translate key="plugins.generic.ojsbrMcp.lastUsed" date=$c->lastUsedAt|escape}<br>{/if}
								{if $c->expiresAt}{translate key="plugins.generic.ojsbrMcp.expiresOn" date=$c->expiresAt|escape}<br>{/if}
								{if $c->revokedAt}{translate key="plugins.generic.ojsbrMcp.revokedOn" date=$c->revokedAt|escape name=$row.revokedBy|escape}{/if}
							</td>
							<td class="ojsbrMcp__actions">
								{if !$c->revokedAt && $row.permissions.revoke}
									{capture assign=confirmRevoke}{translate key="plugins.generic.ojsbrMcp.revoke.confirm" name=$c->name}{/capture}
									<form method="post" action="{$pageUrl}/revoke" data-ojsbr-mcp-confirm="{$confirmRevoke|escape}">
										<input type="hidden" name="csrfToken" value="{$csrfToken|escape}">
										<input type="hidden" name="credentialId" value="{$c->id}">
										<button type="submit" class="pkpButton pkpButton--isWarnable">{translate key="plugins.generic.ojsbrMcp.revoke"}</button>
									</form>
								{/if}
								{if !$c->revokedAt && $row.permissions.removeJournal}
									{capture assign=confirmRemove}{translate key="plugins.generic.ojsbrMcp.removeJournal.confirm" name=$c->name}{/capture}
									<form method="post" action="{$pageUrl}/removeJournal" data-ojsbr-mcp-confirm="{$confirmRemove|escape}">
										<input type="hidden" name="csrfToken" value="{$csrfToken|escape}">
										<input type="hidden" name="credentialId" value="{$c->id}">
										<button type="submit" class="pkpButton">{translate key="plugins.generic.ojsbrMcp.removeJournal"}</button>
									</form>
								{/if}
							</td>
						</tr>
					{/foreach}
					</tbody>
				</table>
				</div>
			{/if}
		</section>
	{/if}

	{if $tab == "create"}
		<section class="ojsbrMcp__panel">
			{if $ojsUnsupported}
				<p>{translate key="plugins.generic.ojsbrMcp.create.blocked"}</p>
			{elseif !$creatableContexts}
				<p>{translate key="plugins.generic.ojsbrMcp.create.noJournals"}</p>
			{else}
			<form method="post" action="{$pageUrl}/create" class="ojsbrMcp__form" autocomplete="off">
				<input type="hidden" name="csrfToken" value="{$csrfToken|escape}">
				<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.create.account" user=$mcpAccount|escape}</p>

				<label for="ojsbrMcpName">{translate key="plugins.generic.ojsbrMcp.field.name"} *</label>
				<input type="text" id="ojsbrMcpName" name="name" maxlength="255" required value="{$form.name|escape}" placeholder="{translate key="plugins.generic.ojsbrMcp.field.name.placeholder"}">

				<fieldset>
					<legend>{translate key="plugins.generic.ojsbrMcp.field.journals"} *</legend>
					{foreach from=$creatableContexts item=j}
						<label class="ojsbrMcp__check"><input type="checkbox" name="contextIds[]" value="{$j.id}" {if ($form && in_array($j.id, $form.contextIds)) || (!$form && $j.id == $mcpContextId)}checked{/if}> {$j.name|escape} <span class="ojsbrMcp__muted ojsbrMcp__mono">{$j.path|escape}</span></label>
					{/foreach}
				</fieldset>

				<fieldset class="ojsbrMcp__tools">
					<legend>{translate key="plugins.generic.ojsbrMcp.field.tools"} *</legend>
					<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.tools.help"}</p>
					<p>
						<button type="button" class="pkpButton" data-ojsbr-mcp-preset="read">{translate key="plugins.generic.ojsbrMcp.preset.read"}</button>
						<button type="button" class="pkpButton" data-ojsbr-mcp-preset="all">{translate key="plugins.generic.ojsbrMcp.preset.all"}</button>
						<button type="button" class="pkpButton" data-ojsbr-mcp-preset="none">{translate key="plugins.generic.ojsbrMcp.preset.none"}</button>
					</p>
					{foreach from=$toolGroups key=category item=tools}
						<div class="ojsbrMcp__toolGroup">
							<h3>{translate key="plugins.generic.ojsbrMcp.category.$category"}</h3>
							{if $category == "ojsbr"}<p class="ojsbrMcp__muted ojsbrMcp__small">{translate key="plugins.generic.ojsbrMcp.tools.pluginsHelp"}</p>{/if}
							{foreach from=$tools item=tool}
								<label class="ojsbrMcp__check ojsbrMcp__tool">
									<input type="checkbox" name="tools[]" value="{$tool.name|escape}" data-write="{if $tool.write}1{else}0{/if}" {if $form}{if in_array($tool.name, $form.tools)}checked{/if}{elseif !$tool.write}checked{/if}>
									<span><strong>{$tool.title|escape}</strong> <span class="ojsbrMcp__mono ojsbrMcp__muted">{$tool.name|escape}</span>
									{if !$tool.pluginActive}<span class="ojsbrMcp__badge">{translate key="plugins.generic.ojsbrMcp.tool.pluginInactive" plugin=$tool.plugin|escape}</span>{/if}
									{if $tool.write}<span class="ojsbrMcp__badge ojsbrMcp__badge--{if $tool.destructive}destructive{else}write{/if}">{if $tool.destructive}{translate key="plugins.generic.ojsbrMcp.tool.destructive"}{else}{translate key="plugins.generic.ojsbrMcp.tool.write"}{/if}</span>{/if}
									<br><span class="ojsbrMcp__small">{$tool.description|escape}</span></span>
								</label>
							{/foreach}
						</div>
					{/foreach}
				</fieldset>

				<label class="ojsbrMcp__check"><input type="checkbox" name="confirmWrites" value="1" {if !$form || $form.confirmWrites}checked{/if}> {translate key="plugins.generic.ojsbrMcp.confirmWrites"}</label>
				<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.confirmWrites.help"}</p>

				<label for="ojsbrMcpExpires">{translate key="plugins.generic.ojsbrMcp.field.expires"}</label>
				<input type="date" id="ojsbrMcpExpires" name="expiresAt" value="{$form.expires|escape}">

				<p><button type="submit" class="pkpButton pkpButton--isPrimary">{translate key="plugins.generic.ojsbrMcp.create.submit"}</button></p>
			</form>
			{/if}
		</section>
	{/if}

	{if $tab == "audit"}
		<section class="ojsbrMcp__panel">
			<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.audit.help"}</p>
			<form method="get" action="{$pageUrl}" class="ojsbrMcp__filters">
				<input type="hidden" name="tab" value="audit">
				<label>{translate key="plugins.generic.ojsbrMcp.field.credential"}
					<select name="auditCredential"><option value="">—</option>
					{foreach from=$auditCredentials item=ac}<option value="{$ac.id}" {if $auditFilters.credentialId == $ac.id}selected{/if}>#{$ac.id} {$ac.name|escape}</option>{/foreach}
					</select></label>
				<label>{translate key="plugins.generic.ojsbrMcp.field.result"}
					<select name="auditResult"><option value="">—</option>
					{foreach from=["success","preview","denied","invalid","error","unauthenticated","limited"] item=r}<option value="{$r}" {if $auditFilters.result == $r}selected{/if}>{translate key="plugins.generic.ojsbrMcp.result.$r"}</option>{/foreach}
					</select></label>
				<label>{translate key="plugins.generic.ojsbrMcp.field.tool"} <input type="text" name="auditTool" value="{$auditFilters.tool|escape}" size="18"></label>
				<label>{translate key="plugins.generic.ojsbrMcp.field.from"} <input type="date" name="auditFrom" value="{$auditFilters.dateFrom|escape}"></label>
				<label>{translate key="plugins.generic.ojsbrMcp.field.to"} <input type="date" name="auditTo" value="{$auditFilters.dateTo|escape}"></label>
				<button type="submit" class="pkpButton">{translate key="plugins.generic.ojsbrMcp.filter"}</button>
			</form>
			<p>{translate key="plugins.generic.ojsbrMcp.audit.total" total=$auditTotal}</p>
			{if $auditRows}
			<div class="ojsbrMcp__tableWrap">
			<table class="ojsbrMcp__table ojsbrMcp__table--audit">
				<thead><tr>
					<th>{translate key="plugins.generic.ojsbrMcp.field.when"}</th>
					<th>{translate key="plugins.generic.ojsbrMcp.field.credential"}</th>
					<th>{translate key="plugins.generic.ojsbrMcp.field.account"}</th>
					<th>{translate key="plugins.generic.ojsbrMcp.field.journal"}</th>
					<th>{translate key="plugins.generic.ojsbrMcp.field.operation"}</th>
					<th>{translate key="plugins.generic.ojsbrMcp.field.submission"}</th>
					<th>{translate key="plugins.generic.ojsbrMcp.field.result"}</th>
					<th>{translate key="plugins.generic.ojsbrMcp.field.details"}</th>
				</tr></thead>
				<tbody>
				{foreach from=$auditRows item=a}
					{assign var=e value=$a.entry}
					<tr>
						<td class="ojsbrMcp__small">{$e->created_at|escape}<br>{if $e->duration_ms !== null}{$e->duration_ms} ms{/if}</td>
						<td>{if $e->credential_id}#{$e->credential_id}{else}—{/if}</td>
						<td>{$a.account|escape}{if $a.actor}<br><span class="ojsbrMcp__small">{translate key="plugins.generic.ojsbrMcp.audit.by" name=$a.actor|escape}</span>{/if}</td>
						<td>{$a.journal|escape}</td>
						<td class="ojsbrMcp__mono">{if $e->tool}{$e->tool|escape}{else}{$e->event|escape}{/if}</td>
						<td>{if $e->submission_id}{$e->submission_id}{/if}</td>
						<td><span class="ojsbrMcp__badge ojsbrMcp__badge--{$e->result|escape}">{translate key="plugins.generic.ojsbrMcp.result.`$e->result`"}</span>{if $e->error_code}<br><span class="ojsbrMcp__mono ojsbrMcp__small">{$e->error_code|escape}</span>{/if}</td>
						<td class="ojsbrMcp__small">{if $e->message}{$e->message|escape}<br>{/if}{if $a.details}<span class="ojsbrMcp__mono">{$a.details|escape}</span><br>{/if}<span class="ojsbrMcp__muted">{$e->ip|escape} {$e->user_agent|escape|truncate:60}</span></td>
					</tr>
				{/foreach}
				</tbody>
			</table>
			</div>
			{if $auditPages > 1}
				<p class="ojsbrMcp__pager">
				{if $auditPage > 1}<a href="{$pageUrl}?tab=audit&amp;auditPage={$auditPage-1}&amp;auditCredential={$auditFilters.credentialId|escape:url}&amp;auditResult={$auditFilters.result|escape:url}&amp;auditTool={$auditFilters.tool|escape:url}&amp;auditFrom={$auditFilters.dateFrom|escape:url}&amp;auditTo={$auditFilters.dateTo|escape:url}">&larr;</a>{/if}
				{translate key="plugins.generic.ojsbrMcp.page" page=$auditPage pages=$auditPages}
				{if $auditPage < $auditPages}<a href="{$pageUrl}?tab=audit&amp;auditPage={$auditPage+1}&amp;auditCredential={$auditFilters.credentialId|escape:url}&amp;auditResult={$auditFilters.result|escape:url}&amp;auditTool={$auditFilters.tool|escape:url}&amp;auditFrom={$auditFilters.dateFrom|escape:url}&amp;auditTo={$auditFilters.dateTo|escape:url}">&rarr;</a>{/if}
				</p>
			{/if}
			{/if}
		</section>
	{/if}

	{if $tab == "connect"}
		<section class="ojsbrMcp__panel">
			<p>{translate key="plugins.generic.ojsbrMcp.connect.intro"}</p>
			<dl class="ojsbrMcp__endpoints">
				<dt>{translate key="plugins.generic.ojsbrMcp.connect.site"}</dt>
				<dd><code class="ojsbrMcp__mono">{$siteEndpoint|escape}</code></dd>
				<dt>{translate key="plugins.generic.ojsbrMcp.connect.journal"}</dt>
				<dd><code class="ojsbrMcp__mono">{$journalEndpoint|escape}</code></dd>
			</dl>
			<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.connect.env"}</p>

			<h3>Claude Code</h3>
<pre class="ojsbrMcp__code">export OJS_MCP_TOKEN="ojsmcp_…"
claude mcp add --transport http ojs {$siteEndpoint|escape} \
  --header "Authorization: Bearer $OJS_MCP_TOKEN"</pre>

			<h3>Codex (~/.codex/config.toml)</h3>
<pre class="ojsbrMcp__code">[mcp_servers.ojs]
url = "{$siteEndpoint|escape}"
bearer_token_env_var = "OJS_MCP_TOKEN"</pre>

			<h3>Cursor, VS Code, Windsurf, Gemini CLI (mcp.json)</h3>
<pre class="ojsbrMcp__code">{literal}{
  "mcpServers": {
    "ojs": {
      "type": "http",
      "url": "{/literal}{$siteEndpoint|escape}{literal}",
      "headers": { "Authorization": "Bearer ${OJS_MCP_TOKEN}" }
    }
  }
}{/literal}</pre>

			<h3>Claude Desktop {translate key="plugins.generic.ojsbrMcp.connect.bridge"}</h3>
<pre class="ojsbrMcp__code">{literal}{
  "mcpServers": {
    "ojs": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "{/literal}{$siteEndpoint|escape}{literal}",
               "--header", "Authorization:Bearer ${OJS_MCP_TOKEN}"],
      "env": { "OJS_MCP_TOKEN": "ojsmcp_…" }
    }
  }
}{/literal}</pre>

			<h3>{translate key="plugins.generic.ojsbrMcp.connect.test"}</h3>
<pre class="ojsbrMcp__code">curl -s {$siteEndpoint|escape} \
  -H "Authorization: Bearer $OJS_MCP_TOKEN" \
  -H "Content-Type: application/json" -H "Accept: application/json, text/event-stream" \
  -d '{literal}{"jsonrpc":"2.0","id":1,"method":"tools/list"}{/literal}'</pre>
			<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.connect.headerFallback"}</p>
		</section>
	{/if}

	{if $tab == "settings" && $isManager}
		<section class="ojsbrMcp__panel">
			<form method="post" action="{$pageUrl}/saveSettings" class="ojsbrMcp__form">
				<input type="hidden" name="csrfToken" value="{$csrfToken|escape}">
				<label class="ojsbrMcp__check"><input type="checkbox" name="allowEditors" value="1" {if $settings.allowEditors}checked{/if}> {translate key="plugins.generic.ojsbrMcp.settings.allowEditors"}</label>
				<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.settings.allowEditors.help"}</p>
				{if $isSiteAdmin}
					<h3>{translate key="plugins.generic.ojsbrMcp.settings.site"}</h3>
					<label for="ojsbrMcpRate">{translate key="plugins.generic.ojsbrMcp.settings.rateLimit"}</label>
					<input type="number" id="ojsbrMcpRate" name="rateLimit" min="0" value="{$settings.rateLimit|escape}">
					<label for="ojsbrMcpFile">{translate key="plugins.generic.ojsbrMcp.settings.maxFileMb"}</label>
					<input type="number" id="ojsbrMcpFile" name="maxFileMb" min="1" max="512" value="{$settings.maxFileMb|escape}">
				{else}
					<p class="ojsbrMcp__muted">{translate key="plugins.generic.ojsbrMcp.settings.siteReadOnly" rate=$settings.rateLimit size=$settings.maxFileMb}</p>
				{/if}
				<p><button type="submit" class="pkpButton pkpButton--isPrimary">{translate key="common.save"}</button></p>
			</form>
		</section>
	{/if}
</div>
{/block}
