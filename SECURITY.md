# Security assumptions

What vora trusts and does not verify itself. Each entry names the code that makes the
assumption, so a change to that code is a prompt to revisit the entry. The invariants CI
enforces are listed under "Security invariants" in [AGENTS.md](AGENTS.md).

## Deployment

- **Only `main` can deploy, provided the repository settings say so.** `deploy.yml` runs on
  `push` to `main` alone. `release-instance.yml` can also be dispatched or called, so each of
  its jobs refuses a commit that is not on `main` ancestry before it builds or receives a
  deployment secret, and `WorkflowCredentialCensusTest` keeps every credentialed job that way.
  But workflow files are part of the branch: anyone who can push a branch can edit them there,
  and the census cannot see that. The real control is a repository setting: each deployment
  Environment's **Deployment branches** must be restricted to `main`, and pushes to `main`
  must be restricted to its maintainers.
- **An instance repository chooses the deployment logic it runs.** A cross-repository caller
  pins `release-instance.yml@<sha>` ([docs/event-instances.md](docs/event-instances.md)), and
  its own Environment holds the secrets. The ancestry checks only protect it when that pin is a
  reviewed `main` commit, and its Environment's protection rules are that repository's
  settings, not this one's.
- **The deployed archive is the one the run's `test` job built.** The `deploy` and
  `deploy-linux` jobs re-check that the commit they were handed is on `main`, then deploy the
  environment artifact uploaded earlier in the same run. Only the automatic
  Event release can reuse the primary build. Before saving its own artifact,
  its uncredentialed test job checks the caller, branch, commit and archive
  digest against the successful primary release in that run.
- **The deploy host is the one whose key was pinned.** Every `ssh` and `rsync` uses
  `StrictHostKeyChecking=yes` against the Environment's `SSH_KNOWN_HOSTS` (the shared deployment
  action used by `deploy-linux` pins it the same way), so the deploy is only as trustworthy as
  the machine that captured that entry.
- **Switching a feature off takes effect within a minute, not instantly.** `SiteFeatures`
  reads the saved `site_features` row once per request or queued job and caches it for at most
  `SiteFeatures::CACHE_SECONDS`; a write clears the cache after it commits. A request or job
  already running finishes under the state it started with, and a reader that raced the write
  can serve the old state until its cache entry expires. Feature switches hide surfaces; data
  access still rests on the policies. Administrators change features in Admin → Features and
  operators with shell access with `ops:site-features`; both record who changed what in
  `site_feature_changes`. The audit trusts the session's account and records no account for
  the command line.
- **A feature switch is not an access rule.** Turning a feature off never deletes, publishes or
  widens anything, and turning it on applies the membership, blocks and moderation in effect
  then ([privacy conventions](docs/conventions/privacy-and-visibility.md#site-features-never-change-an-audience)).
  Event guest lists are private too. A guest discovers only the people who share an Event with
  them, in the Attendees directory, search, attendee pages and Library recipient choices. A
  guest of one wedding cannot find guests invited only to another. An Event open to all
  attendees is shared by everyone. Blocking hides a person even when they share an Event.
- **An Event's hosts are trusted with that Event alone.** Only an administrator names them.
  Their approval publishes an upload to the Event's guests without an administrator's check, so
  name people you would trust with that decision. The server checks the role against the locked
  Event on every change. A host is refused when they approve a file an administrator rejected,
  but the browser reports the hash that is compared: this catches the same file sent again, not a
  host who alters the file or its hash. An administrator can reject what a host approved. A host's
  rejection does not reach uploads elsewhere. The guest list never shows an email address. Adding
  a guest takes an exact address and answers the same for every one it cannot add. A host can
  still learn that an address belongs to an approved account by adding it: that is limited to
  200 tries an hour and each success is recorded with the host's name. A host can also make the
  Event's guest link, which lets new people sign up to the site.
  See [Event hosts](docs/event-instances.md#event-hosts).
- **An Event's guest link is a bearer secret.** Whoever has it sees the Event's name and date,
  and can sign up and join until it is full, expires or is turned off, so a photo of the printed
  QR code is enough. The identity provider enforces those limits. The Event's hosts can make one
  too: each link admits up to 500 new accounts without an administrator's approval, and a host can
  replace a full one, so name only people you would trust with that. Organizers see everyone who
  used it, except that a host does not see anyone they blocked or were blocked by. Someone
  removed cannot rejoin with a link from the same account
  ([docs/event-instances.md](docs/event-instances.md#guest-links)).

## Signed URLs and storage

- **`APP_KEY` stays secret.** The `local` disk sets `serve => true` (`config/filesystems.php`),
  so the framework registers `GET` and `PUT storage/{path}`, which accept any URL signed with
  `APP_KEY`. vora issues no local upload URLs, but whoever can sign one can write that path;
  nothing checks the session. The signed `PUT` is unthrottled (it is in
  `RouteThrottleCensusTest`'s allowlist) and has no app-side size limit, so the web server's
  request-body limit is its only cap.
- **Presigned object-storage URLs are bearer tokens.** `FileStorageService` hands out
  presigned download and upload URLs that grant access to anyone holding them until they
  expire. Upload URLs sign `Content-Length` and `Content-Type`, so the store refuses a body of
  another size or type (`LengthBoundPresignTest`).
- **Object keys handed to visitors carry no account id.** Authorized image listings and
  asset-route redirects issue a presigned URL only for keys with no all-digit segment
  (`MediaObjectKeys::exposesUserId`); legacy `uploads/<user-id>/...` keys are streamed. That
  rule is what keeps a pseudonymous persona's images from naming the account. Such a URL stays
  valid for `media.direct_assets.url_ttl` (20 minutes by default) after it is signed, even if
  the viewer loses access in the meantime. Listings bypass the redirect, so its
  `media.direct_assets.redirect_max_age` (5 minutes by default) is not their revocation
  bound. Private cached bytes may remain fresh for another URL lifetime after the last
  valid storage response; already fetched bytes cannot be recalled. Expired images
  retry their authorized app route once; Library retries keep Library access rules.
- **Cached HLS segments outlive revocation briefly.** Segment 302s are cacheable for
  `media.hls_segments.redirect_max_age` (5 minutes) and segments for
  `media.hls_segments.url_ttl` (30 minutes), for every media purpose; repeat fetches inside
  that window are neither re-authorized nor audited (docs/media/s3-hls-integration.md).

- **A display copy shows its original because the uploader's browser made it.** Viewers
  load a photo's display copy instead of its original (docs/media/storage-and-buckets.md,
  "Display copies"). The server checks only that it is a JPEG within 2048 pixels and the
  size limit, as it does for thumbnails. Admin review shows the display copy beside the
  original, so a copy that does not match is caught there (an account exempt from review
  skips that check, as it skips the rest of review); approval then freezes it in a
  reviewed copy.
  Storage quotas charge originals only, so a display copy may be no larger than its
  original, and a HEIC/HEIF photo's display copy and thumbnail together stay within
  `media.display.max_bytes` (`StoreMediaRequest`), the allowance its preview had before.

- **A rebuilt thumbnail or display copy shows its original because the administrator's browser made it.**
  The admin rebuild tool (`MediaDerivativeRebuildService`, docs/media/thumbnail-rebuild.md)
  checks that the uploaded file is a JPEG of the signed size and allowed dimensions,
  then copies it to the reviewed key of approved media, but cannot check that the picture
  matches the original, as with every client-made thumbnail. It trusts administrators
  and the page's code.

- **Only the storage worker may create verified originals.** Keep external
  writers out of `verified-media/`. The scheduler reads and verifies exact
  bytes after PUT expiry, reserves fresh random keys, and rechecks leases and
  object identity when attaching. It trusts the storage provider to preserve
  those bytes. The upload API only checks the uploader's own duplicate scope.
  Reviewed copies keep their own playback keys. Shared original identifiers
  stay out of user responses. See [media invariants](docs/media/invariants.md).

- **Photo versions across uploaders require server verification.** Vora reads
  immutable reviewed bytes in the scheduler and uses its own SHA-256, blockhash
  and measured dimensions. A browser claim cannot establish a cross-account
  match or win its card. An inherited Event variant cannot seed another match
  or outrank a direct match. Perceptual matches remain approximate and apply
  only to gallery presentation. See [photo versions](docs/event-photo-versions.md).

- **Public share links are bearer tokens.** Anyone holding a `/s/{token}` URL can view
  that one item without an account until the link expires (at most 30 days) or stops
  qualifying (see [docs/media/moderation-and-privacy.md](docs/media/moderation-and-privacy.md)).
  vora cannot tell who forwarded it. HLS segments are still served from presigned URLs, so a
  segment URL fetched before revocation works until it expires.

- **"Only me" is an empty Specific-people list.** A private upload
  (docs/media/upload-draft-review.md) is stored with the Specific-people audience and no
  members, so the ordinary audience check admits its owner and administrators only. Nothing
  else hides it: any code path that treats Specific people as "the owner's followers" or
  skips the member check would expose uploads the owner has not submitted. `submitted_at`
  is never a visibility gate; it only keeps the item out of the feed and labels it. Widening
  its privacy by an edit, or creating a public share link for it, counts as submitting it to
  the profile (no feed update is made).
- **Folder paths and non-Event capture times are the uploader's alone.** A private upload
  keeps `source_path`, the file's path inside the folder its owner chose (it can name people,
  places and dates), and the capture time the browser read, verbatim and often without an
  offset (`reported_captured_at`). Both are in `Media::$hidden` and reach a response only
  through `MediaPresenter::uploaderOnly()`, which `MediaResponseService::forUploader()` adds
  when the viewer uploaded the item. The owner's authorized upload agent reads these same
  facts through `UploadFacts`. The uploader block stays out of `ownerView()` because
  `adminView()` inherits it. ZIP entry names use only the base filename. Only Submit to an Event
  interprets the capture time, in the Event's time zone, and attendees then see it as
  `taken_at`. Both are cleared when the row is anonymised (`MediaService::delete()`). vora
  trusts the client to send the path it read and does not check it against the file. Camera
  make and model are not stored: they are a device fingerprint that could link a Separate
  persona to its owner.
- **A shared Library collection overrides an item's own privacy.** Its members see every item
  in it. Submit to a shared collection therefore requires the client to send
  `destination.confirm_shared`, and committed gallery media cannot be added to one from
  Submit; vora trusts the client to have shown that warning.
- **Submit trusts its own idempotency records.** Each `POST /api/uploads/commit` stores its
  `request_id`, a hash of its input and its result (`upload_submit_requests`); a retry with the
  same id and input replays that result without re-checking the files, so a file deleted or
  changed since gets the recorded answer. The records are kept, not pruned.

## Upload organizer

The [upload MCP server](docs/media/upload-agent.md) trusts the client chosen by the owner with metadata for their ready uploads, including private paths. It treats filenames, paths and destination names as data. The endpoint accepts one JSON-RPC object per request and accepts a dedicated manual bearer or an opt-in OAuth access token. It never returns file contents, presigned URLs, share tokens or member rosters. Owner queries always constrain user_id, including for administrators.

The signed-in owner can grant manual access for 30 minutes. Keep the bearer out of logs and URLs, use HTTPS and configure APP_URL to the public origin. The server stores a digest in a trusted shared cache. The credential remains independent of the browser session until expiry, replacement or revocation. Requests recheck account eligibility and the identity binding. With provider enforcement enabled they also verify the provider generation and recovery epoch.

With OAuth enabled, Auth Manager handles registration, consent and renewal. Vora verifies the signature using the configured issuer's public keys, requires the exact upload resource and only `mcp:use`, then resolves an existing eligible account by provider and subject. It never creates a user on an MCP request. The browser and MCP credentials are independent. Disconnecting at the provider stops renewal. Issued tokens and their proposals can survive until token expiry. Disable `UPLOAD_AGENT_OAUTH` and rebuild configuration and routes to stop acceptance immediately.

An agent can propose a list but cannot consent. An authenticated browser shows a freshly verified list and receives the one-time confirmation value. The POST accepts only that value and the CSRF token. The owner lock serializes confirmations. The server checks the proposal against the connection, owner, files, active links, access settings and membership before it applies the normal Submit plan, under the same transaction. Proposals expire within ten minutes. A changed snapshot requires a fresh review.

On the original endpoint, an administrator with Events enabled can also have an agent suggest a site tag for one uploader in one Event. The agent gets a short-lived review link. It cannot query that person's uploads, tags or match counts. The admin's browser resolves the suggestion against the current grant and the gallery visibility rules, previews the counts and confirms a snapshot of the matching uploads and existing assignments. Tagging changes no permissions. Gallery filters only advertise labels on media the viewer can already see.

The separate [Code Mode endpoint](docs/media/upload-agent.md#code-mode) accepts manual connections only. Guest JavaScript runs in a disposable QuickJS WebAssembly runtime with memory, stack, interrupt and message limits. The Node host exposes a JSON bridge only during execution. PHP authorizes each operation against the connection. Keep Node and the bundled runtime patched. Never evaluate guest source directly in the host.

An [invitation-only manual connection](docs/provider-invites.md#agent-access) can query
invite permissions, invitation IDs and statuses, and propose batches of up to 20 changes.
Administrator access includes the site's history and inviter IDs. The site stores proposed
recipients in the trusted application cache for up to ten minutes. The browser displays
recipient addresses and claims a session-bound review once before any delivery. A change
of grant or administrator status invalidates the plan. The server rechecks balances and
pending invitation snapshots. Never include addresses or acceptance links in tool responses
or audit metadata. Identity-provider throttles and invitation policy still apply.

Cross-uploader metadata and photo-disk checks require explicit admin photo consent and current administrator access. Browser confirmation binds a short-lived, frozen selection to the proposing administrator, connection and session. Each step can be claimed once. The server rechecks the selection under lock and audits changes. Only byte-verified, unreferenced redundant uploads qualify for release. Similarity reports cannot remove files.

## Upload copies on this device

- **The browser profile is the owner's.** To resume an interrupted upload, the upload page keeps
  up to 100 MiB of photo originals and the names of selected files in the browser's IndexedDB
  (`uploadQueueStore.ts`), keyed by account. Anyone who can read that browser profile on the
  device can read them. vora deletes them at sign-out from the navbar, when a different account
  signs in on the page, when their upload is settled and after 7 days; a closed tab, a crash or a
  sign-out vora never sees (cleared cookies, an expired session) leaves them until the next
  startup of the upload page or their expiry. No credential or signed URL is stored with them.
- **Background uploads use the browser's session.** Where Background Sync is available, the
  service worker (`backgroundUpload.ts`) may finish a few kept photos while the page is hidden.
  It learns who is signed in and the CSRF token by reading `/upload` with the browser's cookies,
  without following redirects, and holds both in memory for one event only. It relies on that
  page carrying the signed-in account's id and token only for that session, and on the browser
  sending same-origin cookies from the worker as from the page. It sends only that account's
  files, never follows a sign-in redirect, and never stores the token or a signed URL.
- **Prepared derivatives and request ids are as private as the copies.** Thumbnails, display
  copies, hashes, metadata facts and the reserve's `upload_request_id` are kept with the
  originals, under the same shared-profile assumption. The request id grants nothing: the server
  binds it to the account and the exact reserve body.
- **The upload channel is same-origin data.** Pages and the worker exchange ids only (account,
  batch, item, media) over a `BroadcastChannel`. Any script running on the origin can post to it.
  A forged message can at most show a tile as uploaded (Submit still checks every media id on the
  server) or make the worker re-check its queue. It never sends or submits anything, and the page
  deletes a removed file's draft only when the queue's own completion marker names that media.

## Requests

- **The client IP is the TCP peer unless proxies are configured.** `bootstrap/app.php` trusts
  no proxies, and `bherila/auth-laravel`'s `TrustedProxies` applies only with
  `BHERILA_AUTH_TRUSTED_PROXIES=true`. Until then `$request->ip()`, and every guest rate-limit
  bucket keyed on it (`App\Support\RateLimits`), is the address of whatever connects to PHP:
  behind a CDN every guest shares the edge's bucket. Trusting proxies too broadly lets a client
  choose its own IP with `X-Forwarded-For`, which is why the package trusts only the CDN's
  published ranges.
- **Production serves HTTPS and sets `SESSION_SECURE_COOKIE=true`.** `config/session.php` reads
  the cookie's `secure` flag from that variable and `.env.example` leaves it unset, so without
  it the session cookie is also sent over plain HTTP. Cookies are `http_only` and
  `same_site=lax` by default.
- **Mail webhook senders hold their secret.** `BrevoMailWebhookController` accepts any request
  carrying `services.brevo.webhook_secret`; `SesMailWebhookController` verifies the SNS
  signature and the configured topic ARN. Both answer 404 until configured.
- **Push services are the listed hosts.** Web Push subscriptions are accepted only for the
  hosts in `config('webpush.endpoint_hosts')` (`WebPushEndpoint`), and delivery sends
  requests there.
- **Upload reminder reports come from the owner's own page.** The opt-in transfer report
  (`POST /api/uploads/batches/{batch}/reminder`) is trusted only about the caller's own batch on
  the caller's own opted-in subscription. A false report can delay or cause that owner's single
  push, and nothing else. The push names nothing, so the worst case for another person on a
  shared browser, without database sessions, is a neutral "continue your upload" that opens
  their own upload page. Withdrawing a stale subscription relies on the push service answering
  404 or 410, which deletes it
  ([docs/media/upload-draft-review.md](docs/media/upload-draft-review.md#reminders-when-a-transfer-stops)).

## Identity

- **The identity provider owns invitation redemption.** A local sign-in with
  the invited address is a courtesy indication only. When restricting an
  inviter, `ProviderInvitationService` relies on the provider to revoke a
  specific invitation idempotently or confirm it has already been consumed.
  Existing admissions are separate from pending links. Use the account
  lifecycle actions, which serialize with issuance and resend. Bulk SQL
  updates bypass the model hooks. See [provider invitations](docs/provider-invites.md).
- **The identity provider says who accepted an invitation.** An invitation can make its recipient an
  administrator ([docs/provider-invites.md](docs/provider-invites.md#inviting-an-administrator)). vora
  gives the right only to the account bound to the subject the provider names as `accepted_by` for that
  invitation, and trusts that answer. An email address here never decides it, and an answer without a
  subject gives nobody the right.
- **An invitation link is not enough to accept it.** The person who sent an invitation has its link,
  including one an administrator later makes an administrator's. The provider accepts it only from the
  account with the invited address, or creates that account with a code emailed to the address. So an
  administrator who turns the choice on is trusting that address, whoever sent the invitation.

- **The identity provider is trusted for identity, and its subject is permanent.** Accounts are
  bound by provider name and the provider's opaque subject, never by email
  ([docs/auth-modes.md](docs/auth-modes.md)). vora relies on the provider never reassigning a
  subject to another person; it decides itself whether an account may proceed.
- **A purge refusal holds only while the subject does.** An admin purge refuses the purged
  account's provider subject ([docs/auth-modes.md](docs/auth-modes.md#purged-accounts-are-refused-sign-in)).
  A person the provider gives a new subject, such as after deleting their provider account and
  registering again, is a new person to vora; keeping them out is the provider's job.
- **Shell access on the application host is administrator access.** With sign-in links enabled,
  anyone who can run `php artisan` there can issue a break-glass link and sign in as any eligible
  administrator for up to 60 minutes, without the provider. That was already true of anyone holding
  the application key or database credentials; the link adds an audit record
  ([docs/auth-modes.md](docs/auth-modes.md#break-glass-sign-in)).
- **Embedded auth shares vora's origin.** When the auth manager is served from vora's origin, a
  script injection flaw in either exposes the other; treat them as one trust domain
  ([docs/auth-modes.md](docs/auth-modes.md)).

## Encrypted HLS outputs

- Assume an unauthorized reader could obtain the contents of the destination
  bucket. For encrypted outputs the transcoder wraps each output's data key
  under a key-encryption key (KEK). Only the transcoder host and the web host
  are trusted with KEKs. Never put a KEK in object storage. Configure the web
  host's unwrap set privately and protect its cached Laravel configuration.
- A data key belongs to one output. Authorization is checked on every key
  request. Revocation cannot invalidate a key already delivered to a player.
  Authorized viewers can save what they play. See
  [the bucket inventory](docs/media/storage-and-buckets.md) for uncovered data.

### Guest message requests

With Messaging and Events enabled, guests who currently share an Event can send
one content-free request per pair. Both must be actual attendees, including
admins. Only the recipient can accept. A decline prevents a repeat invitation.
Each send requires current shared attendance and acceptance, or current mutual
account follows with Following enabled. Losing eligibility leaves existing
participant-only history subject to the normal block rules.

### Message lifetime

A recipient’s first onscreen reveal starts a server-side 12-hour deadline,
including for messages sent before rollout. Inbox and notification payloads
omit the body. Unsend and reveal serialize on the message. Unsend hides a
message immediately while it is still unopened. Saving in chat suspends
expiry for both participants. Either may unsave, which gives a viewed message
a fresh 12 hours. Expiry removes access through the application. It cannot
recall screenshots or other copies already made.

An operator runs `php artisan chat:purge-expired` to count eligible rows and
adds `--apply` to remove them. This is never scheduled. Both accounts are
locked and checked for legal hold at purge time. Open reports retain the
reported message for review. Report evidence has its own lifecycle.

### Private photo messages

The upload service reserves a chat photo only for an eligible conversation.
Completion snapshots it with the ordinary immutable-copy machinery. It has no
public destination, upload batch, share link or entry in the admin media queue.
Only a report on the exact message authorizes moderator inspection. Viewing a
chat attachment streams bytes with private, no-store and checks the participant
and message deadline on every request. A recipient must first reveal the message.

If an upload finishes after a conversation switch or a failed send is abandoned,
the server allows at least 24 hours for retries after automatic approval at
upload completion. The upload counts against the sender's quota until removed.
An operator can count candidates with `php artisan chat:purge-unattached`.
The command is unscheduled. Only an explicit `--apply` releases eligible
uploads through normal reference-counted media deletion. It locks each upload,
checks for any message (including expired messages) or independent Library save,
and checks the uploader's legal hold under lock. Before a send there is no
recipient reference. Pending uploads and attached messages have separate cleanup.

Sharing an existing personal upload leaves that upload's audience and review
rules intact. A Library save consumes quota and retains a private reference even
after chat cleanup. A saved copy does not confer permission to reshare.
The verified-original sweep also processes direct photos. After verification
both full-size slots of a chat photo point to the immutable verified original.
Gallery review copies and derivatives keep their existing lifecycles.

### Hiding an upload from galleries

A moderator can hide one ready Event or gallery upload and revoke its public
links. This does not change the audience, delete the file, or affect another
upload of the same bytes. Only approved items can be published. The uploader
can still view and delete the file, send it in an eligible conversation, and
request review. A private Library save retains access. Hard rejection blocks
recipient access, including those saves. The uploader sees the restriction and
request state without moderator notes. Only an explicit admin restore against
the current review version can clear a restriction. Restoring leaves revoked
links closed and preserves the audience.
