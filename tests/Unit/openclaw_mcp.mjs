// Standalone test. A synthetic loopback listener is the only upstream.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { randomBytes } from 'node:crypto';
import { mkdtemp, writeFile, rm, rmdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const serverFile = fileURLToPath(new URL('../../scripts/openclaw/server.mjs', import.meta.url));
const dir = await mkdtemp(join(tmpdir(), 'tivoli-mcp-'));
const keyFile = join(dir, 'key');
const key = 'tiv_' + randomBytes(32).toString('hex');
const example = {
  date: '2024-02-29', timezone: 'Africa/Accra', currency: 'GHS', occupancy_basis: 'end_of_day',
  occupied_rooms: 2, total_rooms: null, payments_recorded: '900719925474099.03',
  receipt_count: 7, receipt_scope: 'all', room_charges_at_departure: '-123.45',
  departure_snapshots: 2, arrivals: 2, departures: 3, room_conflicts: 1,
  momo_differences: 2, review_items: 3
};
const endpoint = '/tivoli/api/v1/daily-summary';
const requests = [];
let response = example;
let status = 200;
let mime = 'application/json; charset=utf-8';
const mock = createServer((req, res) => {
  requests.push([req.method, req.url, req.headers.authorization === 'Bearer ' + key]);
  res.writeHead(status, { 'Content-Type': mime, 'Location': '/never-follow' });
  res.end(JSON.stringify(response));
});
mock.listen(0, '127.0.0.1');
await once(mock, 'listening');
const url = 'http://127.0.0.1:' + mock.address().port + endpoint;

async function send(messages, overrides = {}) {
  const child = spawn(process.execPath, [serverFile], {
    windowsHide: true, timeout: 8000, env: {
      SystemRoot: process.env.SystemRoot, TIVOLI_API_URL: url, TIVOLI_API_KEY_FILE: keyFile,
      TIVOLI_API_ALLOW_LOCAL_HTTP: '1', ...overrides
    }
  });
  const result = once(child, 'close');
  let output = '', errors = '';
  child.stdout.on('data', chunk => { output += chunk; });
  child.stderr.on('data', chunk => { errors += chunk; });
  child.stdin.end(messages.map(m => typeof m === 'string' ? m : JSON.stringify(m)).join('\n') + '\n');
  const [code] = await result;
  assert.equal(code, 0, 'connector must finish cleanly');
  assert.equal(errors.length, 0, 'unexpected stderr');
  assert.ok(!output.includes(key) && !output.includes('private-data') && !output.includes(dir));
  return output.trim().split('\n').map(line => JSON.parse(line));
}

const rpc = (id, method, params = {}) => ({ jsonrpc: '2.0', id, method, params });
const init = rpc(1, 'initialize', {
  protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'test', version: '1' }
});
const ready = { jsonrpc: '2.0', method: 'notifications/initialized' };
const call = (args, id = 2) => rpc(id, 'tools/call', { name: 'daily_summary', arguments: args });
const normal = call({ date: example.date });
const invoke = async overrides => (await send([init, ready, normal], overrides))[1].result;
const denied = async overrides => {
  const result = await invoke(overrides);
  assert.equal(result.isError, true);
  assert.ok(!result.structuredContent);
};

try {
  await writeFile(keyFile, key + '\r\n', { mode: 0o600 });
  const [greeting, pong, listing, answer] = await send([init, ready, rpc(3, 'ping'), rpc(4, 'tools/list'), normal]);
  assert.equal(greeting.result.protocolVersion, init.params.protocolVersion);
  assert.deepEqual(pong.result, {});
  assert.deepEqual(listing.result.tools.map(t => t.name), ['daily_summary']);
  assert.equal(listing.result.tools[0].annotations.readOnlyHint, true);
  assert.deepEqual(answer.result.structuredContent, example);
  assert.deepEqual(JSON.parse(answer.result.content[0].text), example);
  assert.deepEqual(requests, [['GET', endpoint + '?date=' + example.date, true]]);

  const _meta = { 'io.modelcontextprotocol/protocolVersion': '2026-07-28',
    'io.modelcontextprotocol/clientCapabilities': {} };
  response = { ...example, date: new Date().toISOString().slice(0, 10), occupancy_basis: 'current',
    total_rooms: 12, receipt_scope: 'guest_only', room_charges_at_departure: null,
    departure_snapshots: null, momo_differences: null, review_items: 1 };
  const [discovery, current] = await send([
    rpc(1, 'server/discover', { _meta }), rpc(2, 'tools/call', { _meta, name: 'daily_summary' })
  ], { TIVOLI_API_URL: url + '.php' });
  assert.equal(discovery.result.resultType, 'complete');
  assert.deepEqual(current.result.structuredContent, response);
  assert.deepEqual(requests.at(-1), ['GET', endpoint + '.php', true]);

  const invalid = await send([normal, init, ready, '{', rpc(3, 'tools/call', { name: 'modify' }),
    rpc(4, 'resources/read'), call({ date: '2026-02-29' }, 5), call({ date: '2999-12-01' }, 6),
    call({ url: 'https://example.invalid' }, 7), call({ date: ['2024-02-29'] }, 8), call(null, 9)]);
  assert.equal(invalid.length, 10);
  assert.equal(invalid.filter(m => m.error || m.result?.isError).length, 9);
  for (const overrides of [
    { TIVOLI_API_ALLOW_LOCAL_HTTP: '' }, { TIVOLI_API_URL: url + '?a=private-data' },
    { TIVOLI_API_URL: url + '/other' }, { TIVOLI_API_URL: url.replace('127.0.0.1', 'localhost') },
    { TIVOLI_API_URL: url.replace('127.0.0.1', 'a:private-data@127.0.0.1') },
    { TIVOLI_API_KEY_FILE: '' }, { TIVOLI_API_KEY_FILE: 'relative-path' }
  ]) await denied(overrides);
  await writeFile(keyFile, 'invalid');
  await denied();
  await writeFile(keyFile, key);
  assert.equal(requests.length, 2, 'invalid configuration or request reached the server');

  for (const invalidData of [
    { guest: 'private-data' }, { date: '2024-03-01' }, { payments_recorded: 400 },
    { currency: 'EUR' }, { review_items: 42 }, { timezone: 'x'.repeat(50000) }
  ]) {
    response = { ...example, ...invalidData };
    await denied();
  }
  response = example;
  mime = 'text/html';
  await denied();
  mime = 'application/json';
  response = { diagnostics: 'private-data' };
  for (status of [302, 401, 403, 429, 503]) await denied();
  assert.ok(requests.every(([method, path, authorized]) =>
    method === 'GET' && path.startsWith(endpoint) && authorized));
  console.log('PASS OpenClaw stdio, discovery, exact daily figures, input and response validation, credentials, denied access and redirects');
} finally {
  mock.close();
  mock.closeAllConnections();
  await rm(keyFile, { force: true });
  await rmdir(dir);
}
