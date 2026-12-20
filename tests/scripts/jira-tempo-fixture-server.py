# SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
# SPDX-License-Identifier: EUPL-1.2
"""Serve integriq's synthetic Jira/Tempo fixtures (no real data) as Jira Cloud and Tempo Cloud, read only.

Usage: python3 -I jira-tempo-fixture-server.py <convergence.json> <port> <call log> [crm-objects.json]
Used by jira-tempo-live-run.sh (openspec/changes/jira-tempo-sync, tasks 2.4, 3.1, 3.3). Any write is refused with 405
and logged. The optional CRM fixture is served for the AQ, BEHEER and BKISS projects: its issues get ids (9001...)
and their comments embedded as Jira's search does.
"""
import json
import sys
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

FX = json.load(open(sys.argv[1]))
PORT = int(sys.argv[2])
LOG = open(sys.argv[3], 'a')
CRM = json.load(open(sys.argv[4])) if len(sys.argv) > 4 else {'issues': [], 'comments': {}, 'accounts': {'results': []}}
CRM_PROJECTS = ('AQ', 'BEHEER', 'BKISS')
CRM_ISSUES = []
for number, issue in enumerate(CRM['issues']):
    issue = json.loads(json.dumps(issue))
    issue['id'] = str(9001 + number)
    comments = CRM['comments'].get(issue['key'], [])
    issue['fields']['comment'] = {'comments': comments, 'total': len(comments), 'maxResults': len(comments) or 50}
    issue['fields'].setdefault('project', {'key': issue['key'].split('-')[0]})
    issue['fields'].setdefault('updated', '2026-12-01T10:00:00.000+0100')
    CRM_ISSUES.append(issue)


def search(jql):
    if 'issuetype in ("Epic", "Sales Kanaal")' in jql:
        return [i for i in CRM_ISSUES if i['fields']['issuetype']['name'] in ('Epic', 'Sales Kanaal')]
    if any(p in jql for p in CRM_PROJECTS) and 'ABC' not in jql:
        return CRM_ISSUES
    return FX['issues']


def answer(path, query):
    if path.endswith('/rest/api/3/myself'):
        return {'accountId': 'acc-sync'}
    if path.endswith('/rest/api/3/search/jql'):
        return {'issues': search(query.get('jql', [''])[0]), 'isLast': True}
    if path.endswith('/rest/api/3/status'):
        return []
    if path.endswith('/comment'):
        issue = next((i for i in CRM_ISSUES + FX['issues'] if i.get('id') == path.split('/')[-2]), None)
        comments = (issue or {}).get('fields', {}).get('comment', {}).get('comments', [])
        return {'comments': comments, 'total': len(comments), 'startAt': 0, 'maxResults': len(comments) or 50}
    if '/worklogs/user/' in path:
        account = urllib.parse.unquote(path.rsplit('/', 1)[1])
        return {'results': [w for w in FX['worklogs'] if w.get('author', {}).get('accountId') == account], 'metadata': {}}
    if path.endswith('/worklogs'):
        return {'results': FX['worklogs'], 'metadata': {}}
    if path.endswith('/accounts'):
        return {'results': CRM['accounts']['results'], 'metadata': {}}
    if path.endswith('/work-attributes'):
        return {'results': [], 'metadata': {}}
    return {}


class Handler(BaseHTTPRequestHandler):
    def do_GET(self):
        url = urllib.parse.urlparse(self.path)
        LOG.write(f"GET {self.path}\n")
        LOG.flush()
        body = json.dumps(answer(url.path, urllib.parse.parse_qs(url.query))).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def refuse(self):
        LOG.write(f"{self.command} {self.path} REFUSED (read-only sync)\n")
        LOG.flush()
        self.send_response(405)
        self.end_headers()

    do_POST = do_PUT = do_PATCH = do_DELETE = refuse

    def log_message(self, *args):
        pass


ThreadingHTTPServer(('127.0.0.1', PORT), Handler).serve_forever()
