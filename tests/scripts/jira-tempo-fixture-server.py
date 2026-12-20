# SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
# SPDX-License-Identifier: EUPL-1.2
"""Serve integriq's synthetic Jira/Tempo fixture (no real data) as Jira Cloud and Tempo Cloud, read only.

Usage: python3 -I jira-tempo-fixture-server.py <fixture.json> <port> <call log>
Used by jira-tempo-live-run.sh (openspec/changes/jira-tempo-sync, task 3.1). Any write is refused with 405 and logged.
"""
import json, sys, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
FX = json.load(open(sys.argv[1]))
PORT = int(sys.argv[2])
LOG = open(sys.argv[3], 'a')
class H(BaseHTTPRequestHandler):
    def do_GET(self):
        u = urllib.parse.urlparse(self.path); p = u.path
        LOG.write(f"GET {self.path}\n"); LOG.flush()
        if p.endswith('/rest/api/3/myself'): body = {'accountId': 'acc-sync'}
        elif p.endswith('/rest/api/3/search/jql'): body = {'issues': FX['issues'], 'isLast': True}
        elif p.endswith('/rest/api/3/status'): body = []
        elif '/worklogs/user/' in p:
            acc = urllib.parse.unquote(p.rsplit('/', 1)[1])
            body = {'results': [w for w in FX['worklogs'] if w.get('author', {}).get('accountId') == acc], 'metadata': {}}
        elif p.endswith('/worklogs'): body = {'results': FX['worklogs'], 'metadata': {}}
        elif p.endswith('/work-attributes'): body = {'results': [], 'metadata': {}}
        else: body = {}
        b = json.dumps(body).encode()
        self.send_response(200); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_POST(self):
        LOG.write(f"POST {self.path} REFUSED (read-only sync)\n"); LOG.flush()
        self.send_response(405); self.end_headers()
    def log_message(self, *a): pass
ThreadingHTTPServer(('127.0.0.1', PORT), H).serve_forever()
