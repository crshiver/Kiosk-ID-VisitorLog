import json
import os
import re
import tempfile
import threading
from datetime import datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from openpyxl import Workbook, load_workbook

ROOT = Path(__file__).resolve().parent
LOG = ROOT / 'data' / 'visitors.xlsx'
REASONS = ['Appointment', 'Meeting', 'Delivery', 'Service or maintenance', 'Interview', 'Other']
HEADERS = ['Visitor name', 'ID number', 'Scan date', 'Scan time', 'Reason for visit', 'Raw scan (JSON string)']
LOCK = threading.Lock()


def identity(raw):
    if not isinstance(raw, str) or len(raw) > 16000:
        raise ValueError('Scan is too long or invalid.')
    fields = {}
    for line in raw.splitlines():
        m = re.match(r'^(?:(?:ANSI .*?)?(?:DL|ID))?(DCS|DAB|DAC|DCT|DAQ)(.+)$', line.strip())
        if m:
            fields[m[1]] = m[2].strip()
    first = fields.get('DAC') or fields.get('DCT', '')
    last = fields.get('DCS') or fields.get('DAB', '')
    number = fields.get('DAQ', '')
    if not (first and last and number):
        raise ValueError('Could not read the name and ID number. Clear the scan and scan the barcode again.')
    return f'{first} {last}', number


def record(data, path):
    raw = data.get('raw')
    name, number = identity(raw)
    reason = data.get('reason')
    if reason not in REASONS:
        raise ValueError('Select a reason for your visit.')
    if reason == 'Other':
        other = data.get('other')
        if not isinstance(other, str) or not 1 <= len(other.strip()) <= 200:
            raise ValueError('Enter a reason of up to 200 characters.')
        reason = 'Other: ' + other.strip()
    try:
        stamp = datetime.fromisoformat(data['scannedAt'].replace('Z', '+00:00'))
        if stamp.tzinfo is None:
            raise ValueError
        stamp = stamp.astimezone().replace(tzinfo=None, microsecond=0)
    except (KeyError, AttributeError, OverflowError, ValueError):
        raise ValueError('Invalid scan time. Please rescan.') from None
    dump = json.dumps(raw, ensure_ascii=True)
    if len(dump) > 32767 or re.search(r'[\x00-\x1f]', name + number + reason):
        raise ValueError('Invalid characters or scan too long for Excel.')
    with LOCK:
        path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        if path.exists():
            book = load_workbook(path)
            sheet = book['Visitors']
        else:
            book = Workbook()
            sheet = book.active
            sheet.title = 'Visitors'
            sheet.append(HEADERS)
            sheet.freeze_panes = 'A2'
            for col, width in zip('ABCDEF', [30, 24, 16, 16, 38, 64]):
                sheet.column_dimensions[col].width = width
        tmp = None
        try:
            sheet.append([name, number, stamp.date(), stamp.time(), reason, dump])
            row = sheet[sheet.max_row]
            for i in (0, 1, 4, 5):
                row[i].data_type = 's'
            row[2].number_format = 'yyyy-mm-dd'
            row[3].number_format = 'hh:mm:ss'
            with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as f:
                tmp = Path(f.name)
            book.save(tmp)
            os.replace(tmp, path)
        finally:
            book.close()
            if tmp:
                tmp.unlink(missing_ok=True)


class Handler(BaseHTTPRequestHandler):
    def reply(self, status, body, kind='application/json'):
        self.send_response(status)
        self.send_header('Content-Type', kind + '; charset=utf-8')
        self.send_header('Cache-Control', 'no-store')
        self.send_header('X-Frame-Options', 'DENY')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path == '/':
            self.reply(200, (ROOT / 'kiosk.html').read_bytes(), 'text/html')
        elif self.path == '/zxing/index.min.js':
            self.reply(200, (ROOT / 'public/zxing/index.min.js').read_bytes(), 'application/javascript')
        elif self.path in ('/reasons', '/?api=reasons'):
            self.reply(200, json.dumps(REASONS).encode())
        else:
            self.send_error(404)

    def do_POST(self):
        if self.path not in ('/scan', '/visit', '/?api=scan', '/?api=visit'):
            return self.send_error(404)
        port = self.server.server_port
        if self.headers.get('Origin') not in (None, f'http://localhost:{port}', f'http://127.0.0.1:{port}') or self.headers.get_content_type() != 'application/json':
            return self.send_error(403)
        try:
            size = int(self.headers.get('Content-Length', 0))
            if not 0 < size <= 100000:
                raise ValueError('Invalid scan size.')
            data = json.loads(self.rfile.read(size))
            if not isinstance(data, dict):
                raise ValueError('Invalid scan.')
            if self.path in ('/scan', '/?api=scan'):
                name, _ = identity(data.get('raw'))
                result = {'name': name}
            else:
                record(data, LOG)
                result = {'saved': True}
        except ValueError as exc:
            return self.reply(400, json.dumps({'error': str(exc)}).encode())
        except Exception:
            return self.reply(503, b'{"error":"Could not save the log. Ask reception to check the workbook and retry."}')
        self.reply(200, json.dumps(result).encode())


if __name__ == '__main__':
    with ThreadingHTTPServer(('127.0.0.1', 8000), Handler) as server:
        print('Visitor kiosk: http://127.0.0.1:8000', flush=True)
        server.serve_forever()
