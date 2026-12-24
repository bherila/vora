# Admin guide: Features

**Admin → Features** (`/admin/features`) chooses what this site offers. The same
running site can be a single wedding, a family site with several weddings, a
community, or a mix. Changing it needs no deployment, no `.env` edit and no
restart.

Only administrators can open the page. Operators with shell access can make the
same changes with `php artisan ops:site-features`. The
[Site features](../event-instances.md#site-features) reference lists every key,
what each one closes, the order settings are resolved in, and how upgrades,
rollbacks and caching work.

## Making a change

1. Turn features on or off. Each one says what it gives people, what it needs
   and what needs it. Messaging needs Following or Events. Mutual followers can chat directly.
   Other attendees must accept a request first. Interests needs Personal galleries, because
   members choose interests on their profile.
2. If a feature would be on without one it needs, **Resolve before saving**
   offers both ways out: turn the requirement on, or turn the feature off. The
   page never chooses for you, and **Save changes** stays disabled until it is
   resolved.
3. Check **Before you save**. It lists what appears or disappears and reminds
   you what does not change.
4. Save. Every change is saved together. People get it on their next page load,
   and within a minute at the latest.

If another admin saved after you opened the page, nothing of yours is saved.
The page says so; choose **Reload settings** and make your change again. Each
save is listed under **Recent changes** with who made it, or "An operator, from
the command line" for `ops:site-features`.

Site preferences sit on the same page: where signed-out visitors and members
start, who can use the Library, what it is called, and the default order of
Event galleries. A preference whose feature is off is kept and applies again
when the feature returns; meanwhile people get the fallback the page names.

The site color is saved with them but chosen on **Admin → Appearance**, beside
the app icon and the Home Screen name. It colors the top bar everywhere, and the
sidebar, headings and buttons of the admin pages, in light and dark.
With [embedded sign-in](../auth-modes.md#embedded), the provider's own pages under
`/auth` use it too.

## What switching never does

- **Nothing is deleted.** Turned-off content is hidden and comes back when the
  feature does.
- **Nothing is published.** Turning a feature on makes no item more visible than
  its owner made it. Items return under the membership, blocks and moderation in
  effect when you turn it on.
- **Account basics stay.** Members can always manage their account, basic
  profile and picture, see their own uploads in Your media, set privacy, block,
  report, export their data and delete their account.
- **Library entitlements stay.** Turning the Library off and on keeps which
  accounts may use it. Choosing **Everyone** for Library access lets every account
  use it until you choose **Accounts an admin enables** again. Each account's own
  setting in **Admin → Users** is never changed.
- **Personas stay separate.** With Personas off nobody can post as a persona,
  but a Separate persona's existing posts keep the persona's name and never
  show who owns it.

See [privacy conventions](../conventions/privacy-and-visibility.md#site-features-never-change-an-audience)
for the full rules.

## Common setups

| Site | Turn on | Leave off |
| --- | --- | --- |
| A single wedding | Events, Library and collections, Favorites | Personas, Stories, Messaging, Activity feed, Explore, Personal galleries, Following, Interests |
| A family site with several weddings | As for a single wedding, with each wedding visible to **Selected attendees** | As for a single wedding |
| A community without Events | Everything except Events | Events |
| Events with member profiles | Events, Personal galleries, Following, Library and collections, Favorites, Comments, optionally Explore | Activity feed, Personas, Stories |

On a family site, guests see only the weddings they were added to. A guest of
one wedding cannot find another's name, photos, counts or guest list. The
Attendees directory, search, attendee pages and Library recipient choices show
only people who share an Event with the viewer. Someone invited to both
weddings finds the guests of both. Add hosts to their weddings’ guest lists
even when they are site administrators. They can still manage every Event.

The same setups from the command line, for example a single wedding:

```bash
php artisan ops:site-features --set=events=on --set=library=on --set=favorites=on \
  --set=personas=off --set=stories=off --set=chat=off --set=feed=off --set=explore=off \
  --set=galleries=off --set=following=off --set=interests=off
```

## When a change is not what you expected

- **Members still see the old menu.** It changes on their next page load. A page
  already open keeps its links, but anything it asks of a turned-off feature
  gets "not found".
- **A deployment changed nothing.** That is by design. Once a site has saved
  features, `.env` settings (`APP_PROFILE`, `MODULE_*`) no longer change them.
  `APP_PROFILE` only confirms which site a release is for.
- **An upload stopped.** If its destination's feature was turned off, the
  upload page pauses it. The files already sent stay private in Your media, and
  the uploader can keep them, pick another destination or remove them.
