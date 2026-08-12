import assert from 'node:assert/strict';
import { after, before, describe, it } from 'node:test';
import { createServer, MAX_BODY_BYTES, renderExpression, VERSION } from './server.mjs';

const firstFormula = String.raw`P(m \text{ beats } m') =
\frac{1}{1 + e^{\xi_{m'} - \xi_m}}`;
const secondFormula = String.raw`\mathrm{rank}(m) =
1 +
\sum_{m' \in [M]}
\mathbf{1}\{\xi_{m'} > \xi_m\}`;

describe('Temml rendering', () => {
  it('renders both reference formulas as block MathML', () => {
    for (const formula of [firstFormula, secondFormula]) {
      const output = renderExpression(formula, true);
      assert.match(output, /^<math xmlns="http:\/\/www\.w3\.org\/1998\/Math\/MathML" display="block"/);
      assert.doesNotMatch(output, /<script|javascript:/i);
    }
  });

  it('rejects invalid and untrusted commands', () => {
    assert.throws(() => renderExpression(String.raw`\frac{`, true));
    assert.throws(() => renderExpression(String.raw`\includegraphics{https://example.invalid/x}`, false));
    assert.throws(() => renderExpression(String.raw`\href{javascript:alert(1)}{x}`, false));
    assert.throws(() => renderExpression(String.raw`\style{color:red}{x}`, false));
    assert.throws(() => renderExpression(String.raw`\def\loop{\loop}\loop`, false));
  });
});

describe('HTTP API', () => {
  let server;
  let baseUrl;
  const warnings = [];

  before(async () => {
    server = createServer({ logger: { warn: (message) => warnings.push(message) } });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const address = server.address();
    baseUrl = `http://127.0.0.1:${address.port}`;
  });

  after(async () => {
    await new Promise((resolve) => server.close(resolve));
  });

  it('reports health without exposing the service configuration', async () => {
    const response = await fetch(`${baseUrl}/healthz`);
    assert.equal(response.status, 200);
    assert.deepEqual(await response.json(), { status: 'ok', version: VERSION });
  });

  it('returns positional success and parse-error results', async () => {
    const response = await fetch(`${baseUrl}/v1/render`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ expressions: [
        { tex: firstFormula, display: true },
        { tex: String.raw`\frac{`, display: false },
      ] }),
    });
    assert.equal(response.status, 200);
    const body = await response.json();
    assert.equal(body.results.length, 2);
    assert.equal(body.results[0].ok, true);
    assert.equal(body.results[1].ok, false);
    assert.equal(body.results[1].error, 'parse_error');
    assert.equal(warnings.some((line) => line.includes(firstFormula)), false);
  });

  it('rejects malformed, oversized, and over-count requests', async () => {
    const malformed = await fetch(`${baseUrl}/v1/render`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: '{',
    });
    assert.equal(malformed.status, 400);

    const tooLong = await fetch(`${baseUrl}/v1/render`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ expressions: [{ tex: 'x'.repeat(4097), display: false }] }),
    });
    assert.equal(tooLong.status, 400);

    const tooMany = await fetch(`${baseUrl}/v1/render`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ expressions: Array.from({ length: 65 }, () => ({ tex: 'x', display: false })) }),
    });
    assert.equal(tooMany.status, 400);

    const bodyTooLarge = await fetch(`${baseUrl}/v1/render`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ padding: 'x'.repeat(MAX_BODY_BYTES) }),
    });
    assert.equal(bodyTooLarge.status, 413);
  });

  it('uses explicit method and route errors', async () => {
    assert.equal((await fetch(`${baseUrl}/v1/render`)).status, 405);
    assert.equal((await fetch(`${baseUrl}/missing`)).status, 404);
  });
});
