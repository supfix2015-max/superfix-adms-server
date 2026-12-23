#!/usr/bin/env python3
"""Checks the T-SQL that Laravel's SQL Server grammar generated during run.php.

    ADMS_SIM_TSQL=/tmp/tsql.log php tests/HttpSimulator/run.php
    pip install sqlglot && python3 tests/HttpSimulator/check-tsql.py /tmp/tsql.log

For every statement on the ledger, registry and audit tables: does it parse as T-SQL, do the
columns exist in the bundled DBA scripts, and does adms_v2_app hold the permission it needs?
This is static. It does not replace a run on a real SQL Server.
"""
import json, re, sys
from pathlib import Path
import sqlglot
from sqlglot import exp

ROOT = Path(__file__).resolve().parents[2]
SCRIPTS = ['docs/sql/adms-fingerprint-sync-reviews.sql', 'database/sql/device_registry.sql', 'database/sql/fingerprint_inventory_reports.sql',
           'database/sql/employee_enrollments.sql', 'docs/sql/adms-device-employee-registration.sql', 'database/sql/fingerprint_identity_links.sql']
tables, grants = {}, {}
for name in SCRIPTS:
    text = (ROOT / name).read_text()
    for m in re.finditer(r'CREATE TABLE \[?adms\]?\.\[?(\w+)\]?\s*\((.*?)\n\s*\);', text, re.S):
        cols = re.findall(r'(?:^|,)\s*\[?(\w+)\]?\s+(?:bigint|int|tinyint|bit|char|varchar|nvarchar|datetime2)\b', m.group(2), re.M)
        tables[m.group(1).lower()] = {c.lower() for c in cols}
    for m in re.finditer(r'GRANT ([A-Z, ]+) ON \[?adms\]?\.\[?(\w+)\]? TO', text):
        grants.setdefault(m.group(2).lower(), set()).update(x.strip() for x in m.group(1).split(','))

seen, problems, parsed = set(), [], 0
for line in open(sys.argv[1]):
    connection, sql, bindings = json.loads(line)
    if connection == 'inspect' or sql in seen:
        continue
    seen.add(sql)
    try:
        tree = sqlglot.parse_one(sql, dialect='tsql')
    except sqlglot.errors.ParseError as e:
        problems.append(f'does not parse: {sql[:140]} ({str(e)[:80]})')
        continue
    parsed += 1
    if re.search(r'\blimit\s+\d|`|\bon conflict\b', sql, re.I):
        problems.append(f'not T-SQL: {sql[:140]}')
    if sql.count('?') != bindings:
        problems.append(f'{bindings} bindings for {sql.count("?")} markers: {sql[:140]}')
    if bindings > 2100:
        problems.append(f'more than 2100 parameters: {sql[:140]}')
    names = {t.name.lower() for t in tree.find_all(exp.Table)}
    for t in names & tables.keys():
        verb = {exp.Select: 'SELECT', exp.Insert: 'INSERT', exp.Update: 'UPDATE', exp.Delete: 'DELETE', exp.Merge: 'UPDATE'}.get(type(tree), type(tree).__name__)
        need = {verb} | ({'SELECT'} if verb == 'UPDATE' or 'with(' in sql else set())
        if 'updlock' in sql:
            need.add('UPDATE')
        if need - grants.get(t, set()):
            problems.append(f'missing permission {sorted(need - grants.get(t, set()))} on {t}: {sql[:140]}')
        if len(names) == 1:
            bad = {c.name.lower() for c in tree.find_all(exp.Column) if c.name} - tables[t] - {'exists', 'employee_name', 'total', 'object_id', 'template_data'}
            if bad:
                problems.append(f'unknown columns {sorted(bad)} on {t}: {sql[:140]}')

touched = sorted({t for s in seen for t in tables if re.search(r'\[?adms\]?\.\[?' + t + r'\b', s, re.I)})
print(f'{parsed} distinct statements parsed as T-SQL; schema and permissions checked on: {", ".join(touched)}')
print(f'{len(problems)} problems')
print('\n'.join('  - ' + p for p in problems))
sys.exit(1 if problems else 0)
