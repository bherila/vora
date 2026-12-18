# Organize uploads with an MCP client

Sign in to Vora, open **Upload** and choose **Connect an agent**. The connection page is also at `/uploads/agent`. Choose a client you trust with metadata from **all your ready uploads**, including private files, persona uploads, filenames, folder paths and capture times. The client may send that metadata to its model provider.

1. Select **Create 30-minute connection**. Copy the server URL into your client's Streamable HTTP settings and put the one-time token in its private bearer token field. A client with custom headers can send the token in the Authorization header with the Bearer scheme. Keep it out of chats, URLs and version control.
2. Ask the agent to group files by folder or date and propose a destination for each group. It can look up destinations and prepare reviews. It cannot read file contents or apply changes.
3. Open each review link on your Vora instance while signed in. Check the file names, IDs, current access and proposed destination. A shared collection allows members to see and save the files even if profile privacy is Only me. Profile changes can change access to existing posts. Public links remain active.
4. Confirm a list to apply it in one transaction. Leave without confirming to keep everything as it was. A review expires after ten minutes or when the connection ends, whichever comes first. Ask for a fresh preview if the file, permissions or sharing settings changed.
5. Choose **Revoke agent access** on the connection page when finished. Creating a replacement connection invalidates the previous one and its pending reviews. Revocation cannot recall data already sent to the client.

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

Use the application's canonical HTTPS `APP_URL`, forward the Authorization header to PHP and share the configured Laravel cache across workers. The cache holds a digest of the grant and short-lived proposals. A cache clear disconnects clients. No schema change, client secret or new background worker is needed. The server uses Laravel MCP. The owner manages grants and approves proposals through ordinary authenticated, CSRF-protected browser routes.

Run the focused integration tests with `vendor/bin/phpunit tests/Feature/Uploads/UploadAgentTest.php`.

## Organize Event photos after upload

In **Admin → Media → Media tags**, create labels for the whole site and choose which get gallery shortcuts. Larger screens show up to four shortcuts alphabetically. On phones, use the tag menu beside the source filter. **Official** is built in. **Community** includes every upload without Official. A tag never grants access or changes Event membership. Guests only see labels used on uploads they can view.

In Events, filter by Event and uploader, then choose **Tag media**. You can also select specific tiles. Preview the change before applying it. A selection applies to the exact uploads selected (up to 1,000). Matching includes every ready upload matching the filters, across pages and versions (up to 10,000). For larger sets, narrow the date range. Matching applies title and date filters to individual uploads, including versions hidden by grouping. Another copy of the same photo keeps its own labels. Remove a tag the same way. An unused custom tag can be deleted in Admin.
