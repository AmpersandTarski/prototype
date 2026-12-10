#!/usr/bin/env python3
"""gen-scale.py <requests> <with|without> <project dir> [rules]

Writes a regression project with <requests> requests in the initial population and <rules> process rules
(default 2) that each of them violates. The variant 'with' declares one relation with RECORDS, so the
compiler adds the machinery of actors (Ampersand#1802); 'without' is the same script without it.
The project directory lies in test/projects of this repository; any other place is refused."""
import os
import sys

PROJECTS = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'test', 'projects'))
n, variant, d = int(sys.argv[1]), sys.argv[2], os.path.realpath(sys.argv[3])
rules = int(sys.argv[4]) if len(sys.argv) > 4 else 2
if variant not in ('with', 'without'):
    sys.exit("the variant is 'with' or 'without', not %r" % variant)
if os.path.dirname(d) != PROJECTS:
    sys.exit('the project directory lies in %s, and %s does not' % (PROJECTS, d))
os.makedirs(os.path.join(d, 'model'), exist_ok=True)
records = 'RELATION requestedBy[Request*ACTOR] [UNI] RECORDS I[Request]\n' if variant == 'with' else ''
pop = ', '.join('("r%d", %d)' % (i, i) for i in range(1, n + 1))
flags = ''.join(f'''RELATION done{k}[Request*Request] [PROP]
RULE step{k} : I[Request] |- done{k}
VIOLATION (TXT "Request ", SRC I, TXT " awaits step {k}.")
ROLE Approver MAINTAINS step{k}
''' for k in range(1, rules + 1))
fields = '\n'.join(f'  , "Done{k}" : done{k} cRUd' for k in range(1, rules + 1))
with open(os.path.join(d, 'model', 'main.adl'), 'w') as f:
    f.write(f'''CONTEXT Scale IN ENGLISH
REPRESENT Amount TYPE INTEGER
RELATION amount[Request*Amount] [UNI]
{records}
RULE hasAmount : I[Request] |- amount;amount~
VIOLATION (TXT "Request ", SRC I, TXT " has no amount yet.")
ROLE Employee MAINTAINS hasAmount
{flags}
POPULATION amount CONTAINS [ {pop} ]
ENDCONTEXT

INTERFACE NewRequest ON Scale FOR Employee : "_SESSION";V[SESSION*Request] CRud BOX <TABLE>
  [ "Request" : I      cRud
  , "Amount"  : amount cRUd
  ]
INTERFACE Approve ON Scale FOR Approver : "_SESSION";V[SESSION*Request] cRud BOX <TABLE>
  [ "Request" : I cRud
{fields}
  ]
''')
with open(os.path.join(d, 'regression.vars'), 'w') as f:
    f.write('AMPERSAND_DOOR=proxy\n')
