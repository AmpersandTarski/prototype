#!/usr/bin/env python3
"""time-conjuncts.py

Times the violation query of every conjunct in backend/generics/conjuncts.json of this repository against
the database of the trial stack of measure-scale.sh, in one database session, and prints the slowest."""
import json, os, subprocess, datetime
REPO = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..')
db = 'reg-zz-scale-db'
cs = json.load(open(os.path.join(REPO, 'backend', 'generics', 'conjuncts.json')))
dbname = subprocess.run(['docker', 'exec', db, 'mariadb', '-uroot', '-pampersand', '-N', '-e', 'SHOW DATABASES'],
                        capture_output=True, text=True).stdout.split()
dbname = [d for d in dbname if d not in ('information_schema', 'mysql', 'performance_schema', 'sys')][0]
sql = [f'USE `{dbname}`;']
for c in cs:
    q = c['violationsSQL'].replace('_SESSION', 'none').rstrip(';')
    sql.append(f"SELECT 'T', '{c['id']}', NOW(6);")
    sql.append(f"SELECT 'N', '{c['id']}', COUNT(*) FROM ({q}) AS q_;")
sql.append("SELECT 'T', 'end', NOW(6);")
out = subprocess.run(['docker', 'exec', '-i', db, 'mariadb', '-uroot', '-pampersand', '-N'], input='\n'.join(sql),
                     capture_output=True, text=True)
if out.returncode: print(out.stderr[:2000])
ts, ns = [], {}
for line in out.stdout.splitlines():
    f = line.split('\t')
    if f[0] == 'T': ts.append((f[1], datetime.datetime.fromisoformat(f[2])))
    elif f[0] == 'N': ns[f[1]] = f[2]
rules = {c['id']: ','.join(c['invariantRuleNames'] + c['signalRuleNames']) for c in cs}
rows = sorted(((ts[i + 1][1] - ts[i][1]).total_seconds() * 1000, ts[i][0]) for i in range(len(ts) - 1))
print('database', dbname, 'conjuncts', len(cs), 'total %.0f ms' % sum(r[0] for r in rows))
for ms, cid in rows[-18:][::-1]:
    print('%8.1f ms  %6s viol  %-10s %s' % (ms, ns.get(cid, '?'), cid, rules[cid][:90]))
