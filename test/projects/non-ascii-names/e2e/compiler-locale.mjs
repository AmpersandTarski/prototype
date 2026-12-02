// Regression for Ampersand#1747: the compiler in the framework image writes a message with a
// non-ASCII character and finishes, because the image sets a UTF-8 locale (LANG=C.UTF-8).
//
// The runner compiles model/main.adl inside the stack, and reports FAIL when that compilation stops.
// Its rule "Eén regel" makes the compiler warn that a doublequoted rule name is deprecated, and that
// warning contains é; without the locale the compiler stopped there with "hPutChar: invalid argument".
// This spec reads the result of that compilation, which the runner writes into the working copy,
// and checks that the rule is there with its é.
//
// Run by test/run-regression.sh (picked up as e2e/*.mjs). Exit 0 = all assertions pass, 1 = failure.

import { readFileSync } from 'node:fs';

let failed = false;
const pass = (m) => console.log(`  PASS  ${m}`);
const fail = (m) => { console.log(`  FAIL  ${m}`); failed = true; };

const rulesFile = new URL('../../../../backend/generics/rules.json', import.meta.url);
const rules = JSON.parse(readFileSync(rulesFile, 'utf8'));
const names = [...rules.invariants, ...rules.signals].map((rule) => rule.name);

// The compiler turns the doublequoted name "Eén regel" into the name Eénregel; the é stays.
names.includes('Eénregel')
  ? pass('the compiled model holds the rule Eénregel, with its é')
  : fail(`the compiled model holds the rule Eénregel, with its é (got: ${names.filter((n) => !n.startsWith('PrototypeContext.')).join(', ')})`);

process.exit(failed ? 1 : 0);
