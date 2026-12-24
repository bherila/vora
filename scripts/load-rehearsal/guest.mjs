// What one guest's phone does, through the same endpoints as the upload page.
import { createHash, randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';

import { SUBMIT_CHUNK } from './rehearsal.ts';

/** Run `work` over `items`, `width` at a time. */
export async function pool(items, width, work) {
  const queue = items.entries();
  await Promise.all(Array.from({ length: Math.min(width, items.length) }, async () => {
    for (const [index, item] of queue) await work(item, index);
  }));
}

export class Guest {
  constructor(person, transfers) {
    this.person = person;
    this.label = person.label;
    this.transfers = transfers;
    /** The files this guest means to share. */
    this.files = [];
    this.confirmed = [];
    this.problems = [];
    /** Every upload of this run, for the visibility checks and cleanup. */
    this.uploads = new Map();
  }

  reserveBody(file, batch, event, requestId = randomUUID()) {
    return {
      type: file.type, filename: file.filename, content_type: file.contentType, size: file.original.size, title: null,
      has_thumbnail: true, thumbnail_size: file.thumbnail.size,
      has_display: file.display !== null, display_size: file.display?.size ?? null,
      perceptual_hash: file.perceptualHash, file_hash: file.original.sha256,
      upload_request_id: requestId, upload_batch: batch, destination: { kind: 'event', ulid: event },
    };
  }

  /** Reserve, send and complete one file. Null, with the problem noted, when it never finished. */
  async upload(file, batch, event, loss = {}) {
    const { person } = this;
    const fail = (step, status) => {
      this.problems.push(`${this.label}: ${step} ended with ${status || 'no answer'}`);
      return null;
    };
    const reserved = await person.api('reserve', 'POST', '/api/uploads', this.reserveBody(file, batch, event), loss);
    if (reserved.status !== 201) return fail('reserve', reserved.status);
    const { id, ulid } = reserved.json.data;
    this.uploads.set(ulid, id);
    const parts = [
      ['transfer', file.original, reserved.json.upload_url, reserved.json.upload_headers],
      ['preview transfer', file.thumbnail, reserved.json.thumbnail_upload_url, reserved.json.thumbnail_upload_headers],
      ['preview transfer', file.display, reserved.json.display_upload_url, reserved.json.display_upload_headers],
    ];
    for (const [operation, part, url, headers] of parts) {
      if (part === null || !url) continue;
      const sent = await person.send(operation, 'PUT', url, { headers: headers ?? {}, body: await readFile(part.path), cookies: false });
      if (sent.status !== 200) return fail(operation, sent.status);
    }
    const completed = await person.api('complete', 'POST', `/api/media/${id}/complete`, null, loss);
    if (completed.status !== 200) return fail('complete', completed.status);
    return ulid;
  }

  async uploadAll(files, batch, event, loss = {}) {
    const ulids = [];
    await pool(files, this.transfers, async (file) => {
      const ulid = await this.upload(file, batch, event, loss);
      if (ulid !== null) ulids.push(ulid);
    });
    return ulids;
  }

  /** The files are uploaded and the server's own status says so, before Submit. */
  async draftStatus(batch, expected) {
    const { status, json } = await this.person.api('status', 'GET', `/api/uploads/batches/${batch}`);
    const counts = json?.batch ?? {};
    if (status !== 200 || counts.not_submitted_count !== expected || counts.pending_count !== 0 || counts.submitted_count !== 0) {
      this.problems.push(`${this.label}: before Submit the status shows ${counts.not_submitted_count ?? status} ready to submit, expected ${expected}`);
    }
  }

  /** One request per 100 files, as submitInChunks does; the same request_id on every retry. */
  async submit(ulids, batch, event, loss = {}) {
    for (let start = 0; start < ulids.length; start += SUBMIT_CHUNK) {
      const chunk = ulids.slice(start, start + SUBMIT_CHUNK);
      const { status, json } = await this.person.api('submit', 'POST', '/api/uploads/commit', {
        request_id: randomUUID(), upload_batch: batch, destination: { kind: 'event', ulid: event }, media_ulids: chunk,
      }, loss);
      if (status !== 200) {
        this.problems.push(`${this.label}: Submit of ${chunk.length} files ended with ${status || 'no answer'}`);
        continue;
      }
      const results = json.data.results ?? [];
      this.confirmed.push(...results.map((result) => result.ulid));
      if (results.length !== chunk.length) this.problems.push(`${this.label}: Submit confirmed ${results.length} of ${chunk.length} files`);
    }
    const { json } = await this.person.api('status', 'GET', `/api/uploads/batches/${batch}`);
    const left = json?.batch?.not_submitted_count;
    if (left !== 0) this.problems.push(`${this.label}: after Submit the status still shows ${left ?? 'no count'} files to submit`);
  }

  /** Every page of what this guest sees in the Event; `mine` limits it to their own files. */
  async gallery(event, mine) {
    const rows = [];
    for (let page = 1; ; page++) {
      const query = new URLSearchParams({ event_ulid: event, page: String(page), sort: 'recent', ...(mine ? { attendee_id: String(mine) } : {}) });
      const json = await this.person.expect(200, 'gallery', 'GET', `/api/events/media?${query}`);
      rows.push(...json.data);
      if (!json.meta.has_more) return rows;
    }
  }

  /** SHA-256 of the original the application hands back, or null when it does not. */
  async originalHash(ulid) {
    const { status, body } = await this.person.api('download', 'GET', `/api/events/media/${ulid}/download`);
    return status === 200 ? createHash('sha256').update(body).digest('hex') : null;
  }

  async usage() {
    return (await this.person.expect(200, 'storage', 'GET', '/api/account/storage')).data;
  }
}
