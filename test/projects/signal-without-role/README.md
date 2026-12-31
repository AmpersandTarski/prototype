# signal-without-role — regression vehicle

**Guards:** a rule that no role maintains, whose violations a statement `SIGNAL r TO <term>` places with actors (Ampersand 7.1.0): an installation that judges the invariants succeeds, a violation lies with the actor that the term gives and with no role, and a write after which a violation would lie with nobody is refused with the message of the invariant `PrototypeContext.actorForApproved`.

**Origin:** the statement `SIGNAL r TO <term>` for a rule without a role, in Ampersand 7.1.0.

**Run:** `test/run-regression.sh signal-without-role`. The script needs a compiler from v7.1.0 on, and the door (`AMPERSAND_DOOR=proxy` in `regression.vars`), so that a visitor has an actor.
The model follows the probe `Norole.adl` of the compiler: `approver[Request*Actor]` is univalent and not total, and the initial population gives r1 the approver `basket`.

**Green means:**

- `rules.json` has `approved` among the process rules, no role maintains it, and the compiler made the invariant `PrototypeContext.actorForApproved`.
- An installation without `ignoreInvariantRules` answers 200.
- The violation of r1 lies with the actor `basket` and with no role.
- A request that a visitor makes with himself as approver is committed, and its violation lies with him and with no role; the interface `MyApprovals` shows it to him.
- A request without an approver is refused with the message of `actorForApproved` only, and is not kept.

The spec also prints which signals of `approved` the approver gets, without judging them: the framework gives a session the signals of the rules that its active roles maintain (`AmpersandApp::setRulesToMaintain`), so a rule that no role maintains reaches no session.
