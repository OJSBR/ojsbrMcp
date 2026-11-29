# OJSBR MCP — OJS plugin

[![OJS](https://img.shields.io/badge/OJS-3.5-brightgreen)](https://pkp.sfu.ca/ojs/)
[![Version](https://img.shields.io/badge/version-5.2.0.0-blue)](version.xml)
[![License](https://img.shields.io/badge/license-GPL--3.0-lightgrey)](LICENSE)
[![MCP](https://img.shields.io/badge/MCP-2025--11--25-purple)](https://modelcontextprotocol.io)

**⬇️ Install package:** [OJS 3.5](https://github.com/OJSBR/ojsbrMcp/releases/download/5.2.0.0/ojsbrMcp-5.2.0.0.tar.gz) — or browse all [Releases](../../releases).

A generic plugin for **Open Journal Systems (OJS) 3.5** that puts a **[Model Context Protocol](https://modelcontextprotocol.io) (MCP) server inside OJS**, so AI agents — **Codex, Claude Code, Cursor, VS Code, Gemini CLI, Claude Desktop** and any other MCP client — can do the work of a journal editor and manager through 108 tools, including the other OJSBR plugins installed in the journal: read the editorial dashboard, open submissions, take decisions, invite reviewers, talk to authors, edit metadata, publish, deposit DOIs, manage people, journal settings and payments.

- **One credential per agent**, as many as needed ("Codex – production", "Cloud – staging"…), each with **its own journals and its own tools**.
- A credential **acts as the OJS account of the person who created it** and can only **narrow** what that account may do. The account's roles, assignments and state are read again **at every call**.
- **Every call is audited** — refused and failed ones included — without tokens or editorial content.
- Tools that change OJS **return a preview first** and only apply on a second call with `confirm=true`, after the person approves.

> **Developed and maintained by [OJSBR](https://ojsbr.com).** Private for now.

*Português: [resumo em português](#resumo-em-português) no fim.*

## Compatibility & branches

| Application | Branch | Plugin release | Tested on |
|-------------|--------|----------------|-----------|
| OJS 3.5.x | [`stable-3_5_0`](../../tree/stable-3_5_0) *(default)* | 5.2.0.0 | OJS **3.5.0.6** (pkp-lib 3_5_0-6), PHP 8.3, MariaDB 11.4 |

The first number of the version names the OJS line (5 = OJS 3.5). OMP and OPS are not supported.

**Minimum OJS: 3.5.0.6.** On an older OJS 3.5 the plugin installs and its page opens, but it shows a warning, credentials cannot be created and every tool call returns an error (`ojs_unsupported`) that tells the agent why, until OJS is updated. Agents still connect, so they can pass the reason on instead of reporting a server that is down. Some tools use core functions that older releases lack.

## How it works

```
 MCP client (Codex, Claude Code…)           OJS 3.5
 ───────────────────────────────           ─────────────────────────────────────────────────────
 POST /index.php/index/api/v1/mcp   ──►    plugin API controller (Streamable HTTP, JSON-RPC 2.0)
 Authorization: Bearer ojsmcp_…             1. token → credential (SHA-256 lookup), not revoked/expired
                                            2. bound account exists and is not disabled
                                            3. journal ∈ credential ∩ plugin enabled ∩ account has an editorial role now
                                            4. tool ∈ credential ∩ tool's roles ∩ account's roles in that journal
                                            5. submission belongs to that journal (checked on the server)
                                               and the account can open it (Repo::user()->getAccessibleWorkflowStages)
                                            6. the core's own checks for the action (DecisionAllowedPolicy,
                                               canEditPublication, QueriesAccessHelper, file stage access…)
                                            7. run as the account, inside that journal → audit entry
```

- **Endpoints** (Streamable HTTP; stateless — no `Mcp-Session-Id`):
  - `[index.php]/index/api/v1/mcp` — every journal of the credential (tools take `journal`).
  - `[index.php]/{journal}/api/v1/mcp` — that journal only (`journal` optional).
- **Methods:** `initialize`, `ping`, `tools/list`, `tools/call` (and empty `resources/list`, `prompts/list`). Protocol revisions 2025-11-25, 2025-06-18, 2025-03-26 and 2024-11-05; batches accepted.
- **Responses:** a request whose `Accept` header includes `text/event-stream` (what Codex, Claude Code and the official SDKs send) is answered as a **Server-Sent Events stream**: when the request carries `params._meta.progressToken`, the tool's `notifications/progress` events are sent while it runs (text extraction, DOI assignment and deposit, issue publication), then the JSON-RPC response. Other clients get a single `application/json` response. Server-initiated streams (`GET`) are not offered (405), as the protocol allows.
- **Discovery is filtered:** `tools/list` shows only the tools enabled for the credential that the account could use in one of its journals. Every call is authorised again anyway.
- **The core does the work.** Tools call the same repositories, forms and policies as the OJS screens and REST API (decision steps and emails, `AddParticipantForm`, the reviewer forms, `Repo::publication()->publish()`…), so emails, notifications and the activity log are the ones OJS produces, and the account is recorded as the editor, sender or uploader.
- Nothing in the OJS core is changed.

## Credentials

![Credentials of a journal: name, status, account, journals, tools, token hint, dates, revoke](docs/credentials-pt_BR.jpg)
<sub>Test data on the OJSBR development installation (Portuguese interface).</sub>

**Settings › MCP (AI agents)** (also *Credentials and audit* in the plugin's row of the plugins list).

| Who | Sees | Can |
|-----|------|-----|
| Site administrator | every credential and audit entry | create (any journal with the plugin on), revoke any |
| Journal manager | credentials that include the journal, and their own; the journal's audit log | create for journals they manage; revoke credentials whose journals they all manage; **take their journal out** of any credential |
| Section editor / assistant | their own credentials and their audit | create for themselves — only if the journal enables it in *Settings* |

![New credential: name, journals, tools by category with presets](docs/create-pt_BR.jpg)

- A credential is **named**, bound to the **creator's account**, has a list of **journals**, a list of **tools** (grouped by category, with *Read only* / *Full editor* presets; titles and descriptions in English, Portuguese and Spanish), an optional **expiry date**, and the **confirmation** option (on by default).
- The **token** (`ojsmcp_` + 256 random bits, base64url) is shown **once**, in the response to the creation form (never in an address). Only its **SHA-256** is stored; the list shows a hint (`ojsmcp_AbCd…wxyz`).
- **Revocation** applies on the next call and only to that credential. Revoked credentials stay listed (and audited).
- Authentication: `Authorization: Bearer <token>`. For servers that strip that header (some Apache/PHP-FPM setups) the plugin also reads `X-MCP-Token`, or add to `.htaccess`: `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`.

## Tools

✎ changes OJS (preview first, then `confirm=true`) · ⚠ sensitive (decisions, removals, publishing).

| Category | Tool | | What it does |
|---|---|---|---|
| journal | `list_journals` |  | Journals this credential can use now, with the roles of the bound OJS account in each. Use the "path" as the "journal" argument of the other tools. |
| journal | `get_journal` |  | Settings of a journal an editor works with: sections, user groups (for assigning participants), file types (genres), review defaults, languages and contact. |
| submissions | `list_submissions` |  | Submissions of a journal visible to the account, paginated. "view" gives exactly the lists of the editorial dashboard (e.g. needs-editor, reviews-overdue, revisions-submitted); the other filters narrow it. Returns itemsMax (total after filters) and items. |
| submissions | `get_submission` |  | Editorial metadata of a submission: current version (title, abstract, keywords, authors, section, issue, license, DOI, galleys) and the list of its versions. |
| submissions | `get_submission_workflow` |  | Where a submission is in the workflow: stage, status, review rounds, decisions taken, participants of each stage, the stages the account works on, and the decisions the account may record now. |
| submissions | `check_submission_requirements` |  | Run the checks OJS makes when a submission is submitted (required metadata, languages, files, contributors), including those added by plugins such as requiredAuthorMetadata and requiredMultilingualMetadata, and list what is missing. Editors may be exempt from some plugin rules. |
| submissions | `get_submission_history` |  | The activity log of a submission (assignments, decisions, files, emails sent), newest first. |
| workflow | `record_decision` | ✎⚠ | Record an editorial decision on a submission (send to review, request revisions, accept, decline, send to production, recommendations...). The decision must belong to the current stage; get_submission_workflow lists the ones the account may take now. Sends the decision emails of the journal unless skipped, and copies the selected files to the next stage. |
| workflow | `assign_participant` | ✎ | Assign a user to a submission in a user group (editor, section editor, copyeditor, layout editor, proofreader...) or change the options of an existing assignment. The user must belong to the user group, and the group must take part in the stage. Optionally sends the user a message (opens a discussion). |
| workflow | `remove_participant` | ✎⚠ | Remove a participant assignment (stageAssignmentId from get_submission_workflow). |
| review | `list_reviews` |  | Review rounds of a submission and, in each, the reviewers with status, method, dates (assigned, response due, review due, completed), recommendation and whether the editor has confirmed the review. |
| review | `get_review` |  | A review: recommendation, comments for author and editor, review form answers, competing interests and attached files. |
| review | `search_reviewers` |  | Reviewers of the journal with their workload and history (active and completed reviews, declined, average days, last assignment, rating) and review interests. Excludes people already reviewing the submission when submissionId is given. |
| review | `assign_reviewer` | ✎ | Invite a reviewer to the current review round, with due dates, review method, the review files they may see and the request email (journal template unless replaced). |
| review | `update_review_assignment` | ✎ | Change the due dates, review method, review form or visible files of a review assignment (the reviewer is notified when dates or method change). |
| review | `remind_reviewer` | ✎ | Send the reviewer a reminder (REVIEW_REMIND template unless replaced). |
| review | `unassign_reviewer` | ✎⚠ | Cancel a review the reviewer accepted, or remove an invitation not yet answered. Notifies the reviewer unless sendEmail=false. |
| review | `reinstate_reviewer` | ✎ | Reinstate a cancelled review. Notifies the reviewer unless sendEmail=false. |
| review | `confirm_review` | ✎ | Mark a review as read and considered by the editor (as the "Confirm" button does), optionally rating the reviewer (1-5), and optionally thank the reviewer by email. |
| discussions | `list_discussions` |  | Discussions visible to the account: subject, stage, participants, number of messages, open or closed, last activity and who wrote last. With `submissionId`, those of the submission; without it, those of the whole journal (open ones by default, most recent first, paged). `awaitingReply=true` lists the open discussions the account takes part in whose latest message is from someone else. |
| discussions | `get_discussion` |  | All messages of a discussion, with author, date and attached files. |
| discussions | `create_discussion` | ✎ | Start a discussion on a stage of a submission with participants of that stage (editors, authors, copyeditors...). Each participant is notified by email. |
| discussions | `reply_discussion` | ✎ | Add a message to a discussion; the other participants are notified by email. Replying to a closed discussion reopens it. |
| discussions | `set_discussion_status` | ✎ | Close or reopen a discussion. |
| publication | `update_publication_metadata` | ✎ | Change the metadata of an unpublished version (title, abstract, keywords, section, pages, license, references...). A published version cannot be changed: create a new version first. |
| publication | `update_contributor` | ✎ | Change a contributor (author) of an unpublished version: names, email, country, URL, biography, competing interests, listing in browse. |
| publication | `publish_publication` | ✎⚠ | Publish a version, or schedule it in an unpublished issue. Pass issueId to assign the issue first. OJS checks its publishing requirements (issue, section, required metadata) and reports what is missing. |
| publication | `unpublish_publication` | ✎⚠ | Take a published or scheduled version off the site (it returns to unpublished). |
| publication | `create_publication_version` | ✎ | Create a new version of a published submission, to correct its metadata or files. The participants are notified. |
| files | `list_submission_files` |  | Files of a submission the account may read, by file stage (submission, review_file, review_revision, final, copyedit, production_ready, proof...), with name, type, size, genre and uploader. |
| files | `get_submission_file` |  | Contents of a submission file: "text" extracts the text (PDF, Word, HTML, XML, plain text) with the parsers OJS uses for search; "file" returns the file itself (base64) up to the size limit. |
| files | `upload_submission_file` | ✎ | Upload a file to a file stage of a submission (e.g. a copyedited version, a production-ready file, a file for review). Content in base64. |
| files | `create_galley` | ✎ | Add a galley (PDF, HTML, XML...) to a version in production, with an uploaded file (base64) or a remote URL. |
| issues | `list_issues` |  | Issues of the journal (published, future or both), newest first, with volume, number, year, title and dates. |
| issues | `get_issue` |  | An issue with its table of contents: sections and, in each, the articles (submission ID, title, authors, pages, status). |
| issues | `create_issue` | ✎ | Create a future (unpublished) issue. |
| issues | `publish_issue` | ✎⚠ | Publish a future issue: it becomes the current issue and every article scheduled in it goes online. Readers are not notified by this tool. |
| dois | `list_dois` |  | DOIs of the articles of the journal with their deposit state (unregistered, submitted, registered, error, stale), the registration agency configured and the DOI prefix. Filter by state or submission. |
| dois | `assign_dois` | ✎ | Create the DOIs of submissions (article, and galleys when enabled) with the journal's DOI prefix and suffix pattern. |
| dois | `deposit_dois` | ✎⚠ | Deposit the DOIs of published submissions with the registration agency configured for the journal. The deposit runs as a queued job; list_dois shows the state (submitted, then registered or error). |
| dois | `mark_dois` | ✎ | Mark the DOIs of published submissions as registered (deposited outside OJS), unregistered, or stale (metadata changed, needs a new deposit). |
| users | `search_users` |  | People with a role in the journal, by name, email or user group, with their user groups (to pick userId and userGroupId for assign_participant). |
| users | `get_user` |  | A user of the journal: names, email, affiliation, ORCID, country, review interests, the user groups the person has in this journal (with dates), whether the account is disabled, registration and last login. |
| users | `invite_user` | ✎ | Invite a person to one or more user groups of the journal with the OJS invitation flow: the person receives an email and accepts (creating an account if needed). Give an email for someone new, or userId for an existing account. |
| users | `assign_user_roles` | ✎ | Add an existing account to user groups of the journal directly (no invitation), e.g. make a registered user a reviewer. |
| users | `remove_user_roles` | ✎⚠ | End the membership of a user in user groups of the journal (the history of past roles is kept, as in OJS 3.5). |
| users | `set_user_status` | ✎⚠ | Disable an account (the person can no longer log in) or enable it again. Only for accounts the bound account may administer. |
| users | `update_user` | ✎ | Change the profile of an account: names, email, affiliation, country, ORCID URL, phone, biography, review interests. Only for accounts the bound account may administer. |
| settings | `get_journal_settings` |  | The editable settings of the journal: names and description, about, author and review guidelines, submission checklist, policies (copyright, privacy, open access, competing interests), contact and support, ISSN, publisher, review defaults, license, whether submissions are open. |
| settings | `update_journal_settings` | ✎ | Change settings of the journal (only the keys given; multilingual texts replace the given locales). Validated by OJS as in the settings forms. |
| settings | `create_section` | ✎ | Create a section of the journal. |
| settings | `update_section` | ✎ | Change a section (sectionId from get_journal): titles, policy, open or closed to submissions, peer review, abstract word limit. |
| payments | `get_payment_settings` |  | Whether payments are on, the currency, each fee (publication, article and issue purchase, membership) and the payment method plugin configured. |
| payments | `update_payment_settings` | ✎ | Turn payments on or off, change the currency (ISO 4217) and the fees. |
| payments | `list_payments` |  | Completed payments of the journal, newest first: type, amount, currency, who paid, what for (submission, issue...), date and payment method. |
| payments | `set_publication_fee_status` | ✎ | Record the publication fee of a submission as paid, waived or unpaid (as the Payment tab of the workflow). Needs the publication fee to be on. |
| stats | `get_editorial_stats` |  | Editorial activity of the journal in a period: submissions received, accepted, declined, published, days to first decision and to accept or decline, acceptance and rejection rates. |
| stats | `get_publication_stats` |  | Views of abstracts and downloads of galleys in a period: the most read articles, or one article when submissionId is given. |
| plugins | `list_plugins` |  | Installed plugins (generic, blocks, themes, import/export, DOI and payment...) with whether each is on in the journal, its version and description, and the MCP tools that work with it. |
| plugins | `set_plugin_enabled` | ✎⚠ | Turn a plugin on or off in the journal, as the plugins list does. |
| plugins | `get_plugin_settings` |  | The settings a plugin keeps for the journal (secrets are hidden), and the settings a plugin bridge documents. |
| plugins | `update_plugin_settings` | ✎ | Change settings of a plugin for the journal: keys the plugin already uses (same type) or keys its bridge documents. Secrets cannot be set through MCP. |
| plugins | `set_active_theme` | ✎⚠ | Change the theme of the journal (a theme plugin from list_plugins category themes). |

Output fields are documented in each tool's description and are stable English names (`submissionId`, `stage` as a word, multilingual fields as `{locale: value}` maps). Other plugins can add or remove tools through the hook `OjsbrMcp::tools`.

### Confirmation of changes

With **confirmation** on (default), every ✎ tool first returns:

```json
{ "preview": true, "applied": false, "summary": "Record the decision \"Send for Review\" on submission 2.",
  "plan": { "emails": [{ "step": "notifyAuthors", "recipients": ["…"], "subject": "…", "body": "…" }], "promoteFiles": {…} },
  "next": "Nothing was changed. Show this to the person; if they approve, call record_decision again with the same arguments and confirm=true." }
```

Only the same call with `confirm=true` applies it. The preview runs OJS's own validation (e.g. `Repo::decision()->validate()`, `validatePublish()`), so it also tells what is missing. Clients such as Claude Code and Codex also ask the person before each tool call (tools carry `readOnlyHint`/`destructiveHint` annotations). Turning confirmation off is meant for supervised automation only.

## OJSBR plugins

The MCP server also uses the other OJSBR plugins installed in the journal:

- **Any plugin** (`list_plugins`, `set_plugin_enabled`, `get_plugin_settings`, `update_plugin_settings`, `set_active_theme`): which plugins are installed and on, turning them on or off, their settings for the journal (blocks, viewers, themes and their options included). Secrets — passwords, tokens, keys, also inside JSON settings — are never shown and cannot be set through MCP; only keys the plugin already uses (same type) or keys documented for it can be written.
- **Bridges** to the OJSBR plugins with data or actions of their own: their tools appear in `tools/list`, and run, only where the plugin is installed and on, and they call the plugin's own classes, so its rules, checks and emails apply. On the credential form they are grouped under *OJSBR plugins* and marked when the plugin is off in the journal.
- **Documented settings** for the presentational plugins (metrics badges, Crossmark, keyword cloud, ORCID options, required metadata, coauthor alert, home HTML blocks, visitor map, the ojsbr and ojsbrAmplitude themes...) so an agent can set a key the plugin has not stored yet.

| Plugin | Tool | | What it does |
|---|---|---|---|
| [blindReviewGuard](https://github.com/OJSBR/blindReviewGuard) | `blind_review_check` |  | scan the review files of a submission (or one file) for anything that identifies the authors, with the journal's checks. Read-only: no file is changed. |
| [blindReviewGuard](https://github.com/OJSBR/blindReviewGuard) | `blind_review_history` |  | the findings and cleanings the plugin recorded in the activity log of a submission. |
| [citations](https://github.com/OJSBR/citations) | `article_citations` |  | the number of citations and the citing works of an article (by submissionId or DOI), from Crossref Cited-by, Scopus and Europe PMC as configured for the journal. |
| [coAuthorParticipants](https://github.com/OJSBR/coAuthorParticipants) | `coauthors_sync` | ✎ | make the co-authors of a submission participants of its workflow (finds or creates accounts, enrols them as authors, assigns them, emails them). dryRun=true reports what would happen. |
| [coAuthorParticipants](https://github.com/OJSBR/coAuthorParticipants) | `coauthors_log` |  | what the plugin did for the co-authors of a submission (or of the journal): account created, assignment, email status and errors. |
| [coAuthorParticipants](https://github.com/OJSBR/coAuthorParticipants) | `coauthors_retry_emails` | ✎ | send again the co-author emails that failed (of a submission or of the journal). |
| [controlledVocabSplitter](https://github.com/OJSBR/controlledVocabSplitter) | `split_keywords` | ✎ | split keywords, subjects, disciplines and agencies typed as one line ("a; b; c") into separate terms in a version of a submission, with the journal's separators. The preview shows before and after. |
| [crossrefConference](https://github.com/OJSBR/crossrefConference) | `conference_issue_event` | ✎ | read or set the event data of an issue deposited as proceedings (conferenceAcronym, conferenceNumber, conferenceTheme, and when the TIB conference plugin is off: conferenceDateBegin, conferenceDateEnd, conferencePlaceStreet, conferencePlaceCity, conferencePlaceCountry, conferenceOnline). |
| [crossrefGalleyDoi](https://github.com/OJSBR/crossrefGalleyDoi) | `galley_doi_check` |  | for each galley of a submission, its DOI and whether it will be deposited as a component (or why not: no DOI, no title). |
| [customMetadata](https://github.com/OJSBR/customMetadata) | `custom_metadata_get` |  | the extra metadata fields of the journal (key, label, type, multilingual, editors only) and, with submissionId, their values on a version. |
| [customMetadata](https://github.com/OJSBR/customMetadata) | `custom_metadata_set` | ✎ | set extra metadata fields on an unpublished version (values: key => text, or key => {locale: text} for multilingual fields). |
| [mostRead](https://github.com/OJSBR/mostRead) | `most_read_articles` |  | the most read articles of the journal in the block's period (file downloads), as the sidebar block lists them. "refresh" clears the block's cache first. |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_list` |  | newsletters of the journal (draft, sending, done, cancelled) and their sends with counters (sent, failed, pending, unsubscribed). |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_get` |  | a newsletter with its audience, filters, contents per language and sends. |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_save_draft` | ✎ | create or change a draft: internal title, audience (role ids, or allEligible), filters, and contents per locale (subject, html, text, senderName, replyTo). |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_recipients` |  | how many people a newsletter would reach now (unsubscribed and suppressed addresses left out), with a sample. |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_send` | ✎⚠ | start sending a draft to its audience (first batch now, the rest by the plugin's queue). Cannot be undone. |
| [ojs-ojsbr-newsletter](https://github.com/OJSBR/ojs-ojsbr-newsletter) | `newsletter_cancel` | ✎⚠ | cancel a draft or a send in progress. |
| [ojsbrJatsViewer](https://github.com/OJSBR/ojsbrJatsViewer) | `jats_galley` | ✎ | check an XML galley (valid JATS for the viewer, main language and translations found); clearCache=true makes the viewer render it again. |
| [ojsbrReviewerMagicLink](https://github.com/OJSBR/ojsbrReviewerMagicLink) | `reviewer_link_audit` |  | recent one-click reviewer logins (reviewer, review assignment, date, IP, browser) and mail-scanner requests ignored; with reviewAssignmentId, that link's validity and uses. |
| [ojsbrSearch](https://github.com/OJSBR/ojsbrSearch) | `search_articles` |  | search the published articles of the journal (titles, abstracts, authors, keywords, subjects), ranked by relevance, accent-insensitive, with AND/OR/NOT and "phrases". |
| [ojsbrSearch](https://github.com/OJSBR/ojsbrSearch) | `search_index_status` |  | whether the index is ready or being built, how many published articles it holds against the journal's total, articles missing from it, and the last 24 hours (searches, cache hits, slow, refused, failed). |
| [ojsbrSearch](https://github.com/OJSBR/ojsbrSearch) | `search_index_rebuild` | ✎ | rebuild the index of the journal (scheduled and run by the plugin's task), or index one article now (submissionId), or clear the result cache (clearCache). |
| [ojsbrServices](https://github.com/OJSBR/ojsbrServices) | `service_orders_list` |  | the OJSBR service orders (JATS XML markup) of the journal's submissions as last recorded: order number, production and payment situation, missing credit, upload errors, galleys applied; and whether the connector is configured. |
| [ojsbrServices](https://github.com/OJSBR/ojsbrServices) | `service_order_get` |  | ask the OJSBR connector for an order (signed answer) and update what is recorded for its submissions. |
| [ojsbrServices](https://github.com/OJSBR/ojsbrServices) | `service_order_create` | ✎⚠ | create an OJSBR service order (JATS XML markup) for submissions, sending their files, as the plugin's page does. The order may be billed. |
| [ojsbrSitemap](https://github.com/OJSBR/ojsbrSitemap) | `sitemap` | ✎ | whether the sitemap of each language is up to date and how many addresses it lists; regenerate=true rebuilds it now. |
| [ojsbrSubmissionDate](https://github.com/OJSBR/ojsbrSubmissionDate) | `set_submission_date` | ✎ | correct the date a submission was submitted (YYYY-MM-DD; the time is kept, future dates are refused; the change is logged). |
| [ojsbrSubmissionQueueReport](https://github.com/OJSBR/ojsbrSubmissionQueueReport) | `queue_report_summary` |  | the totals of every dashboard list and of each main situation (which add up to the total), for the filters given. |
| [ojsbrSubmissionQueueReport](https://github.com/OJSBR/ojsbrSubmissionQueueReport) | `queue_report_rows` |  | a page (30) of the report table: main situation, lists, stage, editors, current round with reviewers and deadlines, last decision, days without activity. |
| [orcidManualEntry](https://github.com/OJSBR/orcidManualEntry) | `set_contributor_orcid` | ✎ | set the ORCID iD of a contributor of an unpublished version (checked with the ORCID checksum and saved as https://orcid.org/...). Not an authenticated ORCID. |
| [pln](https://github.com/OJSBR/pln) | `preservation_status` |  | whether the journal can preserve its content in the PKP Preservation Network (terms agreed, network accepting, ISSN) and its deposits with state, dates and errors. |
| [pln](https://github.com/OJSBR/pln) | `preservation_reset_deposit` | ✎ | queue a deposit to be packaged and sent again (as the reset button of the status page). |
| [recommendByAuthor](https://github.com/OJSBR/recommendByAuthor) | `articles_by_same_author` |  | other published articles of the journal by the authors of an article (matched by normalised name or ORCID), as listed on the article page. |
| [recommendBySimilarity](https://github.com/OJSBR/recommendBySimilarity) | `similar_articles` |  | published articles of the journal similar to an article (any submission, also one in review: live=true), with the terms used, as the plugin computes them. |
| [reviewerDirectory](https://github.com/OJSBR/reviewerDirectory) | `reviewer_directory_search` |  | reviewers of the journal with situation (overdue, busy, reviewing, recent, idle, new), active and completed reviews, acceptance and on-time rates, average days, rating, interests, ORCID, country. Filters and sorting as on the directory page; 30 per page. |
| [reviewerDirectory](https://github.com/OJSBR/reviewerDirectory) | `reviewer_roster` |  | the reviewers who completed reviews in a period or for an issue (the roster, "nominata", journals publish to thank them), with how many reviews each. |
| [reviewerLattes](https://github.com/OJSBR/reviewerLattes) | `reviewers_lattes` |  | reviewers of the journal with their Lattes CV link, or only those without one (missingOnly). |
| [reviewerLattes](https://github.com/OJSBR/reviewerLattes) | `set_reviewer_lattes` | ✎ | save the Lattes CV of a user (16-digit Lattes ID, K-ID or URL), validated and normalised as the plugin does. |
| [reviewerRecommendationManager](https://github.com/OJSBR/reviewerRecommendationManager) | `reviewer_recommendation_options` |  | the recommendations reviewers of this journal can choose, with the journal's labels, order, which are off, and how many reviews used each. |
| [shariff](https://github.com/OJSBR/shariff) | `share_buttons` | ✎ | read or change the share buttons of the journal: shariffServicesSelected: List of services: twitter, facebook, linkedin, mail, whatsapp, telegram... shariffThemeSelected: standard, grey or white. shariffPositionSelected: submission, footer or sidebar. shariffOrientationSelected: horizontal or vertical. shariffEnableWCAG: Accessible markup (true/false). shariffShowBlockHeading: Heading in the block (true/false). shariffPublicationSharingLink: publicationUrl or doiUrl. |
| [staticEditorialTeam](https://github.com/OJSBR/staticEditorialTeam) | `editorial_team_text` | ✎ | read or replace the static editorial team text of the journal (HTML per locale), shown on the masthead page by the plugin. |
| [viewcounter](https://github.com/OJSBR/viewcounter) | `article_view_counts` |  | abstract views and galley downloads of published articles, the numbers the plugin shows to readers. |
| [visitorMap](https://github.com/OJSBR/visitorMap) | `visitors_by_country` |  | accesses to the journal per country in a period, total or unique, with the plugin's scraper filter applied unless clean=false. |
| [visitorMap](https://github.com/OJSBR/visitorMap) | `visitor_map_aggregate` | ✎ | run the aggregation of the access statistics now (it also runs every hour). |

`check_submission_requirements` (core tool) also runs the rules of **requiredAuthorMetadata** and **requiredMultilingualMetadata**. OMP-only plugins (assignEditorGeneral, audioPlayer, pdfFlipbook, volumeEditorField, the OMP crossref) and ojsbrWebhook (OJS 3.4 only) have no bridge.

## Audit log

![Audit log with filters](docs/audit-pt_BR.jpg)

**Settings › MCP (AI agents) › Audit log** — filters by credential, result, tool and period.

Every tool call (`success`, `preview`, `denied`, `invalid`, `error`, `limited`), every refused authentication (`unauthenticated`: missing/invalid/revoked/expired token, disabled account) and every credential change (created, revoked, journal removed) is written with: date and time, credential, bound account, acting manager (credential changes), journal, tool, submission, result, error code, IP, user agent, duration and **identifiers and options only** (`journal`, `submissionId`, `decision`, `reviewAssignmentId`, `confirm`…). **Tokens, titles, abstracts, messages, email bodies and file contents are never recorded**; anything shaped like a token is redacted. Entries have no foreign keys and outlive revoked credentials, users and journals. Managers see their journal's entries; administrators see all.

There is a rate limit per credential (default **120 tool calls per minute**; site administrators change it, and the largest file a tool reads or receives — default 20 MB — in *Settings*).

## Install

Requires **OJS 3.5.0.6 or newer** (see [Compatibility](#compatibility--branches)).

1. Download `ojsbrMcp-<version>.tar.gz` from the [Releases](../../releases) (or from GHCR, see below).
2. In OJS: **Settings › Website › Plugins › Upload a New Plugin**, send the `.tar.gz` (or extract it into `plugins/generic/` so you get `plugins/generic/ojsbrMcp/version.xml`, then run `php lib/pkp/tools/installPluginVersion.php plugins/generic/ojsbrMcp/version.xml`).
3. Enable **OJSBR MCP (AI agents)** in each journal that will use it. The tables are created on install or on the first enabling.
4. Open **Settings › MCP (AI agents)**, create a credential, copy the token.
5. *(Recommended)* Turn on text extraction for PDF and Word files, as shown below.

### Text extraction from PDF and Word (recommended)

`get_submission_file` with `format: "text"` lets an agent read a manuscript, a review file or a revision without downloading it. The plugin has no converter of its own: it uses the helper programs OJS uses to index files for search, and those are **off by default**. Out of the box only plain text, HTML and XML (JATS included) can be read. For PDF and Word files the tool answers `no_text`, and the agent has to download the whole file with `format: "file"` and read it on its own side.

To turn it on:

1. Install the programs on the server (on Debian/Ubuntu: `apt install poppler-utils docx2txt antiword`; on AlmaLinux/RHEL: `dnf install poppler-utils`; `docx2txt` and `antiword` are not in the base repositories, so take them from EPEL or install them by hand).
2. In OJS's `config.inc.php`, section `[search]`, add one line per file type, with the full path of each program:

```ini
[search]
; PDF
index[application/pdf] = "/usr/bin/pdftotext -enc UTF-8 -nopgbrk %s - | /usr/bin/tr '[:cntrl:]' ' '"
; Word (.docx)
index[application/vnd.openxmlformats-officedocument.wordprocessingml.document] = "/usr/bin/docx2txt %s -"
; Word 97-2003 (.doc)
index[application/msword] = "/usr/bin/antiword %s"
```

- The setting covers the whole OJS installation: every journal on it, with or without the plugin.
- It also lets OJS's own search find words inside the full text of these files. Files indexed before the change are only indexed again with `php tools/rebuildSearchIndex.php`.
- Check a program with `which pdftotext` (or `docx2txt`, `antiword`). If OJS runs in a container, check inside the container and install the programs there.

The site endpoint works as soon as one journal has the plugin enabled (the plugin keeps itself enabled at site level while any journal uses it, since OJS only loads plugins enabled for the site on site-level requests).

Packages are also published to GitHub Packages on every push to `stable-3_5_0`:

```bash
oras pull ghcr.io/ojsbr/ojsbrmcp:3.5.latest
```

## Connect a client

Keep the token in an environment variable (`OJS_MCP_TOKEN` below). The page *Connect a client* shows these snippets with the journal's real addresses.

**Claude Code**

```bash
export OJS_MCP_TOKEN="ojsmcp_…"
claude mcp add --transport http ojs https://journal.example.org/index.php/index/api/v1/mcp --header "Authorization: Bearer $OJS_MCP_TOKEN"
```

**Codex** (`~/.codex/config.toml`)

```toml
[mcp_servers.ojs]
url = "https://journal.example.org/index.php/index/api/v1/mcp"
bearer_token_env_var = "OJS_MCP_TOKEN"
```

**Cursor, VS Code, Windsurf, Gemini CLI** (`mcp.json` / `settings.json`; Gemini CLI uses `httpUrl` instead of `type`+`url`)

```json
{ "mcpServers": { "ojs": { "type": "http", "url": "https://journal.example.org/index.php/index/api/v1/mcp",
  "headers": { "Authorization": "Bearer ${OJS_MCP_TOKEN}" } } } }
```

**Claude Desktop** (through [mcp-remote](https://www.npmjs.com/package/mcp-remote), until OAuth is supported)

```json
{ "mcpServers": { "ojs": { "command": "npx", "args": ["-y", "mcp-remote", "https://journal.example.org/index.php/index/api/v1/mcp",
  "--header", "Authorization:Bearer ${OJS_MCP_TOKEN}"], "env": { "OJS_MCP_TOKEN": "ojsmcp_…" } } } }
```

**Reproducible check with curl**

```bash
curl -s https://journal.example.org/index.php/index/api/v1/mcp \
  -H "Authorization: Bearer $OJS_MCP_TOKEN" -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"list_submissions","arguments":{"journal":"myjournal","view":"needs-editor"}}}'
```

**Reproducible check with the official MCP SDK** — [`tools/dev/sdk-client.mjs`](tools/dev/sdk-client.mjs):

```bash
npm i @modelcontextprotocol/sdk
OJS_MCP_URL=https://journal.example.org/index.php/index/api/v1/mcp OJS_MCP_TOKEN=ojsmcp_… node tools/dev/sdk-client.mjs
```

### Clients tested

| Client | Mode | Result |
|--------|------|--------|
| Claude Code 2.1.330 | `claude mcp add --transport http … --header "Authorization: Bearer …"`, `claude mcp list` | ✔ Connected (authenticated, initialize) |
| Official MCP TypeScript SDK 1.32.2 (`StreamableHTTPClientTransport`) | Bearer header, SSE responses | initialize, tools/list (filtered by credential), tools/call, `notifications/progress` received through `onprogress`, refused call returned as `isError` |
| curl / Python (`tools/dev/mcp.py`) | Bearer and `X-MCP-Token` | every tool, the full editorial workflow and the acceptance criteria |

Codex, Cursor, VS Code and Gemini CLI use the same Streamable HTTP transport with a Bearer header; their configuration is above but they were not run against this release.

## Acceptance criteria (verified on OJS 3.5.0.6)

| # | Criterion | How it was verified |
|---|-----------|---------------------|
| 1 | Installs and activates on a clean OJS 3.5 | Clean OJS 3.5.0.6 (Docker), package from `git archive`, installed, enabled in two journals; tables created; management page opens |
| 2 | Two credentials of the same account with different journals/tools give different access; revoking one keeps the other | `tools/dev/acceptance_test.py` 2a–2f (and revocation from the page in the browser) |
| 3 | Credential for journal A neither lists B nor opens a B submission by ID | 3a–3e (also through the B endpoint and with an A+B credential naming A) |
| 4 | Credential cannot open a submission of its journal the account cannot; removing access blocks the next call | 4a–4i: section editor sees only assigned submissions (counts before pagination), removing the assignment, losing the role and disabling the account all apply on the next call with the same token |
| 5 | Successes, refusals and failures are audited; the token never appears | 5a–5c and the audit table (no `ojsmcp_` value in any entry) |
| 6 | A real MCP client authenticates, discovers and runs the tools | Claude Code (connected) and the official SDK (discover + run); reproducible examples above |

Manager tools (invite to roles, add/remove roles, disable and edit accounts, journal settings and sections, payment settings, publication fee, DOI assignment, deposit and states) and SSE progress run in `tools/dev/manager_test.py`. The full editorial workflow (assign editor → send to review → invite reviewer → change dates → remind → discussion with the author → edit metadata → confirm review and thank → accept → production → issue → galley → schedule → publish issue → new version) runs through MCP in `tools/dev/workflow_test.py`, with OJS's own emails (checked in the email log, variables filled).

## Development and tests

```bash
docker compose -f tools/dev/docker-compose.yml -p ojsbrmcp up -d   # clean OJS 3.5.0.6 + MariaDB, plugin mounted
tools/dev/install.sh                                              # web installer (admin / admin123)
tools/dev/ojs.sh php lib/pkp/tools/installPluginVersion.php plugins/generic/ojsbrMcp/version.xml
tools/dev/ojs.sh php plugins/generic/ojsbrMcp/tools/dev/seed.php  # journals A and B, people, submissions (passwords: Senha1234!)
read ID TOKEN <<< "$(tools/dev/ojs.sh php plugins/generic/ojsbrMcp/tools/dev/admin.php credential gestor Codex jornala,jornalb all)"
python3 tools/dev/workflow_test.py "$TOKEN" 2                     # editorial workflow end to end
python3 tools/dev/acceptance_test.py                              # criteria 2–5
read ID TOKEN2 <<< "$(tools/dev/ojs.sh php plugins/generic/ojsbrMcp/tools/dev/admin.php credential gestor Manager jornala all noconfirm)"
python3 tools/dev/manager_test.py "$TOKEN2" 2                      # people, settings, payments, DOIs, SSE progress
```

PHPUnit tests (`tests/`: class loading against pkp-lib, locales, tokens, audit sanitising, tool schemas, token extraction) run in the dev container with [`tools/dev/phpunit-bootstrap.php`](tools/dev/phpunit-bootstrap.php). `tools/` and `tests/` are left out of the package.

**CI.** On every push, `pkp/pkp-github-actions` builds OJS `stable-3_5_0` with the PKP test dataset on PHP 8.2 and 8.3, each with MySQL and PostgreSQL, and runs [`.github/actions/tests.sh`](.github/actions/tests.sh):

1. [`tests/ci/setup.php`](tests/ci/setup.php) `install`: registers the plugin version, creates the tables, adds a second journal (nobody has a role in it) and enables the plugin in every journal;
2. the PHPUnit tests above;
3. [`tests/ci/mcp_test.py`](tests/ci/mcp_test.py) against the running OJS, over HTTP: authentication (no token, unknown token, `X-MCP-Token`), `initialize`/notifications/`ping`, `tools/list` per credential (narrow, read-only, full; tools of OJSBR plugins not installed hidden), reading tools on the dataset submissions, authorization (tool and journal outside the credential, journal where the account has no role, submission of another journal), preview then `confirm=true` write through the OJS validation, SSE with progress, a role removed and given back between calls, revocation, and the audit log (calls, previews and refusals recorded; no token, no content). It runs as a manager of the dataset journal who is not a site administrator. Locally: `OJS_BASE=http://localhost:8090/index.php OJS_PHP="docker exec -w /var/www/html ojsbrmcp-ojs-1 php" python3 tests/ci/mcp_test.py`.

## Limitations

- **Authentication is a manual Bearer token** (no OAuth yet): Claude Desktop and claude.ai connectors need `mcp-remote`.
- `publish_issue` does not send the "new issue" notification to readers, and does not run the public-identifier assignment form for pubId plugins other than DOI (DOIs are created as in the issue grid).
- DOI deposits run as OJS queued jobs: they happen when the journal's job runner runs (as with the DOI manager); `list_dois` shows the outcome. Agency credentials are set in the agency plugin, not through MCP.
- Payments: fees, settings, completed payments and the publication fee; subscriptions (types, individual and institutional subscriptions) are not covered.
- People: invitations follow the OJS 3.5 flow (the person accepts by email); passwords are never set by the agent. Accounts are changed only where `Validation::canAdminister()` allows.
- No MCP resources or prompts; no server-initiated (`GET`) event stream.
- File tools send and receive files as base64 within the size limit; text extraction from PDF and Word files needs the helper programs of OJS search set in `config.inc.php` (off by default; see [Text extraction from PDF and Word](#text-extraction-from-pdf-and-word-recommended)).
- The descriptions sent to agents are in English (models follow them best); the credential form shows them translated.

## Roadmap

1. **OAuth 2.1** authorisation (MCP authorization spec) for remote clients without static tokens (Claude connectors, ChatGPT), with consent per journal and per tool.
2. Editor assignment by rules and suggestions (section, keywords, workload), reviewer suggestions by similarity.
3. Reader notification and pubId assignment when publishing issues; issue and galley DOIs; subscriptions.
4. MCP resources (submission files, journal policies) and prompts (decision letters, reviewer invitations).
5. IP allow-lists and per-credential rate limits; audit export (CSV) and retention policy.
6. Publication in the PKP Plugin Gallery.

Publishing, declining and sending emails already exist as tools and always go through the preview/confirmation step unless a credential turns it off.

## Resumo em português

Plugin genérico para **OJS 3.5** que oferece um **servidor MCP dentro do OJS**: agentes de IA (Codex, Claude Code, Cursor, VS Code, Gemini CLI, Claude Desktop) fazem o trabalho do editor e do gestor por 108 ferramentas, incluindo os outros plugins OJSBR instalados na revista — painel editorial, submissões, decisões, avaliadores, discussões, metadados, arquivos, edições, publicação, DOIs (atribuição e depósito), usuários (convites, papéis, contas), configurações e seções da revista, pagamentos e taxa de publicação. Respostas em SSE com progresso para clientes que aceitam `text/event-stream`.

- **Uma credencial por agente**, quantas forem necessárias, cada uma com **suas revistas e suas ferramentas**; age como a **conta de quem a criou** e só **restringe** o que essa conta pode fazer — papéis, designações e situação da conta são relidos **a cada chamada** (perder o acesso, o papel ou ter a conta desativada vale já na chamada seguinte).
- **Token** (256 bits) mostrado **uma única vez**; só o hash SHA-256 fica no banco; **revogação imediata**, só da credencial revogada.
- **Auditoria** de toda chamada (inclusive negadas e com falha), de toda autenticação recusada e de toda alteração de credencial, **sem tokens e sem conteúdo editorial**; gestores veem a da sua revista.
- Ferramentas que alteram o OJS devolvem primeiro uma **prévia** e só aplicam com `confirm=true`, depois que a pessoa aprova.
- Tela em **Configurações › MCP (agentes de IA)**: credenciais, nova credencial, auditoria, como conectar cada cliente e configurações. Traduções: inglês, português (Brasil) e espanhol.

**Versão mínima: OJS 3.5.0.6.** Em OJS 3.5 mais antigo o plugin instala e a tela abre, mas mostra um aviso, não deixa criar credenciais e toda ferramenta chamada pelo agente responde com um erro (`ojs_unsupported`) que explica o motivo, até o OJS ser atualizado.

Instalação: envie o `.tar.gz` em *Configurações › Website › Plugins › Enviar um novo plugin*, ative nas revistas, crie a credencial e configure o cliente com o endereço `…/index.php/index/api/v1/mcp` e o cabeçalho `Authorization: Bearer <token>`.

**Recomendado — leitura de PDF e Word:** para o agente ler o texto de manuscritos e pareceres em PDF e Word (`get_submission_file` com `format: "text"`), instale `pdftotext` (pacote `poppler-utils`), `docx2txt` e `antiword` no servidor. Depois, ligue-os na seção `[search]` do `config.inc.php` com as linhas `index[...]` mostradas em [Text extraction from PDF and Word](#text-extraction-from-pdf-and-word-recommended). Sem isso, o OJS só lê texto puro, HTML e XML, e para PDF e Word a ferramenta responde `no_text`. A configuração vale para a instalação inteira e também melhora a busca do site.

## Credits & authorship

Built on the work of the [Public Knowledge Project](https://pkp.sfu.ca): the tools reuse OJS 3.5's repositories, forms, decision types and authorization policies. Protocol: [Model Context Protocol](https://modelcontextprotocol.io) by Anthropic and the MCP community.

Copyright (c) 2026 OJSBR. Distributed under the GNU GPL v3 — see [LICENSE](LICENSE).
