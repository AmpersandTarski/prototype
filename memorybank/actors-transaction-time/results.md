# What actors cost in a transaction

A script with actors (Ampersand#1802, prototype#590) gets rules that the ExecEngine and the rule engine evaluate in every transaction.
This note answers what that costs, compared with the same script without actors, and how the cost grows.
The measurements are of 10 December 2026, on a MacBook with an M-series processor, with the regression stack of this repository
(`test/runtime-stack.compose.yaml`, MariaDB 12.3), compiler v6.7.0 and the framework of v3.3.0.

## The script

`gen-scale.py <requests> <with|without> <dir> [rules]` writes a script of purchase requests.
A request has an amount and a number of approval steps (two unless the fourth argument says otherwise),
and every step is a process rule `I[Request] |- doneN` that the role Approver maintains; the role Employee maintains that a request has an amount.
The initial population holds the given number of requests, each with an amount and with no step done, so every request violates every step.
The variant `with` records who made a request (`RECORDS`), which makes the compiler add the concepts and rules of actors;
the variant `without` is the same script without that line.

`measure-scale.sh <requests> <with|without> [rules]` installs the script on a stack of its own and times,
as the median of five, a new request (`POST`), setting its amount and approving a request (each a `PATCH`),
and the median of fifteen reads of the notifications by an approver.
`time-conjuncts.py` times every conjunct query on the database of that stack, and `grow.sh` adds requests one transaction at a time.

## Results

| requests | steps | open violations | variant | new request | amount | approval | notifications | installation |
| ---: | ---: | ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 500 | 2 | 1,005 | without | 0.03 s | 0.016 s | 0.025 s | 13 ms | 2.1 s |
| 500 | 2 | 1,005 | with | 0.105 s | 0.048 s | 0.067 s | 28 ms | 9.6 s |
| 2,000 | 2 | 4,005 | without | 0.04 s | 0.022 s | 0.045 s | 24 ms | 5.3 s |
| 2,000 | 2 | 4,005 | with | 0.27 s | 0.107 s | 0.19 s | 70 ms | 19.1 s |
| 100 | 30 | 3,145 | without | 0.06 s | 0.016 s | 0.042 s | 33 ms | 2.2 s |
| 100 | 30 | 3,145 | with | 0.48 s | 0.165 s | 0.22 s | 92 ms | 13.0 s |

The number of open violations is the number of signals that the approver reads after the five new requests and the five approvals.

## Findings

1. A transaction with actors takes three to eight times as long as the same transaction without.
   The time grows with the number of open violations of process rules: from 1,005 to 4,005 open violations a new request goes from 0.105 s to 0.27 s.
   A system that grows one request at a time shows the same line: 47 ms at one request and 115 ms at 400.
2. The number of process rules counts as well.
   With 3,145 open violations over 30 steps a new request takes 0.48 s, and with 4,005 over two steps 0.27 s; a new request violates every step, so it makes 30 atoms where the other makes two.
3. Installing takes 3 to 8 ms for every violation of a process rule in the initial population,
   because the ExecEngine makes the violation atoms one at a time.
   An initial population with tens of thousands of such violations takes minutes to install, and meets the time limit of the installer.
   A set-based creation of the atoms, as the framework has for `ENFORCE` since v3.1.0, is the remedy.
4. Reading the notifications takes two to three times as long with actors,
   because the rules of the session are evaluated for the session that asks (OK-42).
5. Before OK-43 the same measurement gave 2.6 s for a new request at 500 requests.
   MariaDB planned the queries for the empty tables it had opened before the installation filled them;
   the conjunct queries together took 1,142 ms, and 52 ms after `ANALYZE TABLE`.
   The installer now ends with `ANALYZE TABLE` (OK-43); prototype#591 holds what remains for an import.
6. The compiler stores the violations of every rule in a table of their own (`VIOLATION` is `MULTITABLE`).
   With one wide table a script of 30 process rules did not compile, because the row passed 65535 bytes.
   The two layouts give the same transaction times with two rules; the notifications are slower with a table per rule
   (28 ms against 19 ms at 500 requests, 70 ms against 40 ms at 2,000), and the installation is faster (19 s against 29 s at 2,000).
7. The invariant that keeps a violation with an eligible actor took half the time of a transaction in its first form.
   Reading the complement of the eligible actors through `liesWith` halved it: 179 ms became 91 ms at 4,000 violations.

8. With 30 steps no conjunct dominates. The script has 578 conjuncts, and their violation queries take 118 ms together
   on the stack with 3,145 open violations; the slowest takes 3 ms, and the rules of actors take 0.4 to 0.6 ms each.
   A new request there takes 0.48 s, so most of its time is spent outside one evaluation of the conjuncts:
   the ExecEngine makes thirty atoms and evaluates the affected conjuncts again after each of its runs.

## What is not measured

- More than one user at a time.
- A population of more than 4,005 open violations.
- How the 0.48 s of a new request with 30 steps divides over the runs of the ExecEngine.
- The cost of `TO` terms and of `draws`; the script has neither.
