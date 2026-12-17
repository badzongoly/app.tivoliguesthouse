// Tivoli read-only MCP server. Run with Node.js 22+ over stdio only.
import { open, realpath } from 'node:fs/promises';
import { isAbsolute } from 'node:path';
import { once } from 'node:events';

const tool = {
  name: 'daily_summary',
  description: 'Read Tivoli Daily Overview for a date in Accra, default today. Payments are recorded GHS receipts including posted corrections. Departure charges use saved snapshots with partial historical coverage. Never add these figures or infer profit. Historical occupancy is end of day. Null means unavailable.',
  annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true },
  inputSchema: {
    type: 'object', additionalProperties: false,
    properties: { date: { type: 'string', format: 'date', description: 'YYYY-MM-DD, no later than today in Accra' } }
  }
};
const object = value => value !== null && typeof value === 'object' && !Array.isArray(value);
const count = value => Number.isSafeInteger(value) && value >= 0;
const money = value => typeof value === 'string' && /^-?(?:0|[1-9]\d{0,29})\.\d{2}$/.test(value);
const nullable = check => value => value === null || check(value);
// Accra has been UTC for the entire supported reporting period.
const today = () => new Date().toISOString().slice(0, 10);
function date(value) {
  return typeof value === 'string' && /^\d{4}-\d\d-\d\d$/.test(value)
    && value >= '2000-01-01' && value <= today()
    && Number.isFinite(Date.parse(value)) && new Date(value).toISOString().startsWith(value);
}

// Reject drift, free text and all new fields until explicitly reviewed for disclosure.
const fields = {
  date, timezone: v => v === 'Africa/Accra', currency: v => v === 'GHS',
  occupancy_basis: v => v === 'current' || v === 'end_of_day',
  occupied_rooms: nullable(count), total_rooms: nullable(count),
  payments_recorded: money, receipt_count: count, receipt_scope: v => v === 'all' || v === 'guest_only',
  room_charges_at_departure: nullable(money), departure_snapshots: nullable(count),
  arrivals: count, departures: count, room_conflicts: count,
  momo_differences: nullable(count), review_items: count
};
function validSummary(data, requested) {
  return object(data) && Object.keys(data).length === Object.keys(fields).length
    && Object.entries(fields).every(([name, check]) => Object.hasOwn(data, name) && check(data[name]))
    && data.date === requested && data.review_items === data.room_conflicts + (data.momo_differences ?? 0)
    && (data.room_charges_at_departure === null) === (data.departure_snapshots === null)
    && (data.occupancy_basis === 'end_of_day' ? data.total_rooms === null && count(data.occupied_rooms)
      : data.total_rooms === null ? data.occupied_rooms === null
        : count(data.occupied_rooms) && data.occupied_rooms <= data.total_rooms);
}

async function readKey() {
  const path = process.env.TIVOLI_API_KEY_FILE;
  if (!path || !isAbsolute(path)) throw new Error();
  const file = await realpath(path);
  if (/(?:^|[\\/])(?:htdocs|public_html|wwwroot|public|\.git)[\\/]/i.test(file)) throw new Error();
  const handle = await open(file, 'r');
  try {
    const stat = await handle.stat();
    if (!stat.isFile() || stat.size > 70 || (process.platform !== 'win32' && (stat.mode & 0o077))) throw new Error();
    const key = await handle.readFile('utf8');
    if (!/^tiv_[0-9a-f]{64}(?:\r?\n)?$/.test(key)) throw new Error();
    return key.trimEnd();
  } finally {
    await handle.close();
  }
}

async function dailySummary(requested) {
  const url = new URL(process.env.TIVOLI_API_URL);
  const local = process.env.TIVOLI_API_ALLOW_LOCAL_HTTP === '1'
    && url.protocol === 'http:' && url.hostname === '127.0.0.1';
  if ((!local && url.protocol !== 'https:') || process.env.NODE_TLS_REJECT_UNAUTHORIZED === '0'
      || url.username || url.password || url.search || url.hash
      || !/\/api\/v1\/daily-summary(?:\.php)?$/.test(url.pathname)) throw new Error();
  if (requested) url.searchParams.set('date', requested);
  const expected = requested ?? today();
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 45000);
  try {
    const response = await fetch(url, {
      method: 'GET', redirect: 'error', signal: controller.signal, credentials: 'omit', cache: 'no-store',
      headers: { Accept: 'application/json', Authorization: 'Bearer ' + await readKey() }
    });
    if (response.status !== 200 || !/^application\/json(?:\s*;|$)/i.test(response.headers.get('content-type'))) {
      throw new Error();
    }
    const chunks = [];
    let size = 0;
    for await (const chunk of response.body) {
      size += chunk.length;
      if (size > 8192) throw new Error();
      chunks.push(chunk);
    }
    const data = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(Buffer.concat(chunks)));
    if (!validSummary(data, expected)) throw new Error();
    return { content: [{ type: 'text', text: JSON.stringify(data) }], structuredContent: data };
  } finally {
    clearTimeout(timeout);
    controller.abort();
  }
}

const capabilities = { tools: {} };
const serverInfo = { name: 'tivoli', version: '1.0.0' };
const legacy = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
const modern = '2026-07-28';
const error = (code, message, data) => ({ error: { code, message, data } });
let initialized = false;
let ready = false;
async function request(method, params) {
  const invalid = error(-32602, 'Invalid parameters');
  if (!object(params)) return invalid;
  if (method === 'initialize') {
    if (initialized || typeof params.protocolVersion !== 'string') return invalid;
    initialized = true;
    const protocolVersion = legacy.includes(params.protocolVersion) ? params.protocolVersion : legacy[0];
    return { result: { protocolVersion, capabilities, serverInfo } };
  }
  const version = params._meta?.['io.modelcontextprotocol/protocolVersion'];
  const current = version === modern;
  if (version !== undefined && !current) {
    return error(-32022, 'Unsupported protocol version', { supported: [modern, ...legacy], requested: version });
  }
  if (current && !object(params._meta['io.modelcontextprotocol/clientCapabilities'])) return invalid;
  if (!current && !ready && method !== 'ping') return invalid;
  const ok = result => ({ result: current ? { resultType: 'complete', ...result } : result });
  if (method === 'server/discover' && current) {
    return ok({ supportedVersions: [modern], capabilities, _meta: { 'io.modelcontextprotocol/serverInfo': serverInfo } });
  }
  if (method === 'ping') return ok({});
  if (method === 'tools/list') return ok({ tools: [tool] });
  if (method !== 'tools/call') return error(-32601, 'Method not found');
  const args = params.arguments === undefined ? {} : params.arguments;
  if (params.name !== tool.name || !object(args) || Object.keys(args).some(k => k !== 'date')
      || (Object.hasOwn(args, 'date') && !date(args.date))) return invalid;
  try {
    return ok(await dailySummary(args.date));
  } catch {
    // Even upstream errors and configuration failures must not reveal credentials or response bodies.
    return ok({ isError: true, content: [{ type: 'text', text: 'Tivoli Daily Summary unavailable. Check access and configuration.' }] });
  }
}

async function dispatch(line) {
  let msg;
  try { msg = JSON.parse(line); } catch { return { id: null, ...error(-32700, 'Parse error') }; }
  if (!object(msg) || msg.jsonrpc !== '2.0' || typeof msg.method !== 'string'
      || ('id' in msg && typeof msg.id !== 'string' && !Number.isSafeInteger(msg.id))) {
    return { id: null, ...error(-32600, 'Invalid request') };
  }
  if (!('id' in msg)) {
    if (initialized && msg.method === 'notifications/initialized') ready = true;
    return;
  }
  return { id: msg.id, ...await request(msg.method, msg.params === undefined ? {} : msg.params) };
}

// Process one bounded line at a time. No HTTP listener, shell or general-purpose request tool.
let pending = '';
for await (const chunk of process.stdin.setEncoding('utf8')) {
  const lines = (pending + chunk).split('\n');
  pending = lines.pop();
  if (pending.length > 65536) process.exit(1);
  for (const line of lines) {
    if (line.length > 65536) process.exit(1);
    const reply = await dispatch(line);
    if (reply && !process.stdout.write(JSON.stringify({ jsonrpc: '2.0', ...reply }) + '\n')) {
      await once(process.stdout, 'drain');
    }
  }
}
