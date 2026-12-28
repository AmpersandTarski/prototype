/**
 * Regression test for a request that reads while another transaction adds an atom (prototype#621).
 *
 * Memo is a specialisation of Doc with a table of its own. Every request restores the classification
 * `Memo ISA Doc` when it sets up its session: it stores the memos that the table of Doc lacks in that
 * table. A second database connection plays the request that writes: it adds a memo, as
 * MysqlDB::addAtom does, and keeps its transaction open. The spec requires:
 *   1. a GET in a session that exists and a GET in a new session both answer 200 while that
 *      transaction is open, well within the time the writer holds it;
 *   2. the restoration still works: a memo that another application committed in the table of Memo
 *      alone is a doc at the next request.
 *
 * Run via `test/run-regression.sh reader-during-write`.
 */
import { execFileSync, spawn } from 'node:child_process';
import { baseUrl, container, dockerClient, oneLine } from '../../../spec-support/browser-spec.mjs';

const docker = dockerClient();
const dbContainer = container.replace(/-prototype$/, '-db');

const HOLD_SECONDS = 40; // how long the writer keeps its transaction open
const LIMIT_MS = 15000; // a reader answers within this time; a reader that waits takes HOLD_SECONDS

let failures = 0;
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// A detail comes from the server, so it is printed on one line without control characters.
function check(label, ok, detail = '') {
  if (ok) {
    console.log('✓ %s', label);
  } else {
    console.log('✗ %s: %s', label, oneLine(detail));
    failures += 1;
  }
}

const MARIADB = ['exec', dbContainer, 'mariadb', '-uampersand', '-pampersand', '-N', '-B'];
const ANSI = "SET sql_mode='ANSI,TRADITIONAL'; ";

function sql(database, query) {
  return execFileSync(docker, [...MARIADB, database, '-e', ANSI + query], { encoding: 'utf8' }).trim();
}

// The statements that wait for a lock at this moment, to name the cause when a reader is late
function waitingStatements(database) {
  return sql(database, "SELECT trx_query FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'");
}

async function timedGet(path, cookie) {
  const start = Date.now();
  const res = await fetch(`${baseUrl}/api/v1/${path}`, { headers: cookie ? { Cookie: cookie } : {} });
  const text = await res.text();
  const setCookie = (res.headers.getSetCookie?.() ?? []).map((c) => c.split(';')[0]).join('; ');
  return { status: res.status, ms: Date.now() - start, text, cookie: setCookie };
}

// A GET while the writer holds its transaction; a late answer names the statement that waited
async function readDuringWrite(label, database, cookie) {
  const pending = timedGet('resource/SESSION/1/Docs', cookie);
  let waiting = '';
  const sampler = sleep(LIMIT_MS / 2).then(() => {
    waiting = waitingStatements(database);
  });
  const answer = await pending;
  await sampler;
  check(
    `${label} answers 200 while a transaction that adds a memo is open (${answer.ms} ms)`,
    answer.status === 200 && answer.ms < LIMIT_MS,
    `HTTP ${answer.status} after ${answer.ms} ms; waiting for a lock: ${waiting || 'no statement'}; ${answer.text.slice(0, 300)}`
  );
}

let writer = null;
try {
  const database = execFileSync(
    docker,
    [...MARIADB, '-e', "SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME = 'memo' LIMIT 1"],
    { encoding: 'utf8' }
  ).trim();
  if (database === '') throw new Error(`no table "memo" in ${dbContainer}`);

  // A session that exists before the writer starts
  const first = await timedGet('resource/SESSION/1/Docs');
  check('a GET of the docs answers 200 before any transaction is open', first.status === 200, `HTTP ${first.status} ${first.text.slice(0, 300)}`);
  const cookie = first.cookie;
  if (cookie === '') throw new Error('the first request set no session cookie');

  // The writer: a new memo in the table of Memo and in the table of Doc, not committed
  writer = spawn(docker, [
    ...MARIADB, database, '-e',
    `${ANSI}START TRANSACTION; INSERT INTO "memo" ("Memo") VALUES ('held'); INSERT INTO "doc" ("Doc") VALUES ('held');`
      + ` SELECT SLEEP(${HOLD_SECONDS}); ROLLBACK;`,
  ], { stdio: 'ignore' });
  const deadline = Date.now() + 15000;
  while (sql(database, 'SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_rows_modified > 0') === '0') {
    if (Date.now() > deadline) throw new Error('the writing transaction did not start');
    await sleep(200);
  }

  // Both readers at once, so that each of them meets the open transaction
  await Promise.all([
    readDuringWrite('a GET in a session that exists', database, cookie),
    readDuringWrite('a GET in a new session', database, ''),
  ]);

  const open = sql(database, 'SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_rows_modified > 0');
  check('the writing transaction was still open when both readers had their answer', open !== '0', `open transactions: ${open}`);

  // End the writer; its transaction rolls back
  const thread = sql(database, 'SELECT trx_mysql_thread_id FROM information_schema.INNODB_TRX WHERE trx_rows_modified > 0 LIMIT 1');
  if (thread !== '') sql(database, `KILL ${Number(thread)}`);

  // Another application commits a memo in the table of Memo alone; the next request makes it a doc
  sql(database, `INSERT INTO "memo" ("Memo") VALUES ('foreign')`);
  const after = await timedGet('resource/SESSION/1/Docs', cookie);
  const inDoc = sql(database, `SELECT COUNT(*) FROM "doc" WHERE "Doc" = 'foreign'`);
  check('a memo that another application committed is a doc at the next request', after.status === 200 && inDoc === '1', `HTTP ${after.status}; rows in the table of Doc: ${inDoc}`);
  check('and the interface lists it', after.text.includes('foreign'), after.text.slice(0, 300));
} catch (e) {
  console.error('✗ %s', oneLine(e?.stack ?? e));
  failures += 1;
} finally {
  writer?.kill();
}

console.log(failures === 0 ? 'reader-during-write: all checks passed' : `reader-during-write: ${failures} check(s) failed`);
process.exit(failures === 0 ? 0 : 1);
