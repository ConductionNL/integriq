# SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
# SPDX-License-Identifier: EUPL-1.2

"""A mock of GitHub code search and issue creation for integriq's live tests.

Replays the shapes GitHub's REST API really sends for
`GET /search/code` (as of API version 2022-11-28): the JSON body
(`total_count`, `incomplete_results`, `items[]` with `repository`), the
RFC 5988 `Link` header with `rel="next"` and `rel="last"`, and the
`X-RateLimit-*` headers. When the quota is spent it answers the way GitHub
does: HTTP 403 with `X-RateLimit-Remaining: 0` and a `X-RateLimit-Reset`
in epoch seconds.

For publishing a case as a new issue (case-publish-to-github, REQ-ITS-010) it
also answers the two calls a GitHub App installation makes:
`POST /app/installations/{id}/access_tokens` (201, a `ghs_` token that
expires in an hour) and `POST /repos/{owner}/{repo}/issues` (201, the
created issue in the shape GitHub returns, numbered from ISSUE_START).
Nothing is sent anywhere: the mock only records what it received. Point
integriq at it with the test-only system value
`occ config:system:set integriq.github_api_base_override --value=http://127.0.0.1:8080`
(honoured for a loopback host only).

Standard library only. Control endpoints (not part of GitHub):

  POST /__reset?limit=N   reset the quota to N requests (default LIMIT),
                          the request log and the created issues
  GET  /__requests        the requests served so far, as JSON
  GET  /__issues          the issues created so far, with the body received
  GET  /__app-key         a throwaway GitHub App credential (appId,
                          installationId, privateKeyPem) generated with
                          openssl when the mock starts, so a test can store
                          it in the credential broker; no key is committed

For the two-way issue sync package (configurations/github-issues) it also
answers `GET /repos/{owner}/{repo}/issues` (three synthetic issues, one of
them a pull request, `Link` paging at PER_REPO_PAGE), `GET /user`,
`GET /repos/{owner}/{repo}`, `PATCH /repos/{owner}/{repo}/issues/{n}`,
`POST /repos/{owner}/{repo}/issues/{n}/comments`, and
`POST|DELETE /orgs/{org}/hooks[/{id}]` for the organisation webhook. Every
write is recorded in `/__requests`.

Environment: PORT (8080), LIMIT (10, GitHub's code search per minute),
TOTAL (25 repositories in the corpus), WINDOW (60 seconds until reset).
"""

import json
import os
import subprocess
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlencode, urlparse

PORT = int(os.environ.get("PORT", "8080"))
LIMIT = int(os.environ.get("LIMIT", "10"))
TOTAL = int(os.environ.get("TOTAL", "25"))
WINDOW = int(os.environ.get("WINDOW", "60"))
ISSUE_START = int(os.environ.get("ISSUE_START", "1001"))

# Real repositories that publish a publiccode.yml, so a follow-up fetch from
# raw.githubusercontent.com finds an actual file for the first two.
KNOWN = [
    ("ConductionNL", "opencatalogi", "main"),
    ("Amsterdam", "signals-frontend", "main"),
    ("italia", "publiccode-editor", "master"),
]

PER_REPO_PAGE = int(os.environ.get("PER_REPO_PAGE", "2"))

LISTED = [
    {"number": 7, "title": "Synthetic bug", "body": "Steps to reproduce.", "state": "open", "labels": [{"name": "bug"}],
     "user": {"login": "octo-example", "type": "User"}, "updated_at": "2026-12-20T10:00:00Z", "created_at": "2026-12-01T10:00:00Z"},
    {"number": 8, "title": "Synthetic question", "body": "", "state": "closed", "state_reason": "completed", "labels": [{"name": "bug"}],
     "user": {"login": "someone-else", "type": "User"}, "updated_at": "2026-12-20T11:00:00Z", "created_at": "2026-12-02T10:00:00Z"},
    {"number": 9, "title": "A pull request", "body": "", "state": "open", "labels": [], "pull_request": {"url": "x"},
     "user": {"login": "octo-example", "type": "User"}, "updated_at": "2026-12-20T12:00:00Z", "created_at": "2026-12-03T10:00:00Z"},
]


STORY_BODY = """As an example user, I want a synthetic capability, so that the sync has a story to carry.

## Acceptance criteria

- Given a synthetic story
- When the sync runs
- Then a case exists

## Definition of done

- [ ] CI green

## Tasks

- [%s] Write the first synthetic task
- [ ] Write the second synthetic task

## Spec

openspec/changes/synthetic-change/

## Branch

feature/21/synthetic-change
"""


def put_stories(status, ticked):
    """Put an epic (#20) and its story (#21) at the end of LISTED, replacing earlier ones.

    The story carries the story label, the status label asked for and the task
    checklist, with the first task ticked when asked; both are updated now, so a
    poll that reads from a cursor sees them again.
    """
    LISTED[:] = [i for i in LISTED if i["number"] not in (20, 21)]
    now = iso(int(time.time()))
    LISTED.append({"number": 20, "title": "Synthetic epic", "body": "A synthetic capability.", "state": "open",
                   "labels": [{"name": "epic"}], "user": {"login": "octo-example", "type": "User"},
                   "updated_at": now, "created_at": "2026-12-04T10:00:00Z"})
    LISTED.append({"number": 21, "title": "Synthetic story", "body": STORY_BODY % ("x" if ticked else " "),
                   "state": "open", "labels": [{"name": "story"}, {"name": status}],
                   "parent_issue_url": "https://api.github.com/repos/example/sandbox/issues/20",
                   "user": {"login": "octo-example", "type": "User"},
                   "updated_at": now, "created_at": "2026-12-05T10:00:00Z"})
    return [i["number"] for i in LISTED]


def listed_issue(owner, repo, issue):
    base = "https://api.github.com/repos/%s/%s/issues/%d" % (owner, repo, issue["number"])
    return dict(issue, id=900000 + issue["number"], url=base,
                html_url="https://github.com/%s/%s/issues/%d" % (owner, repo, issue["number"]),
                repository_url="https://api.github.com/repos/%s/%s" % (owner, repo))


state = {"remaining": LIMIT, "reset": int(time.time()) + WINDOW, "log": [], "issues": []}


def app_key():
    """A throwaway App credential; the mock never checks the JWT it signs."""
    if "app_key" not in state:
        pem = subprocess.run(["openssl", "genpkey", "-algorithm", "RSA", "-pkeyopt", "rsa_keygen_bits:2048"],
                             check=True, capture_output=True, text=True).stdout
        state["app_key"] = {"appId": "123456", "installationId": "7890123", "privateKeyPem": pem}
    return state["app_key"]


def iso(epoch):
    return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(epoch))


def created_issue(owner, repo, fields, number):
    """The 201 body GitHub returns for `POST /repos/{owner}/{repo}/issues`."""
    full = "%s/%s" % (owner, repo)
    now = iso(int(time.time()))
    labels = []
    for i, label in enumerate(fields.get("labels") or []):
        name = label.get("name") if isinstance(label, dict) else str(label)
        labels.append({"id": 7000 + i, "name": name, "color": "ededed", "default": False})
    return {
        "url": "https://api.github.com/repos/%s/issues/%d" % (full, number),
        "html_url": "https://github.com/%s/issues/%d" % (full, number),
        "id": 900000 + number,
        "node_id": "I_kwDOmock%06d" % number,
        "number": number,
        "title": fields.get("title", ""),
        "user": {"login": "integriq-mock[bot]", "id": 4242, "type": "Bot"},
        "labels": labels,
        "state": "open",
        "state_reason": None,
        "assignees": [],
        "milestone": None,
        "comments": 0,
        "created_at": now,
        "updated_at": now,
        "closed_at": None,
        "body": fields.get("body"),
    }


def corpus():
    items = []
    for i in range(TOTAL):
        if i < len(KNOWN):
            owner, repo, _ = KNOWN[i]
        else:
            owner, repo = "example-gemeente", "app-%02d" % i
        full = "%s/%s" % (owner, repo)
        sha = ("%040x" % (i * 7919 + 1))[-40:]
        items.append({
            "name": "publiccode.yml",
            "path": "publiccode.yml",
            "sha": sha,
            "url": "https://api.github.com/repositories/%d/contents/publiccode.yml?ref=%s" % (100000 + i, sha),
            "git_url": "https://api.github.com/repositories/%d/git/blobs/%s" % (100000 + i, sha),
            "html_url": "https://github.com/%s/blob/%s/publiccode.yml" % (full, sha),
            "repository": {
                "id": 100000 + i,
                "node_id": "R_kgDO%06d" % i,
                "name": repo,
                "full_name": full,
                "private": False,
                "owner": {"login": owner, "id": 5000 + i, "type": "Organization",
                          "html_url": "https://github.com/%s" % owner},
                "html_url": "https://github.com/%s" % full,
                "description": "Mock repository %d" % i,
                "fork": False,
                "url": "https://api.github.com/repos/%s" % full,
            },
            "score": 1.0,
        })
    return items


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, fmt, *args):
        pass

    def send_json(self, status, body, headers=None):
        raw = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(raw)))
        for key, value in (headers or {}).items():
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(raw)

    def rate_headers(self):
        return {
            "X-RateLimit-Limit": str(LIMIT),
            "X-RateLimit-Remaining": str(max(state["remaining"], 0)),
            "X-RateLimit-Reset": str(state["reset"]),
            "X-RateLimit-Used": str(LIMIT - max(state["remaining"], 0)),
            "X-RateLimit-Resource": "code_search",
        }

    def do_POST(self):
        url = urlparse(self.path)
        if url.path == "/__reset":
            query = parse_qs(url.query)
            limit = int(query.get("limit", [LIMIT])[0])
            state["remaining"] = limit
            state["reset"] = int(time.time()) + WINDOW
            state["log"] = []
            state["issues"] = []
            return self.send_json(200, {"remaining": limit, "reset": state["reset"]})
        if url.path == "/__stories":
            query = parse_qs(url.query)
            listed = put_stories(query.get("status", ["status:ready"])[0], query.get("ticked", ["0"])[0] == "1")
            return self.send_json(200, {"listed": listed})

        length = int(self.headers.get("Content-Length") or 0)
        raw = self.rfile.read(length) if length > 0 else b""
        self.record(raw)
        parts = [p for p in url.path.split("/") if p]

        if self.headers.get("Authorization") is None:
            return self.send_json(401, {"message": "Requires authentication",
                                        "documentation_url": "https://docs.github.com/rest"})

        # POST /app/installations/{id}/access_tokens
        if len(parts) == 4 and parts[0] == "app" and parts[1] == "installations" and parts[3] == "access_tokens":
            expires = int(time.time()) + 3600
            return self.send_json(201, {"token": "ghs_mock%s" % parts[2], "expires_at": iso(expires),
                                        "permissions": {"issues": "write", "metadata": "read"},
                                        "repository_selection": "selected"})

        # POST /repos/{owner}/{repo}/issues
        if len(parts) == 4 and parts[0] == "repos" and parts[3] == "issues":
            try:
                fields = json.loads(raw or b"{}")
            except ValueError:
                return self.send_json(400, {"message": "Problems parsing JSON"})
            if not isinstance(fields, dict) or not str(fields.get("title") or "").strip():
                return self.send_json(422, {"message": "Validation Failed",
                                            "errors": [{"resource": "Issue", "code": "missing_field", "field": "title"}]})
            issue = created_issue(parts[1], parts[2], fields, ISSUE_START + len(state["issues"]))
            state["issues"].append({"repository": "%s/%s" % (parts[1], parts[2]), "number": issue["number"],
                                    "title": issue["title"], "body": issue["body"], "labels": fields.get("labels") or []})
            return self.send_json(201, issue, {"Location": issue["url"]})

        # POST /repos/{owner}/{repo}/issues/{n}/comments
        if len(parts) == 6 and parts[0] == "repos" and parts[3] == "issues" and parts[5] == "comments":
            return self.send_json(201, {"id": 700000 + len(state["log"]), "body": json.loads(raw or b"{}").get("body", ""),
                                        "user": {"login": "integriq-example[bot]", "type": "Bot"}})

        # POST /orgs/{org}/hooks
        if len(parts) == 3 and parts[0] == "orgs" and parts[2] == "hooks":
            return self.send_json(201, {"id": 800000 + len(state["log"]), "active": True, "config": json.loads(raw or b"{}").get("config", {})})

        return self.send_json(404, {"message": "Not Found", "documentation_url": "https://docs.github.com/rest"})

    def do_PATCH(self):
        url = urlparse(self.path)
        length = int(self.headers.get("Content-Length") or 0)
        raw = self.rfile.read(length) if length > 0 else b""
        self.record(raw)
        parts = [p for p in url.path.split("/") if p]
        if len(parts) == 5 and parts[0] == "repos" and parts[3] == "issues":
            issue = next((i for i in LISTED if str(i["number"]) == parts[4]), None)
            if issue is None:
                return self.send_json(404, {"message": "Not Found"})
            # Apply the write as GitHub does, so a later poll reads the issue as it now is.
            patch = json.loads(raw or b"{}")
            if "labels" in patch:
                issue["labels"] = [{"name": l if isinstance(l, str) else l.get("name")} for l in patch["labels"]]
            for key in ("title", "body", "state"):
                if key in patch:
                    issue[key] = patch[key]
            issue["updated_at"] = iso(int(time.time()))
            return self.send_json(200, listed_issue(parts[1], parts[2], issue))
        return self.send_json(404, {"message": "Not Found"})

    def do_DELETE(self):
        self.record()
        parts = [p for p in urlparse(self.path).path.split("/") if p]
        if len(parts) == 4 and parts[0] == "orgs" and parts[2] == "hooks":
            return self.send_json(204, {})
        return self.send_json(404, {"message": "Not Found"})

    def repository_get(self, url):
        parts = [p for p in url.path.split("/") if p]
        if url.path == "/user":
            self.send_json(200, {"login": "integriq-example", "type": "User"}, self.rate_headers())
            return True
        if len(parts) == 3 and parts[0] == "repos":
            self.send_json(200, {"full_name": "%s/%s" % (parts[1], parts[2]), "private": False}, self.rate_headers())
            return True
        if len(parts) == 4 and parts[0] == "repos" and parts[3] == "issues":
            query = parse_qs(url.query)
            page = max(int(query.get("page", ["1"])[0] or 1), 1)
            chunk = LISTED[(page - 1) * PER_REPO_PAGE: page * PER_REPO_PAGE]
            headers = self.rate_headers()
            if page * PER_REPO_PAGE < len(LISTED):
                host = self.headers.get("Host", "localhost:%d" % PORT)
                rest = dict({k: v[0] for k, v in query.items()}, page=str(page + 1))
                headers["Link"] = '<http://%s%s?%s>; rel="next"' % (host, url.path, urlencode(rest))
            self.send_json(200, [listed_issue(parts[1], parts[2], i) for i in chunk], headers)
            return True
        return False

    def record(self, raw=b""):
        """Log the request; a JSON body is kept, so a test can read what was written."""
        try:
            body = json.loads(raw) if raw else None
        except ValueError:
            body = None
        state["log"].append({"method": self.command, "path": self.path, "at": int(time.time()),
                             "authorization": "present" if self.headers.get("Authorization") else "absent",
                             "apiVersion": self.headers.get("X-GitHub-Api-Version"), "body": body})

    def do_GET(self):
        url = urlparse(self.path)
        if url.path == "/__requests":
            return self.send_json(200, state["log"])
        if url.path == "/__issues":
            return self.send_json(200, state["issues"])
        if url.path == "/__app-key":
            return self.send_json(200, app_key())

        self.record()

        # GitHub refills the quota when the window ends.
        if int(time.time()) >= state["reset"]:
            state["remaining"] = LIMIT
            state["reset"] = int(time.time()) + WINDOW

        if url.path == "/search/issues":
            # The issues poll: `repo:<owner/name>` picks the repository, pull requests are left
            # out (`is:issue`); the other qualifiers are not applied, which an idempotent poll
            # tolerates. One page, the shape GitHub answers.
            query = parse_qs(url.query)
            words = query.get("q", [""])[0].split()
            repo = next((w[5:] for w in words if w.startswith("repo:")), "example/sandbox")
            owner, _, name = repo.partition("/")
            items = [listed_issue(owner, name, i) for i in LISTED if "pull_request" not in i]
            return self.send_json(200, {"total_count": len(items), "incomplete_results": False, "items": items},
                                  self.rate_headers())

        if url.path != "/search/code" and self.repository_get(url) is True:
            return None

        if url.path != "/search/code":
            return self.send_json(404, {"message": "Not Found",
                                        "documentation_url": "https://docs.github.com/rest"})

        if state["remaining"] <= 0:
            return self.send_json(403, {
                "message": "API rate limit exceeded for user ID 1.",
                "documentation_url": "https://docs.github.com/rest/overview/rate-limits-for-the-rest-api",
            }, self.rate_headers())

        state["remaining"] -= 1
        query = parse_qs(url.query)
        page = max(int(query.get("page", ["1"])[0] or 1), 1)
        per_page = min(max(int(query.get("per_page", ["30"])[0] or 30), 1), 100)
        items = corpus()
        last = max((len(items) + per_page - 1) // per_page, 1)
        chunk = items[(page - 1) * per_page: page * per_page]

        base = {k: v[0] for k, v in query.items()}
        host = self.headers.get("Host", "localhost:%d" % PORT)

        def link(p):
            q = dict(base, page=str(p))
            return "<http://%s/search/code?%s>" % (host, urlencode(q))

        rels = []
        if page < last:
            rels.append('%s; rel="next"' % link(page + 1))
            rels.append('%s; rel="last"' % link(last))
        if page > 1:
            rels.append('%s; rel="prev"' % link(page - 1))
            rels.append('%s; rel="first"' % link(1))

        headers = self.rate_headers()
        if rels:
            headers["Link"] = ", ".join(rels)

        return self.send_json(200, {"total_count": len(items), "incomplete_results": False,
                                    "items": chunk}, headers)


if __name__ == "__main__":
    ThreadingHTTPServer((os.environ.get("HOST", "0.0.0.0"), PORT), Handler).serve_forever()
