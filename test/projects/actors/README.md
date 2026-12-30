# actors — regression vehicle

**Guards:** actors and the places of violations (OK-41 and OK-42, Ampersand#1802, Ampersand 7.0.0): with the door on, a session of a visitor who presents a role of the script has the actor of that visitor, with the claims that the request brings; a violation of a process rule lies with the roles that maintain the rule or with the actors that `SIGNAL` gives, a user who takes it has it alone, and only the sessions of an actor it lies with, of an actor who draws from it, or of a role it lies with, get its signal.

**Origin:** prototype#590. Until then every session with a role that maintains a rule saw every violation of it.
prototype#600 (v3.3.3) added the check that concurrent requests of one client without a cookie, each of which starts a session, do not deadlock.
prototype#632 rewrote the project in the language of Ampersand 7.0.0 (`Actor`, `VIOL_<rule>`, `SIGNAL`).

**Run:** `test/run-regression.sh actors`. The script needs a compiler from v7.0.0 on.
`regression.vars` switches the door on.
The spec plays the proxy and the identity service itself, as the spec of `test/projects/door` does: it sends the headers of a proxy, and it signs the tokens it sends with a key it serves on port 9473 of the host.

**Green means:**

- A visitor without a role of the script has no actor; a visitor with one has the same actor in every session, an atom that does not hold the name; the name and the e-mail address come from the headers of the proxy or from the token, and a token wins over headers that say something else.
- A violation lies with the roles that maintain its rule, also a violation from the initial population, which has no causer.
  Every session in such a role sees it: the causer, a colleague with the same role, a role that only maintains the rule (`Auditor`) and a role that is `ISA` such a role (`Senior`).
  Every violation knows when it arose (`arose`).
- A user who takes a violation has it alone: it lies with that user, with no other actor and with no role, also when it lay with three actors.
  A user gives work to a colleague, cannot give it to someone who may not have the role, gives it back to the roles by removing himself, and can give it to one role through an interface on `liesWith[Violation*PrototypeContext.Role]`.
  A user who draws from another actor sees what lies with it, and the work stays where it lies.
- A violation that is resolved is gone with its atom; a relation with `RECORDS` holds who made the pair, and forgets it with the pair.
  A violation that is resolved and returns within one transaction is one violation again, with a new atom with the same `SRC` and `TGT`.
- The work of a user who loses the role leaves that user and lies with the roles.
- A user with two roles sees the work of the active role only, and an invariant over two recorded actors (`fourEyes`) holds.
- The term after `TO` places new work: with the checker of the region, else with the basket of the region that the script declares, else with the role; a second checker does not see the work of the first.
- With `notWithRequester`, a reviewer can make a request, because its review lies with the role, and cannot take that review.
- 48 concurrent requests of one client with a token and no cookie all succeed: none fails with MySQL error 1213 or 1205.
