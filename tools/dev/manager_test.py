#!/usr/bin/env python3
"""Manager tools (people, journal settings, payments, DOIs) and SSE progress, on the dev OJS.
Usage: manager_test.py <token of a manager credential with all tools, confirmation off> [published submission id]"""
import json, os, subprocess, sys
sys.path.insert(0, os.path.dirname(__file__))
import mcp
from mcp import tool

T = sys.argv[1]
PUB = int(sys.argv[2]) if len(sys.argv) > 2 else 2  # a published submission of journal A
J = 'jornala'
HERE = os.path.dirname(os.path.abspath(__file__))
fails = 0

def step(name, args, expect_error=None):
    global fails
    s, r = tool(T, name, {'journal': J, **args})
    err = (r.get('data') or {}).get('error') if isinstance(r, dict) else 'http'
    ok = s == 200 and (err == expect_error if expect_error else not r['isError'])
    fails += not ok
    print(('ok   ' if ok else 'FAIL ') + name + ' ' + json.dumps(r.get('data', r), ensure_ascii=False)[:200])
    return r.get('data') or {}

def group(role):
    return next(g['userGroupId'] for g in step('get_journal', {})['userGroups'] if g['role'] == role)

reviewer = group('reviewer')
# People
step('get_user', {'userId': 3})
step('assign_user_roles', {'userId': 5, 'userGroupIds': [reviewer]})
step('assign_user_roles', {'userId': 5, 'userGroupIds': [reviewer]}, expect_error='nothing_to_change')
step('remove_user_roles', {'userId': 5, 'userGroupIds': [reviewer]})
step('update_user', {'userId': 4, 'affiliation': {'en': 'UFRGS'}, 'interests': ['open science']})
step('set_user_status', {'userId': 6, 'disabled': True, 'reason': 'test'})
step('set_user_status', {'userId': 6, 'disabled': False})
step('set_user_status', {'userId': 2, 'disabled': True}, expect_error='own_account')
step('invite_user', {'email': 'new.reviewer@example.org', 'userGroupIds': [reviewer], 'givenName': {'en': 'New'}, 'familyName': {'en': 'Reviewer'}})
step('invite_user', {'email': 'autor@example.org', 'userGroupIds': [reviewer]}, expect_error='email_exists')
# Settings
step('get_journal_settings', {'keys': ['name', 'contactEmail']})
step('update_journal_settings', {'numWeeksPerReview': 5, 'authorGuidelines': {'pt_BR': '<p>Diretrizes</p>'}, 'doiPrefix': '10.99999'})
step('update_journal_settings', {'bogus': 1}, expect_error='unknown_setting')
sec = step('create_section', {'title': {'en': 'Reviews'}, 'abbrev': {'en': 'REV'}})
step('update_section', {'sectionId': sec.get('sectionId'), 'isInactive': True, 'wordCount': 250})
# Payments
subprocess.run([os.path.join(HERE, 'ojs.sh'), 'php', '-r', 'require "tools/bootstrap.php"; \\PKP\\plugins\\PluginRegistry::loadPlugin("paymethod","manual")->updateSetting(1,"manualInstructions","PIX");'], capture_output=True)
step('update_payment_settings', {'paymentsEnabled': False})
step('set_publication_fee_status', {'submissionId': 1, 'status': 'paid'}, expect_error='publication_fee_off')
step('update_payment_settings', {'paymentsEnabled': True, 'currency': 'BRL', 'publicationFee': 150, 'paymentPluginName': 'ManualPayment'})
step('get_payment_settings', {})
tool(T, 'set_publication_fee_status', {'journal': J, 'submissionId': 1, 'status': 'unpaid'})  # start from unpaid, whatever a previous run left
step('set_publication_fee_status', {'submissionId': 1, 'status': 'waived'})
step('set_publication_fee_status', {'submissionId': 1, 'status': 'paid'})
p = step('list_payments', {})
fails += not any(i['assocId'] == 1 and i['amount'] == 150 for i in p.get('items', []))
# DOIs (PUB is published by workflow_test.py)
step('assign_dois', {'submissionIds': [PUB]})
d = step('list_dois', {'submissionIds': [PUB]})
fails += not d.get('items', [{}])[0].get('publication', {}).get('doi', '').startswith('10.99999/')
step('deposit_dois', {'submissionIds': [PUB]}, expect_error='no_registration_agency')
step('mark_dois', {'submissionIds': [PUB], 'status': 'registered'})
step('mark_dois', {'submissionIds': [PUB], 'status': 'stale'})
step('mark_dois', {'submissionIds': [1], 'status': 'registered'}, expect_error='not_published')
# SSE: progress events then the response
s, r = mcp.call(T, 'tools/call', {'name': 'get_submission_file', 'arguments': {'journal': J, 'submissionId': 1, 'fileId': 1}, '_meta': {'progressToken': 'p1'}})
progress = [e for e in mcp.LAST_EVENTS if e.get('method') == 'notifications/progress']
ok = s == 200 and len(progress) >= 1 and progress[0]['params']['progressToken'] == 'p1' and not r['result']['isError']
fails += not ok
print(('ok   ' if ok else 'FAIL ') + f'SSE: {len(progress)} progress event(s) then the response')
print('FAILURES:', fails)
sys.exit(1 if fails else 0)
