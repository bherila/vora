// The local target's object storage, in its own process: just enough of S3 for
// FileStorageService (presigned PUT, HEAD, GET, copy, delete, list). It keeps
// objects on disk and does not check signatures. It is not evidence about a
// real object store; --storage-delay-ms only adds a fixed wait to each request.
import { createHash } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import http from 'node:http';
import { join } from 'node:path';

const [root, delay] = [process.argv[2], Number(process.argv[3] ?? 0)];
await mkdir(root, { recursive: true });
const objects = new Map();
const counts = { put: 0, head: 0, get: 0, copy: 0, delete: 0, other: 0 };

const fileFor = (key) => join(root, createHash('sha256').update(key).digest('hex'));
const xml = (response, status, body) => response.writeHead(status, { 'Content-Type': 'application/xml' }).end(`<?xml version="1.0" encoding="UTF-8"?>${body}`);
const escape = (value) => value.replace(/[&<>]/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' })[character]);

async function store(key, body, type) {
  await writeFile(fileFor(key), body);
  const object = { size: body.length, etag: createHash('md5').update(body).digest('hex'), type, modified: new Date() };
  objects.set(key, object);
  return object;
}

const server = http.createServer(async (request, response) => {
  try {
    const url = new URL(request.url, 'http://storage');
    const key = decodeURIComponent(url.pathname.slice(1));
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    const body = Buffer.concat(chunks);
    if (delay > 0) await new Promise((resolve) => { setTimeout(resolve, delay); });

    if (request.method === 'PUT' && request.headers['x-amz-copy-source']) {
      counts.copy++;
      const source = decodeURIComponent(request.headers['x-amz-copy-source']).replace(/^\//, '');
      const found = objects.get(source);
      if (!found) return xml(response, 404, '<Error><Code>NoSuchKey</Code></Error>');
      const copy = await store(key, await readFile(fileFor(source)), request.headers['content-type'] ?? found.type);
      return xml(response, 200, `<CopyObjectResult><ETag>"${copy.etag}"</ETag><LastModified>${copy.modified.toISOString()}</LastModified></CopyObjectResult>`);
    }
    if (request.method === 'PUT') {
      counts.put++;
      const object = await store(key, body, request.headers['content-type'] ?? 'application/octet-stream');
      return response.writeHead(200, { ETag: `"${object.etag}"` }).end();
    }
    if (request.method === 'DELETE') {
      counts.delete++;
      objects.delete(key);
      await rm(fileFor(key), { force: true });
      return response.writeHead(204).end();
    }
    if (request.method === 'GET' && url.searchParams.has('list-type')) {
      counts.other++;
      const bucket = key.replace(/\/$/, '');
      const prefix = `${bucket}/${url.searchParams.get('prefix') ?? ''}`;
      const found = [...objects].filter(([name]) => name.startsWith(prefix)).slice(0, Number(url.searchParams.get('max-keys') ?? 1000));
      return xml(response, 200, `<ListBucketResult><Name>${escape(bucket)}</Name><KeyCount>${found.length}</KeyCount><IsTruncated>false</IsTruncated>${found.map(([name, object]) => `<Contents><Key>${escape(name.slice(bucket.length + 1))}</Key><Size>${object.size}</Size><LastModified>${object.modified.toISOString()}</LastModified><ETag>"${object.etag}"</ETag></Contents>`).join('')}</ListBucketResult>`);
    }
    if (request.method === 'GET' || request.method === 'HEAD') {
      counts[request.method.toLowerCase()]++;
      const object = objects.get(key);
      if (!object) return request.method === 'HEAD' ? response.writeHead(404).end() : xml(response, 404, '<Error><Code>NoSuchKey</Code></Error>');
      const range = /^bytes=(\d+)-(\d*)$/.exec(request.headers.range ?? '');
      const start = range ? Number(range[1]) : 0;
      const end = Math.min(range && range[2] !== '' ? Number(range[2]) : object.size - 1, object.size - 1);
      response.writeHead(range ? 206 : 200, {
        'Content-Type': object.type, 'Content-Length': end - start + 1, ETag: `"${object.etag}"`, 'Last-Modified': object.modified.toUTCString(),
        ...(range ? { 'Content-Range': `bytes ${start}-${end}/${object.size}` } : {}),
      });
      return request.method === 'HEAD' ? response.end() : createReadStream(fileFor(key), { start, end }).pipe(response);
    }
    counts.other++;
    return xml(response, 501, '<Error><Code>NotImplemented</Code></Error>');
  } catch (error) {
    process.stderr.write(`storage stub: ${error.message}\n`);
    return response.headersSent ? response.destroy() : response.writeHead(500).end();
  }
});
server.keepAliveTimeout = 30_000;
server.listen(0, '127.0.0.1', () => process.send({ port: server.address().port }));
process.on('message', () => process.send({ counts }));
process.on('disconnect', () => process.exit(0));
