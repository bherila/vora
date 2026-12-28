# Privacy and visibility

The rules every content surface must follow. These are invariants, not defaults —
a new surface does not get to reinterpret them, and a change here is a change to
the product's safety contract.

## Audience

`App\Enums\Audience` is the authorization gate, shared across all user-owned
content via the `HasPrivacyPolicy` trait.

| Case | Meaning |
| --- | --- |
| `Everyone` | Any signed-in, **approved** user. Not the anonymous public internet. |
| `Followers` | Accounts with an accepted follow of the owner |
| `Mutuals` | A follow in both directions |
| `SpecificPeople` | An explicit per-item allowlist |

`Everyone` never means anonymous. There is no anonymous public read surface for
user content, and adding one would be a product decision, not an implementation
detail.

Audience is deliberately separate from **discoverability**. The audience decides
*who may access*; the `discoverable` flag decides whether an item is listed on
browsing surfaces or reachable only by direct link. **A share link never
escalates access beyond the audience tier.**

## Clamping

Content that composes other content takes the intersection of every policy
involved, never the union. `PostService::clampPrivacy` is the reference
implementation: a post attaching a followers-only media cannot be `Everyone`.

`SpecificPeople` is **not** ordered against the relationship tiers — a grant can
outlive the relationship that existed when it was made. When either side of a
clamp is `SpecificPeople`, encode the exact write-time intersection as a
`SpecificPeople` allowlist rather than assuming a tier ordering that could widen
the item.

## Filtering happens in-query, before pagination

Every visibility, block, mute, and scope filter must be part of the database
query, applied **before** `cursorPaginate`.

Filtering a returned keyset page is a bug, not a shortcut. It produces short
pages, makes page size depend on where excluded rows happen to land, and corrupts
the cursor. This applies to new filters as much as existing ones.

Corollary: a filter that cannot be expressed in SQL is a design problem to solve
before the feature ships, not something to paper over in PHP.

## One visibility path per concept

A surface that shows posts uses the feed's visibility rules. It does not grow a
second, parallel implementation that happens to agree today. Where two surfaces
show the same kind of thing, they share the query builder.

The same applies to counts: a count displayed next to a listing must be computed
with the same visibility constraints as the listing, or the two will disagree and
the disagreement will leak moderation state. See
`Post::scopeWithEngagementCounts`, which counts only comments the viewer may see.

## Context never grants access

Browsing an item through a container — an Interest, a profile, a search result, a
tag — never widens what the viewer may see. A followers-only post stays
restricted when reached from a generally visible container.

Practically: apply the container filter *in addition to* the standard visibility
constraints, never *instead of* them.

## Blocking is asymmetric by design

`App\Support\BlockGraph` is the single source of truth. The asymmetry is
deliberate and load-bearing:

- **Denial** applies to the blocked account **as a whole**, across every identity
  the blocker owns. This is what prevents persona-based evasion.
- **Hiding** is observable by the blocker, so it crosses only *publicly linked*
  identities. It must never reveal that a Separate persona belongs to an account.

Do not "simplify" these into a single symmetric rule. See #173.

## Persona identity boundaries

A Separate persona's pseudonymity is independent of audience tier. Content may
not be composed in a way that links a Separate persona to the account identity or
to another Separate persona, at any audience level — see
`PostService::assertAttachmentIdentitiesMatch` and
`App\Support\ContentIdentity`.

The byline (`posts.character_id`, "Post as") and *attaching* a character's
profile card are different relationships with different rules. Do not conflate
them.

## Site features never change an audience

Admin → Features (`App\Support\SiteFeatures`, see
[Site features](../event-instances.md#site-features)) decides which surfaces a
site offers, not who may see what. The policies above stay the only access
control.

- **Off never deletes, publishes or widens.** Turning a feature off hides its
  pages, APIs, navigation, notifications and jobs. No content, audience,
  membership, follow, block or moderation decision changes. Owners keep their
  own uploads, account export and deletion.
- **On restores under current rules.** Turning a feature back on publishes
  nothing new. Items come back under the membership, blocks, restrictions and
  moderation in effect at that moment, not when the feature was switched off.
  A requirement is never switched on to satisfy another feature.
- **Personas off keeps pseudonyms.** Nobody can post as a persona, but a
  Separate persona's existing content keeps the persona byline wherever it is
  still shown. It never moves to the account's profile or names the owner.
- **Restricted Events stay private in every combination.** Only members and
  admins see a restricted Event. Its name, guest list, uploads, thumbnails,
  counts and originals do not appear in lists, title search, attendee or
  favorites filters, profiles, People, Explore, notifications, joining links or
  direct asset URLs. A hidden Event answers exactly as a missing one, and Event
  URLs on a site without Events answer the same 404. An Event's
  [hosts](../event-instances.md#event-hosts) are members who also see its
  guest list and pending uploads, and no other Event's. Guests discover only
  people who share an Event with them, so a restricted Event's guests stay
  hidden from everyone outside it. The one exception is the Event's own
  [guest link](../event-instances.md#guest-links): while it works, whoever has it
  sees the Event's name and date, and can join.
- **Stale reads are bounded.** A change applies on the next request or job,
  and within `SiteFeatures::CACHE_SECONDS` (60 s) at worst. A page loaded
  before the change keeps its links, but the server re-checks every request,
  so its API calls get the disabled feature's 404. A notification queued
  before the change is checked again when it is delivered.

## A push is checked again when it is delivered

A web push waits in the queue and then shows on a lock screen. Every queued
push carries `App\Notifications\Middleware\OnlyIfStillAllowed`, which drops
it unless its recipient can still use the site, still wants that kind, and
still sees the same notification in the bell (`App\Support\BellNotifications`:
blocks, mutes and features). A notification about a post, a report or a chat
also checks that. A new notification with a push uses `DeliversWebPush` and
overrides `subjectStillVisibleTo()` if it is about something that can be
hidden or deleted. `QueuedPushTest` runs these through a real queue.

`SiteFeatureCombinationsTest` checks these rules for a single wedding, two
restricted weddings with overlapping guests, a community without Events and a
mixed site. `SiteFeatureRuntimeTest` covers turning features off and on while
the site is in use.

## Neutral failure

When a viewer lacks access, the response must not disclose *why*. In particular
it must never reveal block direction, persona linkage, the parent author or
title, the identity of attached content, or the container an item lived in.

Prefer 404 over 403 where 403 would confirm existence. `Controller::authorizeOr404`
exists for this.

A user who has lost access to a discussion still retains author-scoped control of
their own contributions — they can find and delete what they wrote without
regaining access to the parent. That control path must itself be neutral.

## See also

- [Moderation and account states](moderation.md)
- [Schema portability](schema-portability.md)
- `docs/media/moderation-and-privacy.md` for media-specific review flow
