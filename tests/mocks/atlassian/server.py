# SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
# SPDX-License-Identifier: EUPL-1.2

"""A mock of Jira Cloud and Tempo Cloud for the atlassian-jira-tempo configuration package.

Replays recorded answers in the shapes Jira REST v3 and Tempo REST v4 send,
built from the synthetic fixture the unit tests use
(`tests/Unit/Service/JiraTempoSync/fixtures/convergence.json`): four issues of
project ABC, four worklogs, two of them leave. No real data.

Jira (any path prefix the source location adds is ignored):

  GET  /rest/api/3/myself                       the account the token belongs to
  GET  /rest/api/3/status                       statuses with their category
  GET  /rest/api/3/search/jql                   issues, PAGE issues per page with
                                                nextPageToken and isLast; `id = N`
                                                in the JQL answers that one issue
  GET  /rest/api/3/issue/{id}                   one issue (fields=key honoured)
  GET  /rest/api/3/issue/{id}/comment           its comments
  GET  /rest/api/3/issue/{id}/watchers          its watchers
  POST /rest/webhooks/1.0/webhook               registers an admin webhook
  DELETE /rest/webhooks/1.0/webhook/{id}        removes it

Tempo:

  GET  /4/worklogs                              worklogs, PAGE per page, metadata.next
  GET  /4/worklogs/{id}                         one worklog
  GET  /4/worklogs/user/{accountId}             one person's worklogs (from, to)
  GET  /4/work-attributes                       the probe
  POST /4/webhooks/subscriptions                one subscription, with a sharedSecret
  GET|PATCH|DELETE /4/webhooks/subscriptions/{id}[/refresh]

Control endpoints (not part of either API):

  POST /__reset    forget the request log and the registrations
  GET  /__requests the requests served so far, as JSON

Environment: PORT (8080), PAGE (2), FIXTURE (path of the fixture file).
"""

import json
import os
import re
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlencode, urlparse

PORT = int(os.environ.get("PORT", "8080"))
PAGE = int(os.environ.get("PAGE", "2"))
HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURE = os.environ.get(
    "FIXTURE",
    os.path.join(HERE, "..", "..", "Unit", "Service", "JiraTempoSync", "fixtures", "convergence.json"),
)

with open(FIXTURE, encoding="utf-8") as handle:
    DATA = json.load(handle)

ISSUES = DATA["issues"]
WORKLOGS = DATA["worklogs"]
STATUSES = [
    {"id": "1", "name": "To Do", "statusCategory": {"key": "new"}},
    {"id": "3", "name": "In Progress", "statusCategory": {"key": "indeterminate"}},
    {"id": "10001", "name": "Done", "statusCategory": {"key": "done"}},
]
COMMENTS = {
    "20002": [
        {"id": "40001", "body": "A synthetic comment.", "author": {"accountId": "acc-1", "displayName": "Ada Example"}, "created": "2026-12-19T10:00:00.000+0100"},
        {"id": "40002", "body": "x " * 700, "author": {"accountId": "acc-9", "displayName": "Bram Voorbeeld"}, "created": "2026-12-19T11:00:00.000+0100"},
    ],
}
WATCHERS = {"20002": [{"accountId": "acc-1"}, {"accountId": "acc-9"}]}

state = {"log": [], "hooks": {}, "next": 1}


def served(issue):
    """The issue as Jira sends it: the counts say what the comment and watchers endpoints hold."""
    fields = dict(issue.get("fields") or {})
    if not fields:
        return issue
    fields["comment"] = {"total": len(COMMENTS.get(issue["id"], [])), "comments": []}
    fields["watches"] = {"watchCount": len(WATCHERS.get(issue["id"], []))}
    return {**issue, "fields": fields}


def issue_page(query):
    jql = query.get("jql", [""])[0]
    single = re.search(r"\bid\s*=\s*(\d+)", jql)
    issues = [i for i in ISSUES if not single or i["id"] == single.group(1)]
    if query.get("fields", [""])[0] == "key":
        issues = [{"id": i["id"], "key": i["key"], "fields": {}} for i in issues]
    start = int(query.get("nextPageToken", ["0"])[0] or 0)
    page = [served(i) for i in issues[start:start + PAGE]]
    body = {"issues": page, "isLast": start + PAGE >= len(issues)}
    if not body["isLast"]:
        body["nextPageToken"] = str(start + PAGE)
    return body


def worklog_page(base, path, query):
    offset = int(query.get("offset", ["0"])[0])
    results = WORKLOGS[offset:offset + PAGE]
    metadata = {"count": len(results), "offset": offset, "limit": PAGE}
    if offset + PAGE < len(WORKLOGS):
        rest = {k: v[0] for k, v in query.items() if k != "offset"}
        rest["offset"] = offset + PAGE
        metadata["next"] = base + path + "?" + urlencode(rest)
    return {"self": base + path, "metadata": metadata, "results": results}


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        return

    def answer(self, status, body):
        payload = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    def route(self, method):
        url = urlparse(self.path)
        query = parse_qs(url.query)
        path = re.sub(r"^.*?(/rest/|/4/|/__)", r"\1", url.path)
        base = "http://" + self.headers.get("Host", "localhost")
        length = int(self.headers.get("Content-Length") or 0)
        body = json.loads(self.rfile.read(length) or b"{}") if length else {}
        if not path.startswith("/__"):
            state["log"].append({"method": method, "path": path, "query": url.query, "body": body})

        if path == "/__reset":
            state.update({"log": [], "hooks": {}, "next": 1})
            return self.answer(200, {"reset": True})
        if path == "/__requests":
            return self.answer(200, state["log"])
        if path == "/rest/api/3/myself":
            return self.answer(200, {"accountId": "acc-newman", "displayName": "Newman"})
        if path == "/rest/api/3/status":
            return self.answer(200, STATUSES)
        if path == "/rest/api/3/search/jql":
            return self.answer(200, issue_page(query))
        match = re.fullmatch(r"/rest/api/3/issue/(\d+)(/comment|/watchers)?", path)
        if match:
            issue = next((i for i in ISSUES if i["id"] == match.group(1)), None)
            if issue is None:
                return self.answer(404, {"errorMessages": ["Issue does not exist"]})
            if match.group(2) == "/comment":
                comments = COMMENTS.get(issue["id"], [])
                start = int(query.get("startAt", ["0"])[0])
                size = min(int(query.get("maxResults", ["50"])[0]), 100)
                return self.answer(200, {"startAt": start, "maxResults": size, "total": len(comments), "comments": comments[start:start + size]})
            if match.group(2) == "/watchers":
                return self.answer(200, {"watchCount": len(WATCHERS.get(issue["id"], [])), "watchers": WATCHERS.get(issue["id"], [])})
            if query.get("fields", [""])[0] == "key":
                return self.answer(200, {"id": issue["id"], "key": issue["key"]})
            return self.answer(200, served(issue))
        if path.startswith("/rest/webhooks/1.0/webhook"):
            return self.hook(method, path, body, base + "/rest/webhooks/1.0/webhook/")
        if path in ("/4/worklogs", "/4/worklogs/"):
            return self.answer(200, worklog_page(base, path, query))
        match = re.fullmatch(r"/4/worklogs/user/([^/]+)", path)
        if match:
            mine = [w for w in WORKLOGS if w["author"]["accountId"] == match.group(1)]
            return self.answer(200, {"metadata": {"count": len(mine)}, "results": mine})
        match = re.fullmatch(r"/4/worklogs/(\d+)", path)
        if match:
            worklog = next((w for w in WORKLOGS if str(w["tempoWorklogId"]) == match.group(1)), None)
            return self.answer(200 if worklog else 404, worklog or {"errors": [{"message": "not found"}]})
        if path == "/4/work-attributes":
            return self.answer(200, {"results": [{"key": "_Acount_", "name": "Account", "type": "ACCOUNT"}]})
        if path.startswith("/4/webhooks/subscriptions"):
            return self.hook(method, path, body, None)
        return self.answer(404, {"error": "the mock does not know " + path})

    def hook(self, method, path, body, self_prefix):
        match = re.search(r"/(\d+)(/refresh)?$", path)
        if method == "POST" and not match:
            hook_id = str(state["next"])
            state["next"] += 1
            state["hooks"][hook_id] = body
            answer = {"id": hook_id, "isActive": True, "sharedSecret": "mock-secret-" + hook_id}
            if self_prefix:
                answer = {"self": self_prefix + hook_id}
            return self.answer(201, answer)
        if match and match.group(1) in state["hooks"]:
            if method == "DELETE":
                del state["hooks"][match.group(1)]
                return self.answer(204, {})
            return self.answer(200, {"id": match.group(1), "isActive": True})
        return self.answer(404, {"error": "no such webhook"})

    def do_GET(self):
        self.route("GET")

    def do_POST(self):
        self.route("POST")

    def do_PATCH(self):
        self.route("PATCH")

    def do_DELETE(self):
        self.route("DELETE")


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", PORT), Handler).serve_forever()
