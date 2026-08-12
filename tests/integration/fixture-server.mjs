import http from 'node:http';
import { readFile } from 'node:fs/promises';

const files = new Map([
  ['/feed.xml', new URL('./feed.xml', import.meta.url)],
  ['/stored.xml', new URL('./stored.xml', import.meta.url)],
  ['/outage.xml', new URL('./outage.xml', import.meta.url)],
]);

http.createServer(async (request, response) => {
  const file = files.get(request.url);
  if (!file) {
    response.writeHead(404).end('not found');
    return;
  }
  const body = await readFile(file);
  response.writeHead(200, {
    'content-type': 'application/rss+xml; charset=utf-8',
    'content-length': body.length,
  });
  response.end(body);
}).listen(8080, '0.0.0.0');
