import json
import tempfile
import unittest
from datetime import datetime
from pathlib import Path

from kiosk import HEADERS, load_workbook, record


class CheckInTest(unittest.TestCase):
    def test_workbook_roundtrip(self):
        raw = '@\nANSI 636000000000DL00000000DLDAQ00042\r\nDCSExample\nDACSam\n'
        stamp = '2026-05-10T12:34:56+00:00'
        visit = dict(raw=raw, scannedAt=stamp, reason='Meeting')
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / 'log.xlsx'
            record(visit, path)
            for bad in [dict(raw='incomplete'), dict(reason='Other', other=' '), dict(reason='invalid')]:
                with self.assertRaises(ValueError):
                    record(visit | bad, path)
            record(visit | dict(reason='Other', other='Equipment pickup'), path)
            wb = load_workbook(path)
            header, first, second = list(wb.active.values)
            self.assertEqual(list(header), HEADERS)
            self.assertEqual(first[:2], ('Sam Example', '00042'))
            local = datetime.fromisoformat(stamp).astimezone()
            self.assertEqual(first[2].date(), local.date())
            self.assertEqual(first[3], local.time())
            self.assertEqual(first[4], 'Meeting')
            self.assertEqual(second[4], 'Other: Equipment pickup')
            self.assertEqual(json.loads(second[-1]), raw)
            wb.close()
