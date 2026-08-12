import http from 'node:http';
import { pathToFileURL } from 'node:url';
import temml from 'temml';

export const VERSION = '0.13.4';
export const MAX_BODY_BYTES = 256 * 1024;
export const MAX_EXPRESSIONS = 64;
export const MAX_TEX_LENGTH = 4096;

const jsonHeaders = {
  'content-type': 'application/json; charset=utf-8',
  'cache-control': 'no-store',
  'x-content-type-options': 'nosniff',
};

function writeJson(response, status, value) {
  const body = JSON.stringify(value);
  response.writeHead(status, {
    ...jsonHeaders,
    'content-length': Buffer.byteLength(body),
  });
  response.end(body);
}

function readJsonBody(request) {
  return new Promise((resolve, reject) => {
    const contentLength = Number(request.headers['content-length'] ?? 0);
    if (Number.isFinite(contentLength) && contentLength > MAX_BODY_BYTES) {
      const error = new Error('body_too_large');
      error.code = 'body_too_large';
      reject(error);
      request.resume();
      return;
    }

    let size = 0;
    let tooLarge = false;
    const chunks = [];

    request.on('data', (chunk) => {
      if (tooLarge) return;
      size += chunk.length;
      if (size > MAX_BODY_BYTES) {
        tooLarge = true;
        chunks.length = 0;
        const error = new Error('body_too_large');
        error.code = 'body_too_large';
        reject(error);
        return;
      }
      chunks.push(chunk);
    });

    request.on('end', () => {
      if (tooLarge) return;
      try {
        resolve(JSON.parse(Buffer.concat(chunks).toString('utf8')));
      } catch {
        const error = new Error('invalid_json');
        error.code = 'invalid_json';
        reject(error);
      }
    });

    request.on('error', reject);
  });
}

export function renderExpression(tex, display) {
  return temml.renderToString(tex, {
    displayMode: display,
    throwOnError: true,
    trust: false,
    maxExpand: 1000,
    maxSize: [20, 500],
    xml: true,
  });
}

function validateBatch(body) {
  if (body === null || typeof body !== 'object' || !Array.isArray(body.expressions)) {
    return 'invalid_request';
  }
  if (body.expressions.length === 0 || body.expressions.length > MAX_EXPRESSIONS) {
    return 'invalid_expression_count';
  }
  for (const expression of body.expressions) {
    if (
      expression === null ||
      typeof expression !== 'object' ||
      typeof expression.tex !== 'string' ||
      expression.tex.length === 0 ||
      expression.tex.length > MAX_TEX_LENGTH ||
      typeof expression.display !== 'boolean'
    ) {
      return 'invalid_expression';
    }
  }
  return null;
}

export function createServer({ logger = console } = {}) {
  return http.createServer(async (request, response) => {
    const url = new URL(request.url ?? '/', 'http://localhost');

    if (url.pathname === '/healthz') {
      if (request.method !== 'GET') {
        writeJson(response, 405, { error: 'method_not_allowed' });
        return;
      }
      writeJson(response, 200, { status: 'ok', version: VERSION });
      return;
    }

    if (url.pathname !== '/v1/render') {
      writeJson(response, 404, { error: 'not_found' });
      return;
    }
    if (request.method !== 'POST') {
      writeJson(response, 405, { error: 'method_not_allowed' });
      return;
    }
    if (!(request.headers['content-type'] ?? '').toLowerCase().startsWith('application/json')) {
      writeJson(response, 400, { error: 'invalid_content_type' });
      return;
    }

    let body;
    try {
      body = await readJsonBody(request);
    } catch (error) {
      if (!response.headersSent) {
        writeJson(response, error?.code === 'body_too_large' ? 413 : 400, {
          error: error?.code === 'body_too_large' ? 'body_too_large' : 'invalid_json',
        });
      }
      return;
    }

    const validationError = validateBatch(body);
    if (validationError !== null) {
      writeJson(response, 400, { error: validationError });
      return;
    }

    let failureCount = 0;
    const results = body.expressions.map(({ tex, display }) => {
      try {
        return { ok: true, mathml: renderExpression(tex, display) };
      } catch {
        failureCount += 1;
        return { ok: false, error: 'parse_error' };
      }
    });

    if (failureCount > 0) {
      logger.warn?.(JSON.stringify({ event: 'render_batch_partial_failure', failureCount, total: results.length }));
    }
    writeJson(response, 200, { results });
  });
}

const isEntrypoint = process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href;
if (isEntrypoint) {
  const port = Number(process.env.PORT ?? 3000);
  const host = process.env.HOST ?? '0.0.0.0';
  const server = createServer();
  server.listen(port, host, () => {
    console.log(JSON.stringify({ event: 'renderer_started', host, port, temmlVersion: VERSION }));
  });
}
