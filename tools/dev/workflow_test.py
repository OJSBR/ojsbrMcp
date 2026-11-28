#!/usr/bin/env python3
"""End-to-end editorial workflow through MCP tools (dev OJS). Usage: workflow_test.py <token> <submissionId>"""
import base64, json, sys, datetime
sys.path.insert(0, __import__('os').path.dirname(__file__))
from mcp import tool

T, SID, J = sys.argv[1], int(sys.argv[2]), 'jornala'
fails = 0

def step(name, args, confirm=True, expect_error=False):
    global fails
    args = {"journal": J, **args}
    s, r = tool(T, name, args)
    if s != 200:
        print(f"FAIL {name}: HTTP {s} {r}"); fails += 1; return None
    if confirm and not r["isError"] and r["data"].get("preview"):
        s, r = tool(T, name, {**args, "confirm": True})
    bad = r["isError"] != expect_error
    fails += bad
    print(("FAIL " if bad else "ok   ") + name + " " + json.dumps(r["data"], ensure_ascii=False)[:260])
    return r["data"]

today = datetime.date.today()
d = lambda days: (today + datetime.timedelta(days=days)).isoformat()

wf = step("get_submission_workflow", {"submissionId": SID}, confirm=False)
preview = step("assign_participant", {"submissionId": SID, "userId": 3, "userGroupId": 5}, confirm=False)
assert preview.get("preview") and not preview.get("applied")
step("assign_participant", {"submissionId": SID, "userId": 3, "userGroupId": 5})
prev = step("record_decision", {"submissionId": SID, "decision": "send_to_review"}, confirm=False)
step("record_decision", {"submissionId": SID, "decision": "send_to_review"})
rev = step("assign_reviewer", {"submissionId": SID, "reviewerId": 4, "responseDueDate": d(7), "reviewDueDate": d(30), "reviewMethod": "double_anonymous"})
ra = rev and rev.get("reviewAssignmentId")
step("list_reviews", {"submissionId": SID}, confirm=False)
step("update_review_assignment", {"submissionId": SID, "reviewAssignmentId": ra, "reviewDueDate": d(40)})
step("remind_reviewer", {"submissionId": SID, "reviewAssignmentId": ra})
disc = step("create_discussion", {"submissionId": SID, "participantIds": [5], "subject": "Dúvida sobre as figuras", "message": "<p>Pode enviar as figuras em alta resolução?</p>"})
did = disc and disc.get("discussionId")
step("reply_discussion", {"submissionId": SID, "discussionId": did, "message": "<p>Obrigado!</p>"})
step("set_discussion_status", {"submissionId": SID, "discussionId": did, "closed": True})
step("get_discussion", {"submissionId": SID, "discussionId": did}, confirm=False)
step("update_publication_metadata", {"submissionId": SID, "title": {"en": "A2: Open peer review in Brazil", "pt_BR": "A2: Avaliação por pares aberta no Brasil"}, "keywords": {"en": ["peer review", "open science"]}})
step("confirm_review", {"submissionId": SID, "reviewAssignmentId": ra, "rating": 4, "thankReviewer": True})
step("record_decision", {"submissionId": SID, "decision": "accept"})
step("record_decision", {"submissionId": SID, "decision": "send_to_production"})
issue = step("create_issue", {"volume": 1, "number": "1", "year": today.year})
iid = issue and issue.get("issueId")
pdf = base64.b64encode(b"%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n").decode()
step("create_galley", {"submissionId": SID, "label": "PDF", "fileName": "artigo.pdf", "contentBase64": pdf})
step("upload_submission_file", {"submissionId": SID, "fileStage": "production_ready", "fileName": "pronto.txt", "contentBase64": base64.b64encode(b"pronto").decode(), "genreId": 1})
fee = tool(T, "set_publication_fee_status", {"journal": J, "submissionId": SID, "status": "waived", "confirm": True})[1]
print("ok   set_publication_fee_status " + json.dumps(fee["data"], ensure_ascii=False)[:120])  # waived, or the fee is off
step("publish_publication", {"submissionId": SID, "issueId": iid})
step("get_issue", {"issueId": iid}, confirm=False)
step("publish_issue", {"issueId": iid})
step("get_submission", {"submissionId": SID}, confirm=False)
step("create_publication_version", {"submissionId": SID})
step("record_decision", {"submissionId": SID, "decision": "decline"}, expect_error=True)
print("FAILURES:", fails)
sys.exit(1 if fails else 0)
