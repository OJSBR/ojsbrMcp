#!/usr/bin/env python3
"""Integration test of the MCP endpoint for the CI (.github/actions/tests.sh).

Runs against a live OJS with the plugin installed (tests/ci/setup.php install) and needs only the
standard library. Run from the OJS folder:

    OJS_BASE=http://localhost/index.php python3 plugins/generic/ojsbrMcp/tests/ci/mcp_test.py

Independent of the data: it reads the journals, the manager and the submissions it uses.
"""
import json, os, subprocess, sys, urllib.request, urllib.error

BASE = os.environ.get('OJS_BASE', 'http://localhost/index.php').rstrip('/')
PHP = os.environ.get('OJS_PHP', 'php').split()
SETUP = 'plugins/generic/ojsbrMcp/tests/ci/setup.php'
fails = 0
passed = 0


def setup(*args):
    proc = subprocess.run([*PHP, SETUP, *args], capture_output=True, text=True)
    lines = [l for l in proc.stdout.splitlines() if l.startswith('{')]
    if proc.returncode != 0 or not lines:
        print(proc.stdout, proc.stderr, sep='\n')
        raise SystemExit(f'setup.php {args[0]} failed')
    return json.loads(lines[-1])


def http(method, path, body=None, headers=None):
    req = urllib.request.Request(f'{BASE}/{path}', data=None if body is None else json.dumps(body).encode(), headers=headers or {}, method=method)
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return r.status, r.headers, r.read().decode()
    except urllib.error.HTTPError as e:
        return e.code, e.headers, e.read().decode()


def call(token, method, params=None, endpoint='index', accept='application/json, text/event-stream', notify=False):
    """POST one JSON-RPC message; returns (status, response message, SSE events, content type)."""
    body = {'jsonrpc': '2.0', 'method': method}
    if not notify:
        body['id'] = 1
    if params is not None:
        body['params'] = params
    headers = {'Content-Type': 'application/json', 'Accept': accept, 'MCP-Protocol-Version': '2025-06-18'}
    if token:
        headers['Authorization'] = 'Bearer ' + token
    status, h, text = http('POST', f'{endpoint}/api/v1/mcp', body, headers)
    ctype = h.get('Content-Type') or ''
    events = []
    if 'text/event-stream' in ctype:
        events = [json.loads(l[6:]) for l in text.splitlines() if l.startswith('data: ')]
        responses = [e for e in events if 'id' in e]
        return status, (responses[-1] if responses else None), events, ctype
    try:
        return status, (json.loads(text) if text else None), events, ctype
    except ValueError:
        return status, text, events, ctype


def tool(token, name, args=None, endpoint='index', **kw):
    status, msg, events, _ = call(token, 'tools/call', {'name': name, 'arguments': args or {}, **kw}, endpoint)
    if status != 200 or not isinstance(msg, dict) or 'result' not in msg:
        return {'status': status, 'raw': msg, 'isError': True, 'error': None, 'data': None, 'events': events}
    data = msg['result'].get('structuredContent')
    return {
        'status': status,
        'isError': msg['result']['isError'],
        'error': (data or {}).get('error') if isinstance(data, dict) else None,
        'data': data,
        'events': events,
    }


def check(label, cond, detail=''):
    global fails, passed
    if cond:
        passed += 1
        print('ok   ' + label)
    else:
        fails += 1
        print('FAIL ' + label + f'\n     -> {str(detail)[:600]}')


def names(token, endpoint='index'):
    status, msg, _, _ = call(token, 'tools/list', endpoint=endpoint)
    return sorted(t['name'] for t in msg['result']['tools']) if status == 200 and 'result' in (msg or {}) else status


# --- Installation -----------------------------------------------------------------------------
info = setup('install')
print('setup:', json.dumps(info))
check('install: tables created and the plugin enabled for the site', info['tables'] and info['siteEnabled'], info)
J1, J2 = info['journals'][0]['path'], next(j['path'] for j in info['journals'] if j['path'] == 'ojsbrmcpci')
MANAGER = info['manager']
check('install: a manager of the first journal exists in the dataset', bool(MANAGER), info)
if not MANAGER:
    raise SystemExit(1)

full = setup('credential', MANAGER, 'CI all', J1, 'all')
both = setup('credential', MANAGER, 'CI two journals', f'{J1},{J2}', 'all')
narrow = setup('credential', MANAGER, 'CI narrow', J1, 'list_journals,list_submissions,get_submission')
read = setup('credential', MANAGER, 'CI read only', J1, 'read')
T, TB, TN, TR = full['token'], both['token'], narrow['token'], read['token']

# --- Transport and authentication --------------------------------------------------------------
s, _, _, _ = call(None, 'tools/list')
check('auth: no token -> 401', s == 401, s)
s, _, _, _ = call('ojsmcp_' + 'x' * 43, 'tools/list')
check('auth: unknown token -> 401', s == 401, s)
s, _, _ = http('POST', 'index/api/v1/mcp', {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'},
               {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-MCP-Token': T})
check('auth: X-MCP-Token header is accepted', s == 200, s)
s, _, _ = http('GET', 'index/api/v1/mcp', headers={'Authorization': 'Bearer ' + T, 'Accept': 'text/event-stream'})
check('transport: GET -> 405 (stateless server, no server-initiated stream)', s == 405, s)
s, msg, _, _ = call(T, 'initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 'ci', 'version': '1'}}, accept='application/json')
r = (msg or {}).get('result', {})
check('initialize: protocol version negotiated and tools capability', s == 200 and r.get('protocolVersion') == '2025-06-18' and 'tools' in r.get('capabilities', {}), msg)
check('initialize: serverInfo names the plugin', 'ojs' in json.dumps(r.get('serverInfo', {})).lower(), r.get('serverInfo'))
s, msg, _, _ = call(T, 'notifications/initialized', notify=True, accept='application/json')
check('initialize: notification -> 202 without body', s == 202, (s, msg))
s, msg, _, _ = call(T, 'ping', accept='application/json')
check('ping', s == 200 and msg.get('result') == {}, msg)
s, msg, _, _ = call(T, 'no/such/method', accept='application/json')
check('unknown method -> JSON-RPC -32601', (msg or {}).get('error', {}).get('code') == -32601, msg)

# --- Discovery ---------------------------------------------------------------------------------
all_names = names(T)
check('tools/list: the core tools of a full credential (60+)', isinstance(all_names, list) and len(all_names) >= 60, all_names)
hidden = info['hiddenBridgeTools']
check(f'tools/list: the {len(hidden)} tools of OJSBR plugins not on here are hidden', isinstance(all_names, list) and not set(hidden) & set(all_names), sorted(set(hidden) & set(all_names or [])))
check('tools/list: narrow credential lists exactly its tools', names(TN) == ['get_submission', 'list_journals', 'list_submissions'], names(TN))
read_names = names(TR)
check('tools/list: read-only credential has no write tool', isinstance(read_names, list) and 'update_journal_settings' not in read_names and 'list_submissions' in read_names, read_names)
s, msg, _, _ = call(T, 'tools/list', accept='application/json')
schemas_ok = all(t.get('inputSchema', {}).get('type') == 'object' and t.get('description') for t in msg['result']['tools'])
check('tools/list: every tool has a description and an object input schema', schemas_ok)

# --- Reading -----------------------------------------------------------------------------------
r = tool(T, 'list_journals')
paths = json.dumps(r['data'])
check('list_journals: only the journal of the credential', not r['isError'] and J1 in paths and J2 not in paths, r)
r = tool(T, 'list_submissions', {'count': 5})
items = (r['data'] or {}).get('items') or []
check('list_submissions: the dataset submissions of the first journal', not r['isError'] and len(items) > 0, r)
sub = items[0]['submissionId'] if items else None
if sub:
    r = tool(T, 'get_submission', {'submissionId': sub})
    check('get_submission', not r['isError'] and r['data'].get('submissionId', r['data'].get('id')) == sub, r)
    r = tool(T, 'get_submission_workflow', {'submissionId': sub})
    check('get_submission_workflow', not r['isError'], r)
    r = tool(T, 'list_discussions', {'submissionId': sub})
    check('list_discussions of a submission', not r['isError'] and r['data'].get('submissionId') == sub, r)
r = tool(T, 'list_discussions', {'status': 'all', 'count': 5})
check('list_discussions across the journal', not r['isError'] and isinstance(r['data'].get('itemsMax'), int) and len(r['data'].get('items', [])) <= 5, r)
r = tool(T, 'list_discussions', {'awaitingReply': True})
check('list_discussions awaiting a reply: open ones only', not r['isError'] and all(not i['closed'] for i in r['data'].get('items', [])), r)
for name in ('list_issues', 'list_users', 'get_journal_settings', 'list_sections', 'list_plugins'):
    if name in all_names:
        r = tool(T, name)
        check(f'{name}', not r['isError'], r)

# --- Authorization -----------------------------------------------------------------------------
r = tool(TN, 'get_submission_workflow', {'submissionId': sub or 1})
check('a tool not enabled for the credential is refused', r['error'] == 'tool_not_allowed', r)
r = tool(TN, 'list_submissions', {'journal': J2})
check('a journal not in the credential is refused', r['error'] == 'journal_not_allowed', r)
r = tool(TR, 'update_journal_settings', {'contactPhone': '1'})
check('read-only credential cannot call a write tool', r['error'] == 'tool_not_allowed', r)
r = tool(TB, 'list_submissions', {})
check('two-journal credential, account with a role in one: the site endpoint uses that journal', not r['isError'] and r['data'].get('journal') == J1, r)
r = tool(TB, 'list_submissions', {}, endpoint=J1)
check('the journal endpoint picks the journal', not r['isError'], r)
r = tool(TB, 'list_submissions', {'journal': J2})
check('the manager has no role in the second journal: no access there', r['isError'], r)
if sub:
    r = tool(TB, 'get_submission', {'journal': J2, 'submissionId': sub})
    check('a submission of journal 1 is not reachable through journal 2', r['isError'], r)

# --- Writing: preview, then confirm ------------------------------------------------------------
before = tool(T, 'get_journal_settings', {'keys': ['contactPhone']})['data']
old_phone = json.dumps(before)
r = tool(T, 'update_journal_settings', {'contactPhone': '+55 11 0000-0000'})
check('write without confirm returns a preview', not r['isError'] and r['data'].get('preview') is True and r['data'].get('applied') is False, r)
check('the preview changed nothing', json.dumps(tool(T, 'get_journal_settings', {'keys': ['contactPhone']})['data']) == old_phone)
r = tool(T, 'update_journal_settings', {'contactPhone': '+55 11 0000-0000', 'confirm': True})
check('write with confirm=true is applied', not r['isError'], r)
after = tool(T, 'get_journal_settings', {'keys': ['contactPhone']})['data']
check('the change is visible on the next read', '+55 11 0000-0000' in json.dumps(after), after)
r = tool(T, 'update_journal_settings', {'contactEmail': 'not an email', 'confirm': True})
check('OJS validation refuses an invalid value', r['isError'], r)

# --- Streaming (SSE) ---------------------------------------------------------------------------
s, msg, events, ctype = call(T, 'tools/call', {'name': 'list_submissions', 'arguments': {'count': 1}, '_meta': {'progressToken': 'ci-1'}})
check('SSE: event stream when the client accepts it', 'text/event-stream' in ctype and msg and 'result' in msg, (ctype, msg))
check('SSE: progress notifications for the progress token', any(e.get('method') == 'notifications/progress' and e['params'].get('progressToken') == 'ci-1' for e in events), events)
s, msg, events, ctype = call(T, 'tools/call', {'name': 'list_submissions', 'arguments': {'count': 1}}, accept='application/json')
check('JSON when the client accepts only JSON', 'application/json' in ctype and 'result' in msg, ctype)

# --- Account changes apply on the next call ----------------------------------------------------
setup('remove-role', MANAGER, J1, '16')
r = tool(T, 'update_journal_settings', {'contactPhone': '1'})
check('losing the manager role removes manager tools on the next call', r['isError'], r)
setup('add-role', MANAGER, J1, '16')
r = tool(T, 'update_journal_settings', {'contactPhone': '1'})
check('the role back gives them back', not r['isError'], r)

# --- Revocation and audit ----------------------------------------------------------------------
setup('revoke', str(narrow['id']))
s, _, _, _ = call(TN, 'tools/list')
check('revoked credential -> 401 on the next call', s == 401, s)
check('the other credentials keep working', not tool(T, 'list_journals')['isError'])
audit = setup('audit', str(full['id']))
rows = audit['rows']
check('audit: tool calls recorded', any(r['tool'] == 'list_submissions' and r['result'] == 'success' for r in rows), rows[:5])
check('audit: preview recorded as preview', any(r['tool'] == 'update_journal_settings' and r['result'] == 'preview' for r in rows), [r for r in rows if r['tool'] == 'update_journal_settings'])
check('audit: refusals recorded', any(r['result'] in ('denied', 'error') for r in setup('audit', str(read['id']))['rows']))
check('audit: no token stored anywhere', not audit['tokenLeaked'])
check('audit: no editorial content (phone number) stored', '0000-0000' not in json.dumps(rows))

# Restore the phone of the dataset.
tool(T, 'update_journal_settings', {'contactPhone': (before or {}).get('settings', {}).get('contactPhone') or '', 'confirm': True})

print(f'\n{passed} passed, {fails} failed')
sys.exit(1 if fails else 0)
