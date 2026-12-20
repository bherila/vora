# Organize uploads with an MCP client

Sign in to Vora, open **Upload** and choose **Connect an agent**. The connection page is also at `/uploads/agent`. Choose a client you trust with metadata from **all your ready uploads**, including private files, persona uploads, filenames, folder paths and capture times. The client may send that metadata to its model provider.

1. Paste the server URL into your client's Streamable HTTP settings. If OAuth is available, choose it and approve access in your browser. The client renews access automatically. Alternatively, select **Create 30-minute connection** and copy the token shown once into the client's private bearer token field. Keep credentials out of chats, URLs and version control.
2. Ask the agent to group files by folder or date and propose a destination for each group. It can look up destinations and prepare reviews. It cannot read file contents or apply changes.
3. Open each review link on your Vora instance while signed in. Check the file names, IDs, current access and proposed destination. A shared collection allows members to see and save the files even if profile privacy is Only me. Profile changes can change access to existing posts. Public links remain active.
4. Confirm a list to apply it in one transaction. Leave without confirming to keep everything as it was. Reviews last up to ten minutes. An OAuth review also expires with the access token that created it, even if the client renews access. Ask for a fresh preview if the file, permissions or sharing settings changed.
5. For OAuth, choose **Manage connected agents** and disconnect at the identity provider. This stops renewal. Current access lasts until the token expires, normally within five minutes. For a manual connection, **Revoke manual access** immediately invalidates that token and its reviews. Revocation cannot recall data already sent to the client.

## Tools

The endpoint is `POST /api/mcp/uploads`. Send one JSON-RPC object per request, up to 64 KiB. Arrays are refused even if they have a single entry.

| Tool | Inputs and behavior |
| --- | --- |
| `list_uploads` | Returns up to 50 ready uploads. Set `unsubmitted_only` for drafts. Pass `next_after` as `after` to continue. For Event photos, `photo_group_ulid` is the preferred visible upload from your own versions, and `photo_versions` gives `visible_count`, `preferred_ulid` and `is_preferred`. Both are null for singletons. The identifier can change if the cover changes. Capture times without an offset are local clock readings. Only Event Submit assigns the event timezone. |
| `list_destinations` | Lists accessible events and owned collections, 25 of each per page, with profile and library availability. Pass `next_page` as `page` to continue. |
| `preview_uploads` | Send `files` with 1–25 distinct file ULIDs and a `kind`. Use `event` with the event ULID in `target`, or `collection` with an optional collection ULID. Omitting the collection saves to the unfiled Library. Use `profile` with an explicit `audience` of `only_me`, `followers`, `mutuals` or `everyone`. Profile discoverability defaults to false. Each result contains a list of changes, a browser review URL and an expiry. |
| `propose_media_tag` | Admins with Events enabled can suggest adding or removing an existing site tag for one uploader in one Event. Pass `event_ulid`, numeric `attendee_id` from the gallery filters, the tag slug as `label` (for example `official`) and `action` of `add` or `remove`. The tool returns a review link and expiry only. Check the Event, uploader and counts in the signed-in browser before applying. |

Each group has a single destination. To organize several folders, request a separate review for each group. The organizer uses the web application's Submit rules, including the per-file privacy edit path for already submitted profile items. It does not post as a persona, select individual recipients, create events or collections, or remove files from existing collections. Use the web app for those operations.

## Operation

Use the canonical HTTPS `APP_URL`, forward the Authorization header to PHP and share the Laravel cache across workers. A cache clear ends manual connections and pending proposals. OAuth grants and hashed renewal credentials live at Auth Manager. Vora never receives the refresh token. Both methods use the same tools and CSRF-protected browser review.

### Enable OAuth

1. Use the existing Auth Manager identity provider, either embedded from Composer or deployed separately. Follow its [agent setup guide](https://github.com/bherila/auth-manager/blob/main/docs/agent-pilot.md) for the provider schema, persistent keys and activation. In embedded mode use the Vora host's console. Verify the registered application is enabled and maps to Vora's browser sign-in client with `php artisan auth-manager:application vora`. Use the actual application key if it differs.
2. On Vora, check `APP_URL` and `OAUTH_PROVIDER_URL` (embedded defaults to the app URL plus the configured prefix). Set `OAUTH_PROVIDER_ISSUER` if the exact issuer differs. Run `php artisan upload-agent:catalog --application=vora`. Review the JSON. It requires an existing provider grant for that application and explicit browser consent. On a shared issuer, merge the API into the operator's catalog and preserve other applications. A dedicated issuer may set `omitted_resource_api` to `vora-uploads` to accommodate clients that omit the resource.
3. Configure the provider catalog, validate with `php artisan auth-manager:apis:check` and enable `AUTH_MANAGER_API_AGENTS=true` there. Confirm metadata at `/.well-known/oauth-authorization-server` (append the issuer path, typically `/auth` when embedded). Check that the issuer's `/.well-known/jwks.json` is reachable from Vora. Alternatively configure `UPLOAD_AGENT_JWKS_FILE` as an absolute path to a synchronized public JWKS document. Use `UPLOAD_AGENT_REVOKED_KIDS` for a comma-separated emergency denylist of signing key IDs.
4. Enable `UPLOAD_AGENT_OAUTH=true` on Vora. Rebuild configuration and routes after changes on both sides. Confirm `/.well-known/oauth-protected-resource/api/mcp/uploads` names the intended issuer and upload endpoint. Test consent and renewal with a non-admin account. Default renewal limits are 30 days idle and 90 days total. To pause OAuth acceptance, turn off the Vora flag and rebuild caches. Existing issuer grants remain until revoked or expired.

Run the focused tests with `vendor/bin/phpunit tests/Feature/Uploads/UploadAgentTest.php tests/Feature/Uploads/UploadAgentOAuthTest.php`.

## Organize Event photos after upload

In **Admin → Media → Media tags**, create labels for the whole site and choose which get gallery shortcuts. Larger screens show up to four shortcuts alphabetically. On phones, use the tag menu beside the source filter. **Official** is built in. **Community** includes every upload without Official. A tag never grants access or changes Event membership. Guests only see labels used on uploads they can view.

In Events, filter by Event and uploader, then choose **Tag media**. You can also select specific tiles. Preview the change before applying it. A selection applies to the exact uploads selected (up to 1,000). Matching includes every ready upload matching the filters, across pages and versions (up to 10,000). For larger sets, narrow the date range. Matching applies title and date filters to individual uploads, including versions hidden by grouping. Another copy of the same photo keeps its own labels. Remove a tag the same way. An unused custom tag can be deleted in Admin.

## Invitations

Choose a separate [invitation connection](../provider-invites.md#agent-access) for
Code Mode invitation proposals. That connection excludes uploads. Upload and admin
photo connections cannot read invitation history or prepare invitations.

## Code Mode

For multi-step work, select a manual connection on `/uploads/agent` and use the Streamable HTTP URL ending in `/api/mcp/code`. OAuth tokens for `/api/mcp/uploads` work only on that original endpoint. The two Code Mode tools each accept one `code` string containing a JavaScript function.

Run **search** with `() => operations` for the available signatures, or filter them with `() => Object.entries(operations).filter(([name]) => name.includes("photo"))`. Search has no access to live data. Run **execute** with a function like this to return a small summary instead of sending every filename to the model.

```js
() => {
  let after, total = 0;
  for (let page = 0; page < 10; page++) {
    const result = vora.call("list_uploads", { after, unsubmitted_only: true });
    total += result.files.length;
    after = result.next_after;
    if (!after) break;
  }
  return { total, resumeAfter: after };
}
```

Calls are synchronous. Only the return value goes back to the client. Treat filenames and other metadata as untrusted data. Never interpolate returned strings into code. Use up to 8,192 characters of source, 12 calls, 1 MiB total input to the runtime and 64 KiB of JSON output. Resume large queries in a new program using the returned cursor. Each run has a fresh JavaScript environment. A failed program can leave pending proposals but cannot confirm them.

### Admin Event photos

With Events enabled, an administrator can explicitly choose **Admin photo access**. Revoke an existing manual connection first. This shares metadata for ready, submitted pending and approved Event photos visible to the administrator across uploaders. It also permits site-wide retirement counts and storage checks on the photo disk. Choose an ordinary connection when this access is unnecessary.

- List a batch with `() => vora.call("admin_event_photos", {prefix:"Studio_", status:"pending"})`. Prefix matching ignores case and treats wildcard characters literally. Filter further by Event ULID, attendee ID or tag. Pass `next_after` as `after` for the next 50.
- Compare a renamed batch with `() => vora.call("compare_event_photos", {prefix:"Studio_", other_prefix:"Studio-"})`. Omit the second prefix to compare within a set. Use disjoint sets of up to 1,000 approved photos each. Pair counts can overlap. Check missing fingerprints before interpreting zero matches. Examples contain two file IDs, exact digest equality and visual distance. Similarity alone never authorizes deletion.
- Inspect `() => vora.call("photo_storage", {mode:"summary"})`. Candidate bytes are an upper bound. Use `verify_pair` with a file ULID to stream and compare one candidate without changing it. Page through `active` and `retired` in tens using `next_after`. Active checks cover reviewed objects of approved photos. Retired checks cover recorded retired upload objects on the photo disk. Expect present active copies and missing retired copies. Investigate unknown responses separately. This checks current object existence and does not inventory bucket versions or untracked keys.

To prepare a change, return the review link to the signed-in administrator.

```js
() => vora.call("preview_event_photos", {
  action: "add", label: "official", prefix: "Studio_"
})
```

Use the same filters as listing, optionally restricting to up to 200 explicit file ULIDs. Each page freezes the eligible selection. A zero-match page has no link. Continue with `next_after` when present.

| Action | Browser confirmation |
| --- | --- |
| `add`, `remove` | Apply an existing label to up to 2,000 approved photos in one transaction. |
| `approve` | Review all displayed variants for up to 24 eligible pending photos. Handle skipped items individually in moderation. |
| `group` | Process up to 60 ungrouped approved photos using the existing version grouping rules. Keeps distinct files. |
| `consolidate` | Check up to 60 approved photos. Permanently release only redundant source uploads after matching the reviewed copy and checking references and leases. |

Review links expire within ten minutes. Only the proposing administrator can confirm. Approval and maintenance process one photo at a time. If interrupted, check the current state before proposing the remainder. Earlier successful steps remain committed. Confirm storage results independently after deletion retries. Audit events record proposal, application or failure with actor, batch digest, action and media IDs.

### Installation

The regular build includes `pnpm run build:mcp`. Ship `bootstrap/mcp/runner.cjs` outside the public directory. The PHP worker needs `proc_open` and Node 24 on its PATH. The bundled runner needs no installed Node packages. Build that target before running `tests/Feature/Uploads/CodeModeTest.php`. Verify a manual connection with `search` and a read-only `execute` after deployment.
