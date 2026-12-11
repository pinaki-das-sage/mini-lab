#!/usr/bin/env python3
"""Exercise the actual vendor-spend SQL against a SQLite stand-in, not Oracle."""
from pathlib import Path
import re
import sqlite3

source = (Path(__file__).resolve().parents[1] / 'app/export/vendor_spend.php').read_text()
match = re.search(r"\$db->select\(\s*'(SELECT.*?)',\s*\['currency'", source, re.S)
assert match, 'Vendor-spend query not found'
with sqlite3.connect(':memory:') as db:
    db.executescript('''
        CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_NAME TEXT);
        CREATE TABLE INVOICES (VENDOR_ID INTEGER, CURRENCY_CODE TEXT, TOTAL_AMOUNT NUMERIC, STATUS TEXT);
        INSERT INTO VENDORS VALUES (1, 'Same'), (2, 'Same'), (3, 'No invoices');
        INSERT INTO INVOICES VALUES
          (1, 'USD', 10.25, 'APPROVED'), (1, 'USD', 5.50, 'DRAFT'),
          (1, 'EUR', 1000, 'APPROVED'), (2, 'USD', 7, 'REJECTED');
    ''')
    assert db.execute(match.group(1), {'currency': 'USD', 'status': None}).fetchall() == [
        (1, 'Same', 15.75), (2, 'Same', 7)
    ]
    assert db.execute(match.group(1), {'currency': 'USD', 'status': 'APPROVED'}).fetchall() == [(1, 'Same', 10.25)]
    assert db.execute(match.group(1), {'currency': 'USD', 'status': 'PENDING_APPROVAL'}).fetchall() == []
    assert db.execute(match.group(1), {'currency': 'GBP', 'status': None}).fetchall() == []
print('Vendor-spend SQL checks passed (SQLite stand-in).')
