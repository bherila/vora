# Vora documentation

Feature- and subsystem-oriented docs for developers working on Vora. This set
will grow over time; keep each document focused on one area.

`AGENTS.md` and `TESTING.AGENTS.md` in the repo root remain the binding agent
contract and validation contract. These docs explain the *why* behind the rules
and the invariants specific features must uphold; they do not override those two.

> **Never** commit secrets, credentials, or concrete bucket names. Refer to
> storage by its role and to configuration by env var name. Real values live in
> `.env` only.

## Conventions

Cross-cutting rules that apply to every feature. Read these before designing a
new surface.

- [Privacy and visibility](conventions/privacy-and-visibility.md) — audience
  semantics, clamping, in-query filtering, block asymmetry, neutral failure
- [Moderation and account states](conventions/moderation.md) —
  publish-immediately, the distinct removal paths, ban/disable/restriction
  states, self-service data access
- [Schema and query portability](conventions/schema-portability.md) —
  SQLite + MariaDB rules, nullable-unique instead of partial indexes, keyset
  pagination indexes, FK delete behaviour
- [Localization](localization.md) — the languages, how a person's is chosen, how
  to write translatable text, and what stays as written

## Administration

- [Admin guide: Features](admin/features.md) — choosing what the site offers,
  dependencies, common setups, and what switching a feature never does

## Sign-in and accounts

- [Authentication modes](auth-modes.md) — `AUTH_SIGN_IN` is `embedded` or
  `provider`, setup, switching, and the removal of local sign-in
- [Provider account-management acceptance](consumer-auth-acceptance.md) —
  control inventory, break-glass access, delegated
  administrator management
- [Connect an upload agent](media/upload-agent.md) — manual connections,
  provider OAuth setup, review and revocation
- [The identity provider's invite rules](provider-invites.md) — who may invite,
  allowances, and the invite tree

## Event instances

- [Event instances](event-instances.md) — the `event` profile, attendee
  admission, and deploying additional instances
- [Event photo versions](event-photo-versions.md)
- [Event photo viewer (planned redesign)](event-photo-viewer.md) — layout,
  actions, versions, Ungroup and sharing for the redesigned viewer
- [Event attendee UX validation](event-ux-validation.md)

## Social

- [Posts, discussions, and Interest contexts](social/discussions.md)

## Frontend

- [Polling and freshness](frontend/polling-and-freshness.md) — the adaptive
  polling hook and the ETag/revision contract

## Media

User-uploaded photos and videos with admin review and privacy controls.

- [Overview](media/overview.md)
- [Media storage invariants](media/invariants.md)
- [Storage and buckets](media/storage-and-buckets.md)
- [Media backup](media/backup.md) — a second copy of uploads: set-up, alerts, restore and purge
- [Media processing](media/media-processing.md) — the admin page for videos that
  wait or failed and photos without a copy
- [Rebuilding thumbnails](media/thumbnail-rebuild.md) — how photo copies are remade, and `media:thumbnails:check`
- [s3-hls video integration (app contract)](media/s3-hls-integration.md)
- [Moderation and privacy](media/moderation-and-privacy.md)
- [Hidden items](media/hidden-items.md) — photos and videos a person hides from
  their own view
- [Video chapters, moments, and scene suggestions (design)](media/video-annotations.md)
- [Private Library rollout checks](media/library-rollout.md)
- [Upload storage benchmark](media/upload-benchmark.md) — opt-in phone procedure, readout and fixtures for local upload copies

See also [s3-hls-integration.md](s3-hls-integration.md) for the infrastructure
overview (buckets, token scopes, transcoder host).

## UX

Recommendation documents; these record reasoning, not current state.

- [IA redesign](ux/ia-redesign-recommendation.md)
- [Profile personas](ux/profile-personas-recommendation.md)
