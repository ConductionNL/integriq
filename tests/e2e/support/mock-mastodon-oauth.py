#!/usr/bin/env python3
# A stand-in for one Mastodon instance's OAuth2 surface, for a sandbox run of
# OpenRegister's connect flow. Every token it hands out is fake.
import json, secrets, ssl, sys, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

CODES, TOKENS, LOG = {}, {}, []


class H(BaseHTTPRequestHandler):
    def _send(self, code, body=None, headers=None):
        data = b'' if body is None else json.dumps(body).encode()
        self.send_response(code)
        for k, v in (headers or {}).items():
            self.send_header(k, v)
        if body is not None:
            self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def _form(self):
        n = int(self.headers.get('Content-Length') or 0)
        raw = self.rfile.read(n).decode() if n else ''
        if 'json' in (self.headers.get('Content-Type') or ''):
            return json.loads(raw or '{}')
        return {k: v[0] for k, v in urllib.parse.parse_qs(raw).items()}

    def log_message(self, fmt, *args):
        sys.stderr.write('%s %s\n' % (self.command, self.path.split('?')[0]))

    def do_GET(self):
        u = urllib.parse.urlparse(self.path)
        q = {k: v[0] for k, v in urllib.parse.parse_qs(u.query).items()}
        LOG.append(['GET', u.path, sorted(q)])
        if u.path == '/oauth/authorize':
            code = secrets.token_hex(8)
            CODES[code] = q
            loc = q['redirect_uri'] + ('&' if '?' in q['redirect_uri'] else '?') + urllib.parse.urlencode({'code': code, 'state': q.get('state', '')})
            return self._send(302, None, {'Location': loc})
        auth = self.headers.get('Authorization', '')
        token = auth[7:] if auth.startswith('Bearer ') else ''
        if u.path == '/api/v1/accounts/verify_credentials':
            if token not in TOKENS:
                return self._send(401, {'error': 'invalid token'})
            return self._send(200, {'id': '1', 'username': 'mockuser', 'acct': 'mockuser', 'display_name': 'Mock User'})
        if u.path == '/_log':
            return self._send(200, LOG)
        return self._send(404, {'error': 'not found'})

    def do_POST(self):
        u = urllib.parse.urlparse(self.path)
        f = self._form()
        LOG.append(['POST', u.path, sorted(f)])
        if u.path == '/api/v1/apps':
            return self._send(200, {'id': '1', 'name': f.get('client_name', ''), 'client_id': 'mock-client-' + secrets.token_hex(4), 'client_secret': secrets.token_hex(16), 'redirect_uri': f.get('redirect_uris', '')})
        if u.path == '/oauth/token':
            if f.get('grant_type') == 'authorization_code' and f.get('code') in CODES:
                CODES.pop(f['code'])
            elif f.get('grant_type') == 'refresh_token':
                pass
            else:
                return self._send(400, {'error': 'invalid_grant'})
            tok = 'mock-at-' + secrets.token_hex(8)
            TOKENS[tok] = True
            return self._send(200, {'access_token': tok, 'refresh_token': 'mock-rt-' + secrets.token_hex(8), 'token_type': 'Bearer', 'expires_in': 3600, 'scope': 'read:accounts read:statuses write:statuses write:media', 'created_at': 0})
        if u.path == '/oauth/revoke':
            TOKENS.pop(f.get('token', ''), None)
            return self._send(200, {})
        return self._send(404, {'error': 'not found'})


if __name__ == '__main__':
    d = sys.argv[1]
    srv = ThreadingHTTPServer(('127.0.0.1', 443), H)
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(d + '/srv.crt', d + '/srv.key')
    srv.socket = ctx.wrap_socket(srv.socket, server_side=True)
    srv.serve_forever()
