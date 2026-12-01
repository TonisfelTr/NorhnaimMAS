"""No external packages: python3 -m unittest discover -s telemedicine/tests -p 'test_audit_bridge.py' -v"""
from __future__ import annotations
import hashlib
import hmac
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import secrets
import sys
import threading
import time
import unittest
from unittest.mock import patch
from urllib.request import Request, urlopen
from urllib.error import HTTPError

P = Path(__file__).resolve().parents[1] / 'signaling'
sys.path.insert(0, str(P))
TEST_SIGNING_SECRET = 'aa' * 32
TEST_TURN_SECRET = 'b' * 64
from tokens import issue, verify, TokenError
# Import with synthetic credentials and no external audit destination.
# The explicit loopback fixture below is used only while HttpTests run.
with patch.dict(os.environ, {'TELEMEDICINE_SIGNALING_SECRET': TEST_SIGNING_SECRET,
                            'TELEMEDICINE_TURN_SECRET': TEST_TURN_SECRET,
                            'TELEMEDICINE_AUDIT_URL': '',
                            'TELEMEDICINE_AUDIT_SECRET': 'fixture-journal-' * 4,
                            'TELEMEDICINE_APPOINTMENT_GUARD_URL': ''}):
    import server
from audit import AuditEmitter


class TokenTests(unittest.TestCase):
    def test_scheduled_claim_is_signed(self):
        secret = bytes.fromhex(TEST_SIGNING_SECRET)
        token = issue(secret, secrets.token_urlsafe(20), 'doctor', registry_record_id=71)
        self.assertEqual(verify(secret, token)['registry_record_id'], 71)
        self.assertNotIn('patient', verify(secret, token))
        with self.assertRaises(ValueError):
            issue(secret, secrets.token_urlsafe(20), 'doctor', registry_record_id=-2)
        with self.assertRaises(TokenError):
            verify(secret, token + 'x')


class StoreTests(unittest.TestCase):
    def setUp(self):
        self.store = server.RoomStore(20)
        self.room = secrets.token_urlsafe(20)

    def test_two_slots_appointments_and_session(self):
        self.assertFalse(self.store.join(self.room, 'doctor', 'session-doctor', 101))
        self.assertTrue(self.store.join(self.room, 'patient', 'session-patient', 101))
        with self.assertRaises(PermissionError):
            self.store.join(self.room, 'doctor', 'session-second-doctor', 101)
        with self.assertRaises(PermissionError):
            self.store.join(self.room, 'doctor', 'wrong-record', 102)
        with self.assertRaises(LookupError):
            self.store.poll(self.room, 'doctor', 'wrong-session', 0)
        events = self.store.poll(self.room, 'doctor', 'session-doctor', 0)
        self.assertEqual(events['events'][0]['type'], 'peer-ready')
        self.store.media(self.room, 'doctor', 'session-doctor', 'connected')
        self.store.media(self.room, 'patient', 'session-patient', 'connected')
        self.store.emit(self.room, 'doctor', 'session-doctor', 'offer', {'type': 'offer', 'sdp': 'v=0\r\n'})
        remote = self.store.poll(self.room, 'patient', 'session-patient', 0)
        self.assertEqual(remote['events'][0]['type'], 'offer')
        self.store.leave(self.room, 'patient', 'session-patient')
        with self.assertRaises(LookupError):
            self.store.poll(self.room, 'patient', 'session-patient', 0)
        self.assertEqual(self.store.poll(self.room, 'doctor', 'session-doctor', events['next'])['events'][-1]['type'], 'hangup')

    def test_demo_and_scheduled_room_do_not_mix(self):
        self.store.join(self.room, 'doctor', 'test-session', None)
        with self.assertRaises(PermissionError):
            self.store.join(self.room, 'patient', 'other-session', 1)


class JournalFixtureHandler(BaseHTTPRequestHandler):
    """Test-only Laravel substitute: verifies the actual signed guard request."""
    secret = 'fixture-journal-' * 4
    calls = []

    def log_message(self, *args):
        pass

    def reply(self, status, value=None):
        raw = json.dumps(value).encode('utf-8') if value is not None else b''
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_POST(self):
        if self.path not in ('/journal/authorize', '/audit'):
            self.reply(404, {}); return
        try:
            size = int(self.headers.get('Content-Length', '0'))
            if not 0 < size <= 16384:
                self.reply(400, {}); return
            raw = self.rfile.read(size)
            stamp = self.headers.get('X-Telemedicine-Timestamp', '')
            if abs(int(stamp) - int(time.time())) > 60:
                self.reply(401, {}); return
            prefix = ('telemedicine-journal-v1\n' if self.path == '/journal/authorize' else '')
            expected = 'sha256=' + hmac.new(self.secret.encode(),
                (prefix + stamp + '.').encode() + raw, hashlib.sha256).hexdigest()
            if not hmac.compare_digest(self.headers.get('X-Telemedicine-Signature', ''), expected):
                self.reply(401, {}); return
            payload = json.loads(raw)
            if self.path == '/audit':
                self.reply(201); return
            if (not isinstance(payload, dict) or set(payload) != {'audience', 'registry_record_id'}
                    or payload['audience'] != 'telemedicine-journal-v1'
                    or type(payload['registry_record_id']) is not int):
                self.reply(400, {}); return
            record = payload['registry_record_id']
            type(self).calls.append(record)
            if record == 1013:
                self.reply(503, {}); return
            self.reply(200, {'allowed': record == 1011})
        except (ValueError, TypeError, OSError):
            self.reply(400, {})


class HttpTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        JournalFixtureHandler.calls = []
        gate = ThreadingHTTPServer(('127.0.0.1', 0), JournalFixtureHandler)
        gate_thread = threading.Thread(target=gate.serve_forever, daemon=True)
        gate_thread.start()
        cls.addClassCleanup(cls.stop_http, gate, gate_thread)
        base = f'http://127.0.0.1:{gate.server_port}'
        env = patch.dict(os.environ, {
            'TELEMEDICINE_APPOINTMENT_GUARD_URL': base + '/journal/authorize',
            'TELEMEDICINE_AUDIT_URL': base + '/audit',
            'TELEMEDICINE_AUDIT_SECRET': JournalFixtureHandler.secret,
            'no_proxy': '*', 'NO_PROXY': '*',
        })
        env.start(); cls.addClassCleanup(env.stop)
        sink = AuditEmitter(base + '/audit', JournalFixtureHandler.secret, allow_loopback_for_tests=True)
        previous = server.AUDIT
        server.AUDIT = sink
        cls.addClassCleanup(sink.close)
        cls.addClassCleanup(setattr, server, 'AUDIT', previous)
        cls.httpd = ThreadingHTTPServer(('127.0.0.1', 0), server.Handler)
        cls.thread = threading.Thread(target=cls.httpd.serve_forever, daemon=True)
        cls.thread.start()
        cls.addClassCleanup(cls.stop_http, cls.httpd, cls.thread)
        cls.url = f'http://127.0.0.1:{cls.httpd.server_port}'
        cls.key = bytes.fromhex(TEST_SIGNING_SECRET)

    @staticmethod
    def stop_http(httpd, thread):
        httpd.shutdown(); httpd.server_close(); thread.join(timeout=3)

    def setUp(self):
        self.__class__.room = secrets.token_urlsafe(20)

    @classmethod
    def request(cls, endpoint, role='doctor', method='GET', session=None, payload=None, registry_record_id=1011):
        token = issue(cls.key, cls.room, role, registry_record_id=registry_record_id)
        headers = {'Authorization': 'Bearer ' + token}
        if session: headers['X-Telemedicine-Session'] = session
        body = json.dumps(payload).encode('utf-8') if payload is not None else None
        if body: headers['Content-Type'] = 'application/json'
        req = Request(cls.url + endpoint, data=body, headers=headers, method=method)
        try:
            with urlopen(req, timeout=5) as rsp:
                return rsp.status, json.load(rsp)
        except HTTPError as err:
            return err.code, json.load(err)

    def test_join_media_leave_with_session(self):
        before = JournalFixtureHandler.calls.count(1011)
        status, doctor = self.request('/api/join', method='POST', payload={})
        self.assertEqual(status, 200)
        self.assertGreater(JournalFixtureHandler.calls.count(1011), before)
        self.assertTrue(doctor['session'])
        status, _ = self.request('/api/join', method='POST', payload={})
        self.assertEqual(status, 403)
        status, patient = self.request('/api/join', role='patient', method='POST', payload={})
        self.assertEqual(status, 200)
        status, _ = self.request('/api/media', method='POST', session=doctor['session'], payload={'state':'connected'})
        self.assertEqual(status, 200)
        status, _ = self.request('/api/media', method='POST', role='patient', session=patient['session'], payload={'state':'connected'})
        self.assertEqual(status, 200)
        status, _ = self.request('/api/media', method='POST', session='not-real', payload={'state':'connected'})
        self.assertEqual(status, 409)
        status, _ = self.request('/api/leave', method='POST', role='patient', session=patient['session'], payload={})
        self.assertEqual(status, 200)
        status, _ = self.request('/api/leave', method='POST', session=doctor['session'], payload={})
        self.assertEqual(status, 200)


    def test_scheduled_join_denied_by_journal(self):
        before = JournalFixtureHandler.calls.count(1012)
        status, result = self.request('/api/join', method='POST', payload={}, registry_record_id=1012)
        self.assertIn(status, (401, 403))
        self.assertFalse(result.get('session'))
        self.assertGreater(JournalFixtureHandler.calls.count(1012), before)

    def test_scheduled_join_fails_closed_when_journal_unavailable(self):
        before = JournalFixtureHandler.calls.count(1013)
        status, result = self.request('/api/join', method='POST', payload={}, registry_record_id=1013)
        self.assertIn(status, (401, 403))
        self.assertFalse(result.get('session'))
        self.assertGreater(JournalFixtureHandler.calls.count(1013), before)


class CaptureAuditHandler(BaseHTTPRequestHandler):
    messages = []
    secret = 'x' * 40
    def log_message(self, *args): pass
    def do_POST(self):
        raw = self.rfile.read(int(self.headers['Content-Length']))
        stamp = self.headers['X-Telemedicine-Timestamp']
        expected = 'sha256=' + hmac.new(self.secret.encode(),
            stamp.encode() + b'.' + raw, hashlib.sha256).hexdigest()
        if not hmac.compare_digest(self.headers['X-Telemedicine-Signature'], expected):
            self.send_response(401); self.end_headers(); return
        self.messages.append(json.loads(raw))
        self.send_response(201); self.send_header('Content-Length', '0'); self.end_headers()


class SinkTests(unittest.TestCase):
    def test_room_emits_real_transitions_to_signed_endpoint(self):
        CaptureAuditHandler.messages = []
        httpd = ThreadingHTTPServer(('127.0.0.1', 0), CaptureAuditHandler)
        thread = threading.Thread(target=httpd.serve_forever, daemon=True)
        thread.start()
        sink = AuditEmitter(f'http://127.0.0.1:{httpd.server_port}/audit', CaptureAuditHandler.secret, allow_loopback_for_tests=True)
        previous = server.AUDIT
        server.AUDIT = sink
        try:
            store = server.RoomStore(20)
            room = secrets.token_urlsafe(20)
            store.join(room, 'doctor', 'session-doc', 991)
            store.join(room, 'patient', 'session-pat', 991)
            store.media(room, 'doctor', 'session-doc', 'connected')
            store.media(room, 'patient', 'session-pat', 'connected')
            store.leave(room, 'patient', 'session-pat')
            deadline = time.time() + 5
            while len(CaptureAuditHandler.messages) < 8 and time.time() < deadline:
                time.sleep(.05)
        finally:
            server.AUDIT = previous
            sink.close()
            httpd.shutdown(); httpd.server_close(); thread.join(timeout=3)
        events = [item['event'] for item in CaptureAuditHandler.messages]
        for kind in ('room_created', 'participant_joined', 'media_connected', 'participant_left', 'call_ended'):
            self.assertIn(kind, events)
        self.assertEqual(sum(item.get('event') == 'media_connected' for item in CaptureAuditHandler.messages), 2)
        self.assertTrue(all(item.get('registry_record_id') == 991 for item in CaptureAuditHandler.messages if item.get('event') != 'bridge_heartbeat'))

    def test_real_hmac_delivery_and_heartbeat(self):
        CaptureAuditHandler.messages = []
        httpd = ThreadingHTTPServer(('127.0.0.1',0), CaptureAuditHandler)
        worker = threading.Thread(target=httpd.serve_forever, daemon=True)
        worker.start()
        sink = AuditEmitter(f'http://127.0.0.1:{httpd.server_port}/audit', CaptureAuditHandler.secret,
                            heartbeat_seconds=30, allow_loopback_for_tests=True)
        sink.emit(123, 'room_' + secrets.token_urlsafe(20), 'participant_joined', 'doctor')
        deadline = time.time() + 5
        while len(CaptureAuditHandler.messages) < 2 and time.time() < deadline:
            time.sleep(.05)
        sink.close(); httpd.shutdown(); httpd.server_close(); worker.join(timeout=3)
        events = {item['event']: item for item in CaptureAuditHandler.messages}
        self.assertIn('bridge_heartbeat', events)
        self.assertIn('participant_joined', events)
        self.assertEqual(events['participant_joined']['registry_record_id'], 123)
        self.assertNotIn('token', events['participant_joined'])
        self.assertNotIn('sdp', events['participant_joined'])


if __name__ == '__main__':
    unittest.main()
