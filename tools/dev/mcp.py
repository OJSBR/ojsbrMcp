#!/usr/bin/env python3
"""Tiny MCP client for tests: python3 tools/dev/mcp.py <token> <method> [json-params] [--journal-endpoint path]"""
import json, os, sys, urllib.request, urllib.error

LAST_EVENTS = []
BASE = os.environ.get('OJS_BASE', 'http://localhost:8090/index.php')

def call(token, method, params=None, endpoint='index', notify=False, raw_headers=None):
    body = {"jsonrpc": "2.0", "method": method}
    if not notify:
        body["id"] = 1
    if params is not None:
        body["params"] = params
    headers = {"Content-Type": "application/json", "Accept": "application/json, text/event-stream"}
    if token:
        headers["Authorization"] = "Bearer " + token
    headers.update(raw_headers or {})
    req = urllib.request.Request(f"{BASE}/{endpoint}/api/v1/mcp", data=json.dumps(body).encode(), headers=headers, method="POST")
    try:
        with urllib.request.urlopen(req) as r:
            text = r.read().decode()
            if 'text/event-stream' in (r.headers.get('Content-Type') or ''):
                events = [json.loads(line[6:]) for line in text.splitlines() if line.startswith('data: ')]
                LAST_EVENTS[:] = events
                responses = [e for e in events if 'id' in e]
                return r.status, (responses[-1] if responses else None)
            return r.status, (json.loads(text) if text else None)
    except urllib.error.HTTPError as e:
        text = e.read().decode()
        try:
            return e.code, json.loads(text)
        except Exception:
            return e.code, text

def tool(token, name, args=None, endpoint='index'):
    status, data = call(token, "tools/call", {"name": name, "arguments": args or {}}, endpoint)
    if status != 200 or "result" not in data:
        return status, data
    return status, {"isError": data["result"]["isError"], "data": data["result"].get("structuredContent")}

if __name__ == '__main__':
    token, method = sys.argv[1], sys.argv[2]
    params = json.loads(sys.argv[3]) if len(sys.argv) > 3 else None
    endpoint = sys.argv[4] if len(sys.argv) > 4 else 'index'
    if method.startswith('tool:'):
        print(json.dumps(tool(token, method[5:], params, endpoint), indent=2, ensure_ascii=False))
    else:
        print(json.dumps(call(token, method, params, endpoint), indent=2, ensure_ascii=False))
