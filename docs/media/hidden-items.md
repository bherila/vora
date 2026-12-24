# Hidden items

A person can hide a photo or video they never want to see again. It leaves
their own galleries and nobody else's. The uploader is not told, admins have no
view of it, and only that person can undo it.

It is a preference, not an access rule. Do not confuse it with an admin's
restriction (`gallery_hidden`, "Hidden by admin") or with moderation status.

## Where it is

- **Event viewer:** **Hide**, next to Report…. A photo with versions reads
  **Hide…** and offers this version or all of them.
- **Event gallery, Select mode:** **Hide selected** (**Hide** on a phone) hides
  every selected photo and video, up to 100 at a time. See "Hiding a
  selection".
- **`/m/{ulid}`:** **Hide** in the ⋯ menu, above Report. It always covers the
  whole photo.
- **Hidden items** (`/me/hidden`): in the account menu above Settings, and from
  Settings → Privacy where that tab exists. One card per Hide, newest first,
  with **Unhide**. Previews start blurred until **Show previews**.

After Hide, a toast offers **Undo** and a link to Hidden items for ten seconds.
The Event viewer moves to the next version when one is left, else to the next
item.

A link to a hidden item still opens it, behind a cover that says so, with
**Unhide** and **Show once**. Show once changes nothing: the cover is back the
next time.

## What a Hide covers

The `media_hides` rows one Hide writes share a `set_ulid`, which is what Unhide
and Undo name.

- **One version** (`whole_photo` false): that upload only. The next best
  version takes the card.
- **The whole photo** (`whole_photo` true): every version that shares the
  photo's group, by group key, so a version that joins later is hidden too. The
  versions the person can see now also get a row each: the one they hid from,
  and up to 200 of the group. A version with a row stays hidden when it is taken
  out of the group. One without, because it joined later or was past that limit,
  comes back, because it was ungrouped as a different photo.
- A version hidden on its own before stays hidden when a later Hide of the
  whole photo is undone. Unhiding one entry says so when another still covers
  the item.
- A person's own uploads are never hidden from them. Hiding one is refused,
  and their own version stays when they hide the rest of a photo.

## Hiding a selection

Each selected item becomes its own Hide with its own `set_ulid`, so Hidden items
lists them one by one and any of them can come back alone. The toast has one
**Undo**, which names every Hide the selection made.

- **Photos with versions** are hidden whole, without asking. A card stands for
  the photo, as it does for Merge and Move. To hide one version, open it.
- **The person's own uploads** stay. The action counts only the rest, for
  example **Hide selected (3)**, says that their own uploads stay, and is not
  offered when nothing else is selected. If someone else's photo has a version
  the person uploaded, that version takes the card.
- **Items the person can no longer open** are left out, and the toast says how
  many could not be hidden, without a reason.
- **The review queue**, and a selection with uploads awaiting review, do not
  offer it.

`POST` and `DELETE /api/hidden-items/bulk` do this. The server leaves out own
uploads and unseen items whatever the client sends. It refuses the request when
nothing is left: 422 for own uploads, else 404.

The gallery then reads the loaded pages again from the first one that changed.
Later items have moved up, and reading only the next page would skip some.
If a hidden photo has versions, it reads all loaded pages again: the viewer's own
version can take over the card at its own time, on an earlier page.

## Rules for listings

`App\Support\HideGraph` holds the filter. Apply it in the listing query, before
versions are ranked and before pagination, as with mutes. It covers Event
galleries, their Pinned sections, version strips and counts, Explore, profile
and persona galleries, post attachments, favorites, and the larger copy shown
in place of a smaller one. A feed update whose media is all hidden is left out;
a post a person wrote stays, without the hidden attachment.

It is deliberately not applied to:

- review queues, organizer tools and admin pages, which must show everything;
- comments and reactions;
- Library copies the person saved, and downloads or saves of items they
  selected by hand.

A new listing of other people's media should apply it, or say here why not.

## Hidden items and lost access

The list runs the normal visibility rules on every request. An item the person
can no longer open is left out, with its title, uploader and Event. The row is
kept, so the item is still hidden if access comes back. Media shared as a
persona names the persona, never its account.

Deleting the account or permanently deleting the media removes the rows. The
account export lists hidden items by identifier.
