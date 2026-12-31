/**
 * Shared set-up of the browser specs in test/projects/<project>/e2e/: where the working copy
 * and the stack are, counting assertions, running commands, loading Puppeteer, and building
 * the Angular frontend of one project.
 *
 * The runner (test/run-regression.sh) sets PROTOTYPE_URL and PROTOTYPE_CONTAINER to its own
 * stack; without them a spec runs against the dev stack.
 */
import { execSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

export const testDir = resolve(dirname(fileURLToPath(import.meta.url)), '..');
export const repoRoot = resolve(testDir, '..');
export const baseUrl = process.env.PROTOTYPE_URL ?? 'http://localhost';
export const container = process.env.PROTOTYPE_CONTAINER ?? 'prototype';

let failures = 0;

/* A text from outside the spec, such as an answer of the API, on one line of the log, without control characters. */
export const oneLine = (s) => String(s).replaceAll(/[\u0000-\u001f\u007f]/g, ' ');

// A message may quote an answer of the API, so it goes to the log on one line.
export function assert(cond, msg) {
  if (cond) {
    console.log(`  ✅ ${oneLine(msg)}`);
  } else {
    console.error(`  ❌ ${oneLine(msg)}`);
    failures++;
  }
}

export function failureCount() {
  return failures;
}

export function run(cmd, opts = {}) {
  execSync(cmd, { stdio: 'inherit', cwd: repoRoot, ...opts });
}

// The docker client, taken from a directory that only root writes, so that a spec does not run
// whatever the PATH of its shell offers under that name.
export function dockerClient() {
  const client = ['/usr/bin/docker', '/usr/local/bin/docker'].find((path) => existsSync(path));
  if (!client) throw new Error('no docker client in /usr/bin or /usr/local/bin');
  return client;
}

// A fresh worktree has no test/node_modules yet (gitignored); install them on demand.
export async function loadPuppeteer() {
  const require = createRequire(import.meta.url);
  try {
    require.resolve('puppeteer');
  } catch {
    run('npm install --no-audit --no-fund', { cwd: testDir });
  }
  return (await import('puppeteer')).default;
}

/* Build the Angular frontend of a project into html/ (the regression runner only copies the
 * backend API there). Same recipe as generate.sh: compiler-generated sources, npm build,
 * copy the dist over html/. */
export function buildFrontend(project) {
  console.log('▶ Building the frontend (compiler sources + npm build) ...');
  run(
    `docker exec ${container} sh -c "ampersand proto --frontend-version Angular --no-backend ` +
      `/var/www/test/projects/${project}/model/main.adl ` +
      `--proto-dir /var/www/frontend/src/app/generated --crud-defaults cRud"`,
  );
  run('npm install --no-audit --no-fund', { cwd: resolve(repoRoot, 'frontend') });
  run('npm run build:dev', { cwd: resolve(repoRoot, 'frontend') });
  run('cp -r frontend/dist/prototype-frontend/. html/');
}

/* A call on the resource API of the prototype; the body goes as JSON, and the answer comes back as
 * its status, its JSON (null when it is not JSON) and its text. */
export async function callResource(method, path, body) {
  const resp = await fetch(`${baseUrl}/api/v1/resource/${path}`, {
    method,
    headers: { 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const text = await resp.text();
  let json = null;
  try {
    json = JSON.parse(text);
  } catch {
    json = null;
  }
  return { status: resp.status, json, text };
}

/* A browser with a session of its own: it keeps the cookie of its session and sends the given headers with every
 * request. The headers are read at each request, so a spec can change them between requests. An answer comes back
 * as its status, its JSON (null when it is not JSON) and its text. */
export function sessionClient(headers = {}) {
  let cookie = null;
  const client = {
    headers,
    async api(path, opts = {}) {
      const resp = await fetch(`${baseUrl}/api/v1/${path}`, {
        ...opts,
        headers: { 'Content-Type': 'application/json', ...(cookie ? { Cookie: cookie } : {}), ...client.headers },
      });
      const setCookie = resp.headers.get('set-cookie');
      if (setCookie) cookie = setCookie.split(';')[0];
      const text = await resp.text();
      let body = null;
      try {
        body = JSON.parse(text);
      } catch {
        body = null;
      }
      return { status: resp.status, body, text };
    },
  };
  return client;
}
