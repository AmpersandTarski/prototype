#!/usr/bin/env python3
"""gen-scale.py <requests> <plain|halfsignal> <project dir> [steps]

Writes a regression project in the language of Ampersand 7.x with <requests> requests in the initial population
and <steps> approval steps (default 2) that each of them violates. Every script has actors, because it records
who made a request (RECORDS). In the variant 'plain' the role Approver maintains every step. In the variant
'halfsignal' the role Approver maintains the odd steps, and the even steps have no role but a statement
`SIGNAL stepK TO SRC;owner`, so that their violations lie with the owner of the request; the requests with an
even number have the owner bob (the actor of the visitor bob behind the door), the others the owner basket.
The role Visitor maintains nothing; it gives a third visitor an actor. The project directory lies in
test/projects of this repository; any other place is refused."""
import hashlib
import os
import sys

PROJECTS = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'test', 'projects'))
n, variant, d = int(sys.argv[1]), sys.argv[2], os.path.realpath(sys.argv[3])
steps = int(sys.argv[4]) if len(sys.argv) > 4 else 2
if variant not in ('plain', 'halfsignal'):
    sys.exit("the variant is 'plain' or 'halfsignal', not %r" % variant)
if os.path.dirname(d) != PROJECTS:
    sys.exit('the project directory lies in %s, and %s does not' % (PROJECTS, d))
half = variant == 'halfsignal'
bob = hashlib.sha256(b'bob').hexdigest()[:32]  # Door::actorId('bob')
os.makedirs(os.path.join(d, 'model'), exist_ok=True)


def step(k):
    head = f'RELATION done{k}[Request*Request] [PROP]\nRULE step{k} : I[Request] |- done{k}\nMESSAGE "A request awaits step {k}."\n'
    if half and k % 2 == 0:
        return head + f'SIGNAL step{k} TO SRC;owner\n'
    return head + f'ROLE Approver MAINTAINS step{k}\n'


owner = 'RELATION owner[Request*Actor] [UNI]\n' if half else ''
pop = ', '.join('("r%d", %d)' % (i, i) for i in range(1, n + 1))
owners = ''
if half:
    owners = 'POPULATION owner CONTAINS [ ' + ', '.join(
        '("r%d", "%s")' % (i, bob if i % 2 == 0 else 'basket') for i in range(1, n + 1)) + ' ]\n'
fields = '\n'.join(f'  , "Done{k}" : done{k} cRUd' for k in range(1, steps + 1))
owner_field = '\n  , "Owner"   : owner  cRUd' if half else ''
with open(os.path.join(d, 'model', 'main.adl'), 'w') as f:
    f.write(f'''CONTEXT Scale IN ENGLISH
REPRESENT Amount TYPE INTEGER
RELATION amount[Request*Amount] [UNI]
RELATION requestedBy[Request*Actor] [UNI] RECORDS I[Request]
{owner}
RULE hasAmount : I[Request] |- amount;amount~
MESSAGE "A request has no amount yet."
ROLE Employee MAINTAINS hasAmount
{''.join(step(k) for k in range(1, steps + 1))}
POPULATION amount CONTAINS [ {pop} ]
{owners}ENDCONTEXT

INTERFACE Me ON Scale FOR Anonymous, Employee, Approver, Visitor : "_SESSION";sessionActor cRud BOX <TABLE>
  [ "Actor" : I cRud
  ]
INTERFACE NewRequest ON Scale FOR Employee : "_SESSION";V[SESSION*Request] CRud BOX <TABLE>
  [ "Request" : I      cRud
  , "Amount"  : amount cRUd{owner_field}
  ]
INTERFACE Approve ON Scale FOR Approver : "_SESSION";V[SESSION*Request] cRud BOX <TABLE>
  [ "Request" : I cRud
{fields}
  ]
''')
with open(os.path.join(d, 'regression.vars'), 'w') as f:
    f.write('AMPERSAND_DOOR=proxy\n')
