#!/usr/bin/env python3
"""Acceptance criteria 2-5 against the dev OJS (run after seed.php and workflow_test.py on submission 2)."""
import json, os, subprocess, sys
sys.path.insert(0, os.path.dirname(__file__))
from mcp import call, tool

HERE = os.path.dirname(os.path.abspath(__file__))
fails = 0

def admin(*args):
    out = subprocess.run([os.path.join(HERE, 'ojs.sh'), 'php', 'plugins/generic/ojsbrMcp/tools/dev/admin.php', *args], capture_output=True, text=True).stdout
    return [l for l in out.splitlines() if l and 'Deprecated' not in l][-1]

def credential(*args):
    cid, token = admin('credential', *args).split()
    return int(cid), token

def check(label, cond, detail=''):
    global fails
    fails += not cond
    print(('ok   ' if cond else 'FAIL ') + label + ('' if cond else f'  -> {detail}'))

def names(token, endpoint='index'):
    s, d = call(token, 'tools/list', endpoint=endpoint)
    return sorted(t['name'] for t in d['result']['tools']) if s == 200 else s

def err(res):
    return (res[1] or {}).get('data', {}).get('error') if isinstance(res[1], dict) else None

# 2. Two credentials of the same account, different journals/tools.
c1, t1 = credential('gestor', 'Codex – produção', 'jornala,jornalb', 'all')
c2, t2 = credential('gestor', 'Cloud – homologação', 'jornala', 'list_journals,list_submissions,get_submission')
check('2a: credentials of the same account list different tools', len(names(t1)) > len(names(t2)) and names(t2) == ['get_submission', 'list_journals', 'list_submissions'], names(t2))
r = tool(t2, 'get_submission_workflow', {'submissionId': 1})
check('2b: tool not enabled for the credential is refused', err(r) == 'tool_not_allowed', r)
r = tool(t2, 'list_submissions', {'journal': 'jornalb'})
check('2c: journal not in the credential is refused', err(r) == 'journal_not_allowed', r)
r = tool(t1, 'list_submissions', {'journal': 'jornalb'})
check('2d: the other credential reaches journal B', r[1]['data']['itemsMax'] == 1, r)
admin('revoke', str(c2))
s, d = call(t2, 'tools/list')
check('2e: revoked credential refused on next call (401)', s == 401, (s, d))
r = tool(t1, 'list_submissions', {'journal': 'jornala'})
check('2f: the other credential keeps working after the revocation', not r[1]['isError'], r)

# 3. Credential for journal A cannot see journal B.
c3, t3 = credential('gestor', 'Somente A', 'jornala', 'all')
r = tool(t3, 'list_submissions', {})
ids = [i['submissionId'] for i in r[1]['data']['items']]
check('3a: listing with credential A has only journal A submissions', 3 not in ids and set(ids) <= {1, 2}, ids)
r = tool(t3, 'get_submission', {'submissionId': 3})
check('3b: submission of journal B by ID is not found through journal A', err(r) == 'not_found', r)
r = tool(t3, 'get_submission', {'journal': 'jornalb', 'submissionId': 3})
check('3c: journal B named explicitly is refused', err(r) == 'journal_not_allowed', r)
r = tool(t3, 'get_submission', {'submissionId': 3}, endpoint='jornalb')
check('3d: journal B endpoint gives credential A no journal', err(r) in ('journal_required', 'journal_not_allowed'), r)
r = tool(t1, 'get_submission', {'journal': 'jornala', 'submissionId': 3})
check('3e: a B submission ID with journal A is not found even for an A+B credential', err(r) == 'not_found', r)

# 4. The account's own access decides (section editor assigned to A1 and A2 only after workflow_test).
c4, t4 = credential('editor', 'Editor – leitura', 'jornala', 'read')
r = tool(t4, 'list_submissions', {})
ids = sorted(i['submissionId'] for i in r[1]['data']['items'])
check('4a: section editor lists only assigned submissions', ids == [1, 2], ids)
# Remove the editor from submission 2 with the manager's credential, then the editor's next call fails.
wf = tool(t1, 'get_submission_workflow', {'journal': 'jornala', 'submissionId': 2})[1]['data']
sa = next(p['stageAssignmentId'] for p in wf['participants'] if p['userId'] == 3)
r = tool(t4, 'get_submission', {'submissionId': 2})
check('4b: editor opens submission 2 while assigned', not r[1]['isError'], r)
r = tool(t1, 'remove_participant', {'journal': 'jornala', 'submissionId': 2, 'stageAssignmentId': sa, 'confirm': True})
check('4c: manager removes the editor from submission 2', not r[1]['isError'], r)
r = tool(t4, 'get_submission', {'submissionId': 2})
check('4d: removing the assignment blocks the next call', err(r) == 'not_found', r)
r = tool(t4, 'list_submissions', {})
check('4e: the list follows (count before pagination)', r[1]['data']['itemsMax'] == 1, r[1]['data'])
r = tool(t4, 'record_decision', {'submissionId': 1, 'decision': 'send_to_review'})
check('4f: read-only credential cannot call a write tool', err(r) == 'tool_not_allowed', r)
admin('remove-role', 'editor', 'jornala', '17')
r = tool(t4, 'list_submissions', {})
check('4g: losing the editorial role removes the journal at once', err(r) == 'journal_required', r)
admin('add-role', 'editor', 'jornala', '17')
admin('disable', 'editor')
s, d = call(t4, 'tools/list')
check('4h: disabled account is refused although the token is active', s == 401 and 'account disabled' in d['error']['message'], (s, d))
admin('enable', 'editor')
s, d = call(t4, 'tools/list')
check('4i: re-enabled account works again', s == 200, (s, d))

# 5. Audit.
s, d = call('ojsmcp_' + 'x' * 43, 'tools/list')
check('5a: wrong token refused', s == 401)
s, d = call(None, 'ping')
check('5b: missing token refused', s == 401)
r = tool(t1, 'get_submission_file', {'journal': 'jornala', 'submissionId': 1, 'fileId': 999999})
check('5c: failure answered as a tool error', r[1]['isError'], r)
print('FAILURES:', fails)
sys.exit(1 if fails else 0)
