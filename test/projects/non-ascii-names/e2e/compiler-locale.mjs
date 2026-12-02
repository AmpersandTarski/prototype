// Regression for Ampersand#1747: the compiler in the framework image writes a message with a
// non-ASCII character and finishes, because the image sets a UTF-8 locale (LANG=C.UTF-8).
//
// The runner already compiled main.adl in the stack; this spec checks the locale of the image, runs
// `ampersand check` on a script with the rule name "Eén regel" so that its exit code is seen, and
// reads the rule name back from the generated rules.json.
//
// Run by test/run-regression.sh (picked up as e2e/*.mjs). Env in:
//   PROTOTYPE_CONTAINER prototype (web) container name (e.g. reg-non-ascii-names-prototype)
// Exit 0 = all assertions pass, 1 = failure.

import { spawnSync } from 'node:child_process';

const PROTO = process.env.PROTOTYPE_CONTAINER || 'reg-non-ascii-names-prototype';
// docker is found in fixed directories only, and no locale of this machine reaches the container.
const ENV = { PATH: '/usr/local/bin:/opt/homebrew/bin:/usr/bin:/bin' };

let failed = false;
const pass = (m) => console.log(`  PASS  ${m}`);
const fail = (m) => { console.log(`  FAIL  ${m}`); failed = true; };

// Run a shell command in the prototype container, with the given text on its standard input.
function inContainer(command, input = '') {
  return spawnSync('docker', ['exec', '-i', PROTO, 'sh', '-c', command], { encoding: 'utf8', env: ENV, input });
}

const lang = inContainer('printf %s "$LANG"').stdout;
lang === 'C.UTF-8' ? pass(`the image sets LANG=${lang}`) : fail(`the image sets LANG=C.UTF-8 (got: "${lang}")`);

const script = 'CONTEXT Repro IN DUTCH\nRELATION r[A*B]\nRULE "Eén regel" : r |- r\nENDCONTEXT\n';
const check = inContainer('cat > /tmp/accent.adl && ampersand check /tmp/accent.adl', script);
const output = `${check.stdout}${check.stderr}`;
check.status === 0
  ? pass('ampersand check finishes with exit code 0 on a warning with é')
  : fail(`ampersand check finishes with exit code 0 on a warning with é (got: ${check.status}; ${output.trim().split('\n').at(-1)})`);
output.includes('hPutChar')
  ? fail('the compiler reports no hPutChar error')
  : pass('the compiler reports no hPutChar error');

// The compiler turns the doublequoted name "Eén regel" into the name Eénregel; the é stays.
const rules = inContainer('cat /var/www/backend/generics/rules.json').stdout;
/"name"\s*:\s*"Eénregel"/.test(rules)
  ? pass('the generated rules.json holds the rule Eénregel, with its é')
  : fail('the generated rules.json holds the rule Eénregel, with its é');

process.exit(failed ? 1 : 0);
