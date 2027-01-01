# <img src="public/assets/logo.svg" alt="" width="40" height="40" align="absmiddle"> Marquee-Plus

**Manage posters, backgrounds and episode thumbnails for one or two Plex servers.**
Switch between independent galleries, review a whole series at once and confirm
which changes to share. Each server can have its own owner, colors, logo,
language and import schedule.

[Quick start](#quick-start-docker-compose) · [Portainer upgrades](#portainer-updates-with-existing-data) · [Themes and logos](#themes-and-logos) · [Artwork tools](#artwork-tools) · [Release downloads](https://github.com/dynabo/Marquee-Plus/releases/latest)

Marquee-Plus is a community fork of [Marquee](https://github.com/jeremehancock/Marquee),
based on **2.20.0**. Run one container on Linux **AMD64** or **ARM64** using
`ghcr.io/dynabo/marquee-plus:latest`. The [release](https://github.com/dynabo/Marquee-Plus/releases/latest)
also includes Docker archives for offline installation and Compose files pinned to the tested build.

> [!IMPORTANT]
> **Upgrading an existing stack?** Change the image to
> `ghcr.io/dynabo/marquee-plus:latest` and set `PLEX_SERVER_URL_1` to the
> original first server address. Keep `PLEX_SERVER_URL_2`, the server order
> and your existing `/config` mount unchanged. Back up the entire mount first.

## What Marquee-Plus adds

### Themes and logos

Give each server a distinct look so you can tell at a glance which library you
are editing. Open **Settings → Appearance** on the active server.

1. Choose **Original**, **Ocean**, **Forest**, **Plum** or **Daylight** as a starting point.
2. Select the circle for the page background, panels or accent. Drag the marker
   in the gradient and move the hue slider, or enter a six-digit HEX code or
   individual RGB values. The preview updates as you edit.
3. Choose a logo for the header and browser tab. Upload a PNG, JPEG or WebP up
   to 2 MB and 2048 × 2048 pixels. A square image works best.
4. Select **Save settings**. Changing only the logo leaves all other settings
   untouched. If an upload fails, the message at the top explains why.
   Choose **Original** to reset colors and **Restore the original logo** to
   remove a custom logo. You can reset either one independently.

For French, choose **Settings → Language → Français** below **Site title**.
Plex titles, library names and custom server names stay as supplied.

### Two galleries, one dashboard

Select a server name in the top-right corner to switch galleries. The highlight
shows where your edits will go. Click the highlighted name to manage its Plex
connection, or open either server’s menu for **Gallery** and **Plex Connection**.

- **Separate owners.** Link each server with the Plex account that owns it. Leave
  `PLEX_SERVER_URL_2` empty to run a single server. Clearing it later hides the
  second gallery and preserves its data.
- **Independent libraries.** Each server has its own credentials, SQLite database,
  posters, settings, library exclusions and import schedule.
- **Side-by-side editing.** Open both galleries in separate tabs. The first keeps
  its original URLs and the second uses `/server-2/`. Each tab stays on its server.

### Choose how owners sign in

| `PLEX_LOGIN_REQUIRED` | How it works |
| --- | --- |
| `TRUE` (default) | Each browser signs in as the owner of the selected server. Sign in to both profiles in the same browser to share posters. |
| `FALSE` | Each owner links their server once. The saved connections are reused across browsers and container restarts. |

> [!WARNING]
> With `FALSE`, **anyone who can reach the app can edit both linked galleries**.
> Use this mode only on a trusted network.

### Review before sharing a poster

After a poster change or **Send to Plex**, Marquee-Plus checks the other imported
gallery for a unique match. A centered dialog shows the artwork, destination
title and library, and which way the copy will go. **Apply poster** updates the
other gallery and its Plex server. **Cancel** keeps the edit on the first server only.

- Matching uses media type and TMDB ID. Seasons must also have the same number,
  including season 0 for specials. If the source has no ID, movies and shows can
  match by exact title and year, and collections by exact title.
- Missing or ambiguous matches are skipped. Approval is valid once, expires after
  five minutes and becomes invalid if either poster or linked item changes.
- Imports, deletions and settings changes stay on their own server.

### Keep both galleries across upgrades

Both profiles live under one persistent `/config` mount. Marquee-Plus saves Plex
credentials one update at a time and reports failed writes. An optional startup
check can stop the app and scheduler before an empty or incorrect mount is used.

| Deployment | Compose file | Storage check |
| --- | --- | --- |
| New installation or standard Compose | [docker-compose.yml](docker-compose.yml) | Off by default. Link and import each server first. |
| Existing Portainer stack with an imported host directory | [docker-compose.portainer.yml](docker-compose.portainer.yml) | On by default. Set `MARQUEE_CONFIG_DIR` to the existing absolute host path. |

Before upgrading, stop the container and back up the entire mount. Keep the
original mount, server order, addresses, user IDs and login mode. The check
detects storage problems but cannot recover lost files.
[See the Portainer checklist](#portainer-updates-with-existing-data).

### Artwork tools

- **Wider gallery.** Desktop screens from 1280 pixels show eight posters per row.
  Short rows stay centered and smaller screens adapt to the available space.
  The highlighted **Clear search** link restores the current gallery. The larger
  artwork editor keeps its size when switching between image sources.
- **Series sets.** Search from a show, a linked season or **Related posters**.
  Compare the series cover and available season posters side by side, see which
  seasons are missing and apply the checked artwork in one step. A separate
  checkbox authorizes copying the selection to unique matches on the other server.
- **Custom series sets.** Combine uploaded files, image URLs and Plex artwork in
  a single review, or choose a complete set in **Find Posters**.
- **Backgrounds and episode thumbnails.** Change the landscape art for movies,
  shows and seasons. Edit episode thumbnails from a show or season and optionally
  copy them to the other server.
- **Scheduled imports.** Under **Settings → Auto-import**, select the media types,
  interval and scan hour for each server. Daily imports start at the chosen hour
  in UTC. The default is midnight UTC. Shorter intervals repeat
  around that hour. A six-hour interval anchored at 02:00 also runs at 08:00,
  14:00 and 20:00. Marquee imports titles that Plex has already indexed.

## Contents

- **Get started:** [Features](#features) ·
  [Quick start](#quick-start-docker-compose) ·
  [Unraid](#installing-on-unraid) ·
  [Moving from Posteria](#moving-from-posteria)
- **Use it:** [Usage](#usage) ·
  [Matching sets](#matching-sets) ·
  [Locking posters in Plex](#locking-posters-in-plex) ·
  [Configuration](#configuration) ·
  [Connecting to Plex](#connecting-to-plex) ·
  [Updating](#updating)
- **Look something up:** [FAQ](#faq) ·
  [Security](#security-considerations) ·
  [Development](#development)

## Features

Marquee-Plus also includes the core poster tools from [Marquee](https://github.com/jeremehancock/Marquee),
the [OpenSpec](https://github.com/Fission-AI/OpenSpec) rewrite of
[Posteria](https://github.com/jeremehancock/Posteria). Online search is powered
by [tvtime.dev](https://tvtime.dev).

**Posters**

- **Import from Plex:** pull the current poster for every Movie, TV Show, TV
  Season and Collection. Posters that haven't changed are skipped, which keeps
  the load on your server low. You can force a full refresh.
- **Change poster:** upload a file, paste a URL, choose from **Plex Posters**
  (what your own server already holds for the item), or search online with
  **Find Posters**.
- **View matching set:** when a Find Posters result belongs to a set, apply the
  whole set in one go: a show with its seasons, or a film collection with its
  films. [How matching sets work](#matching-sets).
- **Send to Plex** or **Fetch from Plex:** re-apply and lock the poster Marquee
  has stored, or pull in the one Plex has now.
- **Related posters:** see a show with all its seasons, or a film with the rest
  of its collection. [More about this](#related-posters).
- **Lock posters in Plex:** lock a whole library during an import without
  uploading anything, or have auto-import lock new arrivals.
  [How locking works](#locking-posters-in-plex).
- **Download**, view **Full screen**, or **Delete** (only for a poster that isn't
  linked to Plex; [see why](#faq)).

**Library**

- **Browse and sort:** view one type or **All** at once, with each poster tagged
  by type. Sort by title, release, or when it was added to Plex. Tap a sort
  button again to reverse it; each one remembers its direction. Set the install
  default under **Settings**.
- **Auto-import:** import on a schedule (every 1, 3, 6, 12 or 24 hours). Changing
  it needs no restart. Each server runs independently, on the hour in UTC.
  A missed scan waits until the next scheduled time. The existing media type
  selections and library exclusions apply separately to each server.
- **Manual imports** run in the background in Docker. Marquee counts the selected
  posters first, then shows the current title, processed and remaining totals,
  and separate counts for imports, unchanged posters and failures. Movie imports
  also show progress while reading collection membership. Open the failure or
  unchanged list during the import or afterwards, until the next run on that server.
- **Pause, resume or cancel** a manual import from **Import from Plex**, even
  after closing the browser. The current operation finishes first. Cancelling
  keeps completed changes. A paused import occupies that server’s import slot,
  so scheduled scans on it are skipped. The other server remains independent.
  After a container restart, start a new import with re-downloading disabled
  to skip unchanged posters.
- **Library exclusions:** hide chosen Plex libraries from Marquee and from every
  import. You select them from a list, so there are no names to mistype.
- **Orphan detection:** find and remove posters whose media is gone from Plex, or
  whose library is now excluded.

**App**

- **Sign in with Plex:** no token to find and none in your compose file. Only the
  account that owns your server is accepted.
- **Settings in the app:** change how Marquee behaves from a screen, with no
  restart.
- **Poster Wall:** a full-screen slideshow of your library for a spare monitor,
  TV or dashboard. It becomes a "now playing" board when someone is watching.
  Hide any movie or show you don't want on it, or a whole collection's movies at
  once. [More about this](#poster-wall).
- **Fast on desktop and phone:** search as you type, and swipe between categories
  on a phone. Every dialog works from the keyboard, and closing one puts you back
  where you were. If your system asks for reduced motion, movement is dropped and
  progress indicators stay.
- **Installable PWA:** add it to your phone or desktop home screen.

## Quick start (Docker Compose)

**1. Configure Marquee-Plus.** Download [docker-compose.yml](https://raw.githubusercontent.com/dynabo/Marquee-Plus/main/docker-compose.yml).
Compose uses the prebuilt image `ghcr.io/dynabo/marquee-plus:latest`
for Linux AMD64 and ARM64. Create a `.env` file alongside the Compose file
and replace the example address with your Plex server's address.

```dotenv
PLEX_SERVER_URL_1=http://192.168.1.10:32400
PLEX_LOGIN_REQUIRED=TRUE
PUID=1000
PGID=1000
TZ=Etc/UTC
```

Set `PLEX_LOGIN_REQUIRED=FALSE` for one-time setup on a trusted network.
Anyone with access to Marquee can then edit posters. Match `PUID` and `PGID`
to the host user that owns `./marquee/config` and keep this directory across
updates. It holds the Plex connection, settings and posters.

**Optional second server.** Add these lines to the same `.env` file and
use the updated Compose file. Keep each server in its own slot across updates.

```dotenv
PLEX_SERVER_NAME=Home
PLEX_SERVER_URL_2=http://192.168.1.11:32400
PLEX_SERVER_NAME_2=Family
```

**2. Start the container.**

```bash
docker compose up -d
```

**3. Open `http://<host>:1818` and link Plex** with the account that owns your server.

**4. Go to Import from Plex** to pull in your posters.

With two servers, select a server name at the top right and repeat steps 3 and 4 for each
one. The highlighted name opens its connection settings. Choose the respective owner's Plex account in the Plex sign-in window.
If Plex remembers the previous account, sign out of plex.tv before linking
the next owner. With `PLEX_LOGIN_REQUIRED=TRUE`, sign in to both in the same
browser to copy posters. With `FALSE`, anyone who can reach Marquee can
manage both linked servers.

Each server has its own import schedule, settings, gallery and Plex connection.
The first keeps its original paths. The second uses `/server-2/` in the browser,
`/config/data/server-2` and `/config/posters/server-2`. Clearing `PLEX_SERVER_URL_2`
hides the second server and preserves its data.

[See how sharing works](#review-before-sharing-a-poster) before sending artwork to both servers.

<details>
<summary><strong><code>docker compose</code> says "command not found"?</strong></summary>

Your system has the old, discontinued Compose v1 (`docker-compose`, with a
hyphen) instead of the current Compose v2 plugin. Compose v1 does not work with
recent Docker versions: it fails with `KeyError: 'ContainerConfig'` when it
recreates a container. Install the v2 plugin, then use `docker compose` as shown.

| System | What to do |
| --- | --- |
| Ubuntu and its derivatives | Run `dpkg -s docker-ce`. If it says the package is **not installed**, your Docker is Ubuntu's own (`docker.io`): run `sudo apt install docker-compose-v2`. If it shows package details, your Docker came from Docker's repository: run `sudo apt install docker-compose-plugin`. |
| Debian | Add Docker's repository as described in [Docker's Debian guide](https://docs.docker.com/engine/install/debian/), then run `sudo apt install docker-compose-plugin`. |
| Fedora, RHEL, CentOS and similar | `sudo dnf install docker-compose-plugin` (from Docker's repository) |
| Arch, Manjaro and similar | `sudo pacman -S docker-compose` (Arch's package is already v2, despite the name) |
| macOS and Windows | Docker Desktop includes Compose v2. Update Docker Desktop if `docker compose` is missing. |

For anything else, see Docker's
[Compose install guide](https://docs.docker.com/compose/install/), which also
covers installing the plugin by hand on any Linux system.

</details>

### Portainer updates with existing data

Keep one writable mount at `/config`. Its source is the **existing directory**
containing `data/`, `posters/` and `sessions/`, or the existing Docker volume.
Both servers use this single mount. Use the server name to switch galleries.
Hover over it or tap its arrow to open **Gallery** or **Plex Connection** directly.

Before replacing the container, check **Containers → Inspect → Mounts** for
the source of `/config`. Save the original volume name or absolute bind path,
PUID/PGID and Plex environment settings. Back up the entire mount with the
container stopped. Keep SQLite companion files with their database.

- For a standalone container, retain the original mapping in **Duplicate/Edit →
  Volumes**. Select **Bind** for an absolute host directory or **Volume** for
  an existing Docker volume. Use `/config` as the container path and allow writes.
- For a stack using an existing host directory, use
  [docker-compose.portainer.yml](docker-compose.portainer.yml). Set
  `MARQUEE_CONFIG_DIR` to the verified absolute host path. Retain the same
  `PLEX_SERVER_URL_1`, optional `PLEX_SERVER_URL_2` and login mode. The stack
  refuses to create a missing host path. The default Compose file still
  supports new installations and the original relative path.
- If the host directory is empty, do not reimport, replace the container or
  prune volumes. Check the original Docker host and older volumes. Look for
  `data/marquee.sqlite` and `data/plex-connection.json`, plus the same files
  under `data/server-2/`. Keep the contents of the connection files private.
  Reattach the complete original mount or restore a backup. A new image
  cannot read data outside its mounts.

**Optional startup check for already imported libraries.** Set
`MARQUEE_REQUIRE_EXISTING_DATA=TRUE` after every configured server has been linked and imported.
The Portainer stack above enables this by default. Marquee checks each configured
profile for a saved credential, a readable SQLite index, at least one linked
poster file and writable storage. Failure stops startup before the app or
scheduler opens an empty library. Inspect the container logs to identify
the affected server. To run the same check manually inside the container,
use `s6-setuidgid abc php /app/www/bin/check-storage.php`. The check makes no
requests to Plex and prints no credentials. Disable it for first-time setup,
adding an uninitialized server or intentionally reconnecting a disconnected server.

### What to back up

Back up the `/config` volume. It holds everything Marquee keeps:

| Folder | Contents |
| --- | --- |
| `/config/posters` | The poster images, grouped by category |
| `/config/data` | Your settings, Plex connection, titles hidden from the Poster Wall, SQLite database and logs |
| `/config/sessions` | Your signed-in sessions, so updating doesn't sign you out |

Your Plex token is in there too, so treat the backups as you would the token
itself.

## Installing on Unraid

The Unraid listing below is for upstream Marquee. To run Marquee-Plus, set the
container repository to `ghcr.io/dynabo/marquee-plus:latest` and add
the [fork settings](#configuration) you need.

Marquee is in the
[Unraid Community Apps Store](https://ca.unraid.net/apps/marquee-185eiy60zl7wo2).

1. Open the **Apps** tab, search for **Marquee**, and click **Install**.
2. Fill in **`PLEX_SERVER_URL_1`**, your Plex server's address (for example
   `http://192.168.1.10:32400`).
3. Once the container starts, open the web UI and sign in to Plex, as in the
   [Quick start](#quick-start-docker-compose).

The rest is filled in for you:

| Setting | Value |
| --- | --- |
| Web UI Port | `1818`, so Marquee opens at `http://<unraid-ip>:1818` |
| Config | `/mnt/user/appdata/marquee`, mapped to `/config`. Back this up with the rest of your appdata. |
| PUID / PGID | `99` / `100` (Unraid's `nobody` user and `users` group), under the advanced view |

**To update,** use **Check for Updates** on the Unraid **Docker** tab, then
**apply update** on Marquee.

**For help** with the Unraid listing itself, use its
[support thread](https://forums.unraid.net/topic/188012-support-ctrlaltd1337s-unraid-templates/).
The template was created
and is maintained by
[ctrlaltd1337ed](https://github.com/ctrlaltd1337ed/unraid-templates). Thank you!

## Moving from Posteria

There is no migration, and none is needed. Your posters come from Plex, not from
a Posteria export.

1. **Make sure Plex has the posters you want to keep.** Marquee imports whatever
   art is on your items in Plex right now. If Posteria holds a poster that Plex
   doesn't, apply it in Plex first.
2. **Retire Posteria.** Stop and remove its container. Keep its data volume for a
   while if you'd like a safety net; Marquee never reads it.
3. **Set up Marquee** with the [Quick start](#quick-start-docker-compose) or
   [on Unraid](#installing-on-unraid).
4. **Import from Plex,** once for each type you want. Marquee links every poster
   to the Plex item it belongs to.
5. **Optionally turn on auto-import** under **Settings**. Pick how often it runs
   and which types, so new media picks up posters on its own.

## Usage

1. **Import from Plex.** Choose a type, pick the libraries, and run the import.
   Marquee remembers which Plex item each poster belongs to. To stop Plex
   replacing these posters later, set **Plex poster lock** to **Lock** first; see
   [Locking posters in Plex](#locking-posters-in-plex).
2. **Change a poster.** Hover a poster (or tap it on a phone) and choose **Change
   poster**. You see your pick full screen and confirm before anything changes.
   Marquee then stores it, uploads it to Plex and locks it.
3. **Keep the two in sync.** **Send to Plex** re-applies Marquee's stored poster,
   for example after a Plex agent refresh. **Fetch from Plex** pulls Plex's
   current art into Marquee.
4. **Tidy up.** Open **Orphans** to remove posters whose media is no longer in
   Plex.

### Related posters

**Related posters** works from any member of a set, so a late season or a sequel
opens the whole set. It goes by how Plex groups them, not by title, so it
works even when the films share no words in their names.

- The set stays put as you switch tabs or change the sort. Sort by **Release** to
  see it in the order it came out.
- A film in more than one collection tells you which others it is in.
- A film in no collection falls back to a search for its title. If that finds only
  the film itself, the gallery offers a shorter search ("Jackass" for "Jackass:
  Best and Last") and says how many posters it would find. It never widens the
  search on its own.
- A collection that is missing a film your library holds gets the same offer.

### Plex backgrounds and episode thumbnails

For a movie, open **Change poster → Background**. For a show or season, open
**Change poster → Background and thumbnails**. Keep the initial selection to
edit the show or season background. Select an episode to edit its thumbnail.
The show lists episodes from all seasons, while a season lists only its own.

Choose **Upload**, **From URL**, **Plex Posters** or **Find Posters**. Preview
the landscape image (16:9 recommended) and confirm. When the second server
has a unique match, choose **Both servers**, **This server only** or **Cancel**.
Episode matches require the same series, season number and episode number.
Copying sends the same image to the second server after the first update
succeeds. Local poster files stay unchanged.

**Find Posters** uses available online artwork from Plex. To search TMDB directly
for backdrops and episode stills, set the optional container environment variable
`TMDB_READ_TOKEN` to a TMDB API read access token. This requires a linked TMDB ID.
For TV titles without TMDB results, the search sends the series title to TVmaze
and uses the season and episode numbers for stills. Source links appear in the
preview. Images can vary by provider and numbering scheme.

### Matching sets

For a TV series, choose **Change poster → Series sets** on the show or any linked
season, including in **Related posters** results. Choose a cover to review the
show and available seasons together. The search lists sets identified by the
artwork providers.

To assemble a set yourself, open **Upload**, **From URL** or **Plex Posters**,
select the show or season and preview an image. Choose **Add to set** for each
poster, mixing sources as needed. **Review set** lets you apply just the checked
rows. Switching artwork modes or closing the editor discards the draft.

With two servers, tick **Also apply selected posters** in the review to confirm
copying to the named server. Only unique matches are eligible. Each row reports
the copy result. Leaving the box empty updates only the current server.

Some posters in **Find Posters** are part of a set: one creator's matching artwork for
a whole show and its seasons, or a film collection and its films. Marquee can apply the
whole set in one go.

1. Open **Change poster → Find Posters** on any item in the show or collection, and tap
   a poster you like.
2. If it belongs to a set, choose **View matching set**. You see each item in your
   library that the set has a poster for, with its current poster beside the new one.
   Tap any poster to see it full screen. Nothing has changed yet.
3. Untick anything you want to leave alone, then press **Change posters** (the button
   says how many).

Each poster is stored, sent to Plex and locked, just like changing one yourself. They're
done one at a time, so keep the page open. **Stop** finishes the current one and leaves
the rest alone. If any fail, the others still go through, and **Retry failed** tries
just those again.

There's no single undo for a whole set. To go back, use **Plex Posters** on each item,
which usually still has the poster you had before.

#### How Marquee decides what to list

- **Films, shows and seasons** are matched by the ID Plex has for them, never by title,
  so a poster can't land on a different film with the same name.
- **More than one copy** of a film or show, such as HD and 4K, means each copy is
  listed with the name of its library.
- **Not in this set** lists the rest of the show or collection: items you have that the
  set has no poster for. They aren't changed.

#### Which collections are listed

Collections have no such ID, so Marquee looks at your Plex collections that hold films
from the set, and compares their names and films with it:

| Your Plex collection | Example, for an "Austin Powers Collection" set | What happens |
| --- | --- | --- |
| Has the same name as the set's | "Austin Powers" | Listed and ticked |
| Has a different name, and the set covers more than half of its films | "Austin Powers Trilogy" | Listed, but not ticked |
| Has a different name, and the set covers half of its films or fewer | "Will Ferrell" | Not listed |
| Is the one you opened the set from | Any name | Listed and ticked |

Capital letters, punctuation and the word "Collection" at the end of a name don't
matter. The films counted are the ones from your last import.

### Poster Wall

The wall shows your library as a full-screen slideshow. When someone is watching,
it switches to the poster of what each person is streaming, with a *Currently
Streaming* banner, the media details and the Plex user.

- It cycles when more than one stream is active.
- Live TV gets a placeholder, and music is ignored.
- It needs no sign-in, so you can point a monitor or TV straight at `/wall`, or
  embed it in a dashboard. The banner stays readable down to a small tile. See
  [Security considerations](#security-considerations) for what that exposes.

#### Keeping something off the wall

- **One movie or show:** choose **Hide from wall** on its poster.
- **A whole collection:** choose **Hide all from wall** on the collection's poster.
  Movies added to the collection later aren't hidden until you choose it again.
- **Putting titles back:** choose **Show on wall** on the poster, or select titles under
  **Poster Wall** in **Settings** and save.

Hidden titles are left out of the slideshow and *Currently Streaming*. Nothing else
changes: they are still imported, searched and edited as usual. They stay hidden if they
are renamed, and also if they are removed and re-added, as long as Plex has matched them
to TMDB.

A wall that is already running can take about five minutes to catch up. Reload it to see
the change straight away.

### Locking posters in Plex

Plex can replace a poster when it refreshes an item's metadata. Locking the
poster stops that.

- Posters you **change in Marquee** or send with **Send to Plex** are always
  locked.
- **Imported** posters are not locked unless you ask.

Locking changes only that setting in Plex. Nothing is uploaded, and the poster
stays the same in both Plex and Marquee.

There are two ways to lock imported posters, and **they work differently on
purpose**:

| | **Import from Plex** (manual) | **Auto-import setting** |
| --- | --- | --- |
| Where | **Plex poster lock** on the import screen: Leave as is, Lock or Unlock | **Lock imported posters in Plex** under Settings, Auto-import |
| What it locks | **Every** item in the libraries you picked, including posters that haven't changed | **Only** the posters a scheduled run downloaded: new items, and posters that changed in Plex |
| When | Once, when you run that import | On every scheduled run while the setting is on |
| Can it unlock? | Yes: choose **Unlock** | No. Turning the setting off stops new locks but unlocks nothing |

**To cover everything,** run one manual import of your libraries with **Lock**
chosen, then let auto-import handle new arrivals. Turning on the auto-import
setting does **not** lock the posters you already have, because to a scheduled
run they haven't changed.

**To undo it,** run a manual import of the same libraries with **Unlock** chosen.
Plex is then free to choose artwork for those items again.

> **Unlock also unlocks posters you applied through Marquee.** Plex keeps one lock
> per poster and doesn't record who set it, so a later metadata refresh can
> replace those too. Marquee still has its copies: use **Send to Plex** on any you
> want locked again.

<details>
<summary><strong>Why the two differ, an example, and what the import reports</strong></summary>

**Why they differ.** A manual import is you asking for something right now, so it
covers everything you picked. Auto-import runs on a timer, so it only touches
what changed. That keeps a quiet run from sending Plex anything at all, and a
poster you unlocked yourself in Plex stays unlocked until it actually changes.

**An example,** with the auto-import setting on:

| Day | What happens | Result |
| --- | --- | --- |
| 1 | You import Movies by hand with **Lock** chosen | Every movie in the library is locked |
| 2 | A new movie arrives and a scheduled run imports it | That movie is locked |
| 5 | You unlock one movie's poster in Plex | It stays unlocked: auto-import leaves unchanged posters alone |
| 9 | Plex gives that movie a new poster | The next scheduled run downloads it and locks it |

**What the import reports.** The summary says how many posters were locked or
unlocked, and how many Plex refused, if any. A refused lock doesn't stop or undo
the import. An item that fails to import is never locked or unlocked, so Marquee
never freezes a poster it doesn't have a copy of.

**It never repeats by itself.** The import screen goes back to **Leave as is**
each time, so a later import never locks or unlocks anything unless you choose it
again.

</details>

## Configuration

Use **Settings** for everyday preferences. The following options are configured at deployment.

| Variable | Description | Default |
| --- | --- | --- |
| `PLEX_SERVER_URL_1` | **Required.** Your Plex server's address, e.g. `http://10.0.0.5:32400`. Read on every start, so changing it is a compose edit and `docker compose up -d`. [Why it isn't a setting](#connecting-to-plex) | _(unset)_ |
| `PLEX_SERVER_URL_2` | Optional second Plex address. Enables the server selector. | _(unset)_ |
| `PLEX_SERVER_NAME` and `PLEX_SERVER_NAME_2` | Fallback labels until the Plex names are available. | Server 1 and Server 2 |
| `PLEX_LOGIN_REQUIRED` | In this fork, `TRUE` requires each browser to sign in as the Plex server owner. `FALSE` lets browsers manage posters using the persistent connection after the owner links the server once. Recreate the service to apply changes. | `TRUE` |
| `MARQUEE_CONFIG_DIR` | Host directory mounted at `/config`. The Portainer template requires an existing absolute path. | `./marquee/config` in standard Compose |
| `MARQUEE_REQUIRE_EXISTING_DATA` | Check each configured server for a saved credential, readable SQLite index, a linked poster on disk and writable storage. Leave off during initial setup. | `FALSE` in standard Compose, `TRUE` in the Portainer template |
| `PUID` / `PGID` | User and group IDs that own the `/config` volume | `1000` in the supplied Compose files |
| `TZ` | Timezone (e.g. `America/New_York`) | `Etc/UTC` |
| `SESSION_DIR` | Where sessions are stored. The default survives container updates. Point it at `/tmp` if your `/config` is a network share whose file locking misbehaves; sessions then last only until the container is recreated. | `/config/sessions` |

There are no credentials to set. You sign in to Plex.

> **Already have a compose file full of variables?** Nothing is broken. Marquee
> imported them into its own settings the first time it started, and that is what
> it reads now, so editing one of them no longer has any effect. The Settings
> screen lists every variable it no longer reads so you can delete them.
> Recreating the container clears the notice.

**Setting up a new install from its compose file** is still possible, which is
useful for a template you deploy more than once. See
[docs/configuration.md](docs/configuration.md) for every variable and when it
applies.

### Settings

Open **Settings** from the **⋯** menu in the header, or the actions menu on a
phone. Changes apply on the next page you load, with no restart.

| Group | What you can change |
| --- | --- |
| Presentation | Site title, interface language, posters per page, default sort, whether leading articles are ignored when sorting, maximum upload size (in MB) |
| Appearance | Color presets, page and panel backgrounds, accent color, header logo and favicon |
| Plex | Connect and request timeouts, whether Kometa's `Overlay` label is removed when a poster is sent |
| Auto-import | Schedule, start hour, media types and whether to lock imported posters in Plex |
| Session | How long you stay signed in, in whole days |
| Updates | Whether to check GitHub for a newer release |
| Libraries | Which Plex libraries to exclude |

**Auto-import is the one exception:** changes apply from the next scheduled run.
Marquee checks once an hour whether a run is due.

**Excluded libraries** are invisible to the whole of Marquee. They aren't offered
for import, nothing is imported from them, and posters already imported from them
turn up as orphans. If an excluded library is no longer on your server (renamed,
removed, or the server isn't answering), Marquee keeps the exclusion and lists it
separately, where you can clear it.

### Signing in

**Marquee requires Plex login by default.** Use the Plex account that owns your
server. Marquee has no separate user accounts or roles.

On a trusted network, set `PLEX_LOGIN_REQUIRED: "FALSE"` and run
`docker compose up -d` to recreate the service. In a new installation, open
Marquee and approve the connection once with the Plex server owner's account.
Marquee keeps the connection in `/config` across container restarts and reuses a
connection already saved there. Anyone who can reach Marquee in this mode can
edit posters and send changes to Plex.

plex.tv is only needed when you sign in. After that Marquee trusts its own session
and talks to your Plex server directly, so a plex.tv outage can't lock you out of
an install you're already signed in to.

The header shows the **connection status:** your Plex server's name with a green
dot, or "Not connected" with an amber one. Select it to open the Plex Connection
screen.

With Plex login enabled, you can log out or disconnect Plex:

| | What it does | Scheduled imports |
| --- | --- | --- |
| **Log out** | Ends this browser's session. Plex stays connected. | keep running |
| **Disconnect** | Forgets the Plex connection. Marquee stops working until someone signs in again. | **stop** |

To fully revoke Marquee's access, disconnect here *and* remove Marquee from
**Authorized Devices** in your Plex account settings.

With Plex login disabled, the owner can renew a revoked credential with
**Reconnect to Plex** on the Plex Connection screen. To disconnect the stored
connection, set `PLEX_LOGIN_REQUIRED` to `TRUE`, recreate the service, and sign in.

### Connecting to Plex

Marquee does nothing without Plex, so every page leads to the **Plex Connection**
screen until you connect.

1. Set `PLEX_SERVER_URL_1` to your server's address and start Marquee.
2. Open Marquee. You land on **Plex Connection**, which is also the sign-in
   screen.
3. Choose **Sign in with Plex**, then sign in and approve Marquee in the popup.
   **Use the account that owns the server.** Any other account is refused,
   including one your server is shared with.
4. The popup closes and Marquee takes you to your gallery.

This works behind a reverse proxy with no extra setup. To disconnect, or to move
to a different Plex account, use **Disconnect from Plex** on the same screen.

**If sign-in is refused,** the message says which of two things to fix. If Marquee
couldn't reach your Plex server, the address is wrong rather than your account:
check `PLEX_SERVER_URL_1` and that Plex is running.

<details>
<summary><strong>Why is the Plex address not on the Settings screen?</strong></summary>

Because it decides *who gets in*. Marquee admits the account that owns the server
at that address, so setting the address is really a statement about which server
is yours. Setting an environment variable takes access to the machine running
Marquee, which is the same access you needed to install it.

If the address could be typed into a browser instead, the first stranger to find
an unconfigured install could point it at their own server and become its owner.

</details>

<details>
<summary><strong>Why are shared Plex accounts refused?</strong></summary>

Plex would stop a shared account changing your artwork, but deleting a poster in
Marquee is a local action Plex has no say over, and a poster you never sent to
Plex has no copy to restore. Rather than rely on Plex to limit an account it only
partly limits, Marquee does not accept one.

</details>

<details>
<summary><strong>Where is the Plex token stored?</strong></summary>

In `/config/data/plex-connection.json`, readable only by its owner (`0600`). It is
kept out of `marquee.sqlite` on purpose, so deleting the database is still a safe
reset that costs only cached data. Treat backups of `/config` as you would the
token itself.

</details>

## Updating

Pull the latest image and recreate the container.

```bash
docker compose pull
docker compose up -d
```

With the update check turned on under **Settings**, Marquee shows a note in the
footer when a newer release is available.

### Upgrade notes

Open the one for the version you're coming from. Your posters and settings carry
over in every case.

<details>
<summary><strong>From 2.15.1 or earlier: new base image</strong></summary>

Marquee now builds on the official PHP image instead of a LinuxServer one. Your
settings, posters, sessions, `PUID`/`PGID` and `TZ` carry over unchanged. Three
things are different:

- The web server's and PHP's own logs are in the container log
  (`docker logs marquee`) rather than `/config/log`. Marquee's logs stay in
  `/config/data`.
- The nginx configuration is part of the image. Edits you made under
  `/config/nginx` are no longer read.
- `/config/nginx`, `/config/php`, `/config/keys`, `/config/log` and `/config/www`
  were created by the old image and are no longer used. Marquee leaves them alone;
  you can delete them.

</details>

<details>
<summary><strong>From 2.0.x: <code>AUTH_*</code> variables are no longer used</strong></summary>

`AUTH_USERNAME`, `AUTH_PASSWORD` and `AUTH_BYPASS` are no longer used. Your Plex
connection and scheduled imports carry over untouched; only the way you sign in
changes.

If you were running with `AUTH_BYPASS: "true"`, Marquee will now ask you to sign
in. The Poster Wall is unaffected and still runs unattended.

Delete the three variables from your compose file and run `docker compose up -d`.
The Plex Connection screen reminds you while any of them are still set.

</details>

<details>
<summary><strong>From a version that used <code>PLEX_TOKEN</code></strong></summary>

`PLEX_TOKEN` is no longer read. Signing in to Plex from the app replaced it.

1. On first start you'll land on the Plex Connection screen. Sign in there.
2. Delete `PLEX_TOKEN` from your `docker-compose.yml`.
3. Run `docker compose up -d`. Recreating the container is what clears the notice;
   `docker compose restart` is not enough, because the environment is only read
   when the container is created.

Leaving the variable set changes nothing else: it is never used to reach Plex.
Your posters, their links to Plex items and your scheduled auto-import all carry
on once you have signed in.

</details>

### Pinning a Docker build

Use the `sha-` tag from a published Marquee-Plus build to pin a specific image,
or use `ghcr.io/dynabo/marquee-plus:latest` for the latest published build.
Keep the same `/config` mount and environment settings when switching builds.
If the package is private, authenticate Docker or Portainer with a GitHub account
that can read the package before pulling the image.

## FAQ

Select a question to open its answer.

### Plex and your library

<details>
<summary><strong>Does Marquee change my Plex library?</strong></summary>

Only when you ask it to. When you change a poster or use **Send to Plex**, Marquee
uploads that image to the item in Plex and locks it. It also locks or unlocks
posters when you choose that during an import, or when the auto-import lock
setting is on; see [Locking posters in Plex](#locking-posters-in-plex). An
ordinary import with neither changes nothing in Plex.

</details>

<details>
<summary><strong>Is Marquee a backup of my Plex posters?</strong></summary>

No. Plex is the source of truth: importing pulls the current poster from Plex and
overwrites what Marquee had for that item. Keep your own backups of anything you
can't recreate. (Only posters that changed in Plex are downloaded again, so
re-imports are cheap.)

</details>

<details>
<summary><strong>I fixed a wrong match in Plex. Do I need to do anything in Marquee?</strong></summary>

Just run an import. After Plex's **Fix Match**, the item is a different movie or
show, and the next import catches Marquee up: it corrects the title, renames the
file so it sorts properly, and updates the details behind **Find Posters**. This
happens even if the artwork didn't change, so a poster you'd already customised
and locked is fixed up too.

</details>

<details>
<summary><strong>Something's wrong with my posters. Can I start over?</strong></summary>

Usually you don't need to:

- **A poster is stale or wrong:** run the import again with **Re-download unchanged
  posters** checked. That pulls fresh art from Plex for every item you select,
  overwriting whatever Marquee is holding.
- **Posters are left behind** by media you removed or a library you excluded: use
  **Orphans**.

If you really want a clean slate:

1. Stop the container. This has to come first.
2. Delete `posters/` and `data/marquee.sqlite*` from your `/config` volume. The `*`
   matters: it catches the database's companion files, which otherwise survive and
   leave you half reset.
3. Start the container and run an import. Marquee rebuilds both.

**What that costs:** every poster you'd applied to Plex comes back, because Plex has
it and Marquee locked it there. Anything that only existed in Marquee (art you
uploaded but never sent) is gone. Your settings and Plex connection are untouched.
Auto-import forgets when it last ran, so it runs one extra time.

**Titles hidden from the Poster Wall stay hidden,** whether you delete both or only the
database. They are kept separately, in `data/wall-hidden.json`. Delete that file as well
if you want everything back on the wall.

</details>

### Orphans and deleting

<details>
<summary><strong>What is orphan detection?</strong></summary>

It finds posters in Marquee that are no longer linked to any media in Plex, usually
because you removed that content or excluded its library. Replacing a poster with
your own image doesn't break the link, so customised posters are checked like any
other. Deleting an orphan removes the stored poster and its link; it never touches
anything in Plex.

</details>

<details>
<summary><strong>Why can't I delete a poster from the gallery?</strong></summary>

Because it would come back: the next import would find a Plex item with no poster in
Marquee and fetch one. If the media is gone from Plex, the poster becomes an orphan
and you remove it from **Orphans**.

The gallery offers **Delete** only on a poster that isn't linked to any Plex item,
such as an image placed in the posters folder by hand, because nothing would ever
bring that one back.

</details>

<details>
<summary><strong>I excluded a library I'd already imported. What happens to its posters?</strong></summary>

They become orphans. You can review them on the **Orphans** screen and delete the
ones you don't want. Marquee never deletes them on its own.

If you change your mind, deselect the library under **Settings** and its posters go
back to normal, with no restart. Anything you already deleted comes back with a
fresh import.

</details>

### Finding posters

<details>
<summary><strong>What's the difference between "Plex Posters" and "Find Posters"?</strong></summary>

**Plex Posters** shows what your own server already has for that item. **Find
Posters** searches the internet for something new, using
[tvtime.dev](https://tvtime.dev), an online poster search service.

</details>

<details>
<summary><strong>Why is "Find Posters" split into sections?</strong></summary>

Each section is one of the services the search draws from, with a count of what it
returned. They're good at different things:

| Service | Good for |
| --- | --- |
| TMDB | The most language variants |
| TVDB | A show's own artwork |
| fanart.tv | Textless artwork |
| TVmaze | Seasons, where it often has an image none of the others do. It only covers television, so it never appears on a movie or a collection. |
| Mediux | Posters made by its own community of artists, often as matching sets |

The sections are always in the same order, and results within each are ranked
best-first. A service that returned nothing is left out.

</details>

<details>
<summary><strong>What's the small link in the corner of each result?</strong></summary>

It opens that service's own page for the show, season or film (on Mediux, the set the
poster belongs to), so you can see the artwork in context before you commit to it. It
opens in a new tab and doesn't choose the poster. The same link appears under the
full-screen preview, reading "View on TMDB" and so on.

For most services this is a convenience. For some it's required: TVmaze licenses its
artwork under CC BY-SA, which asks that Marquee link back wherever it shows the
image.

</details>

<details>
<summary><strong>Why do some posters name a person in the preview?</strong></summary>

That's who made the poster. Mediux asks for its artists to be named, so opening a
Mediux poster full screen shows its creator before you choose it. A matching set
names its creator at the top.

</details>

<details>
<summary><strong>I want a poster back that I used to have</strong></summary>

Use **Plex Posters**. Plex keeps every poster ever uploaded to an item, so one you
applied months ago is still on your server even if it's long gone from Marquee and no
poster search would turn it up again.

- **Your uploads** come first, and the one Plex is using now is marked. Pick one and
  Marquee stores it, points Plex at it and locks it, without uploading a duplicate.
- **Offered by Plex** is everything else Plex has for that item. Some of it is already
  on your server (what its metadata agent downloaded, a `poster.jpg` beside the media,
  an image pulled from the video), and some Plex would fetch on demand. Marquee only
  uploads when it has to.

This group overlaps Find Posters, but neither replaces the other. Plex also offers IMDb
and Gracenote artwork, which the poster search doesn't carry, and everything Plex lists
is tied to that exact item with no title matching involved.

</details>

<details>
<summary><strong>A poster I picked was "too large"</strong></summary>

Some artwork, on Mediux especially, is uploaded at very high quality. Raise **Maximum
upload size** in Settings and pick it again.

</details>

<details>
<summary><strong>"Find Posters" isn't returning many results for my library</strong></summary>

Find Posters is most accurate when Plex has matched an item to a known title, because
Marquee can then ask for that exact movie or show. Without a match it searches by name,
and similarly named titles can crowd out the one you wanted.

- **One stubborn item:** correcting its match in Plex is usually enough.
- **Collections, personal media (such as home videos) and unmatched items:** that's
  simply how it works, and there's nothing to fix.
- **A whole library:** the likely cause is its metadata agent. Libraries created on
  older versions of Plex keep the agent they were built with, even after Plex is
  upgraded, and the older agents don't give Marquee what it needs to identify a title.
  Switching the library to one of Plex's current agents fixes it from then on.

**Before you switch agents,** know that Plex re-scans the library afterwards, and that
can change artwork and matches you'd corrected by hand:

- Posters you applied through Marquee, and imported posters you chose to lock, stay as
  they are (see [Locking posters in Plex](#locking-posters-in-plex)).
- Any other imported poster is unlocked, so Plex can replace it. Marquee still has its
  copy: use **Send to Plex** to put it back, and do that **before your next import**,
  because importing pulls in whatever artwork Plex has at that moment.
- If an import already overwrote Marquee's copy, check **Plex Posters**. The previous
  artwork is often still on your server.

If Find Posters already works well for you, there's nothing here you need to do.

</details>

### Matching set problems

<details>
<summary><strong>Why is something missing from a matching set?</strong></summary>

- **It's under "Not in this set":** the set has no poster for it.
- **It's a film, show or season that isn't listed at all:** Plex may not have identified
  it. Check that it's matched in Plex, then run an import so Marquee picks that up.
- **It's a collection:** if its name is different from the set's, it's only listed when
  the set covers more than half of its films. To change it anyway, open the set from the
  collection itself. [How collections are chosen](#which-collections-are-listed).
- **It's in a library you've excluded.**

</details>

<details>
<summary><strong>Why is there no "View matching set" button?</strong></summary>

Not every poster belongs to a set. There's also no button when the set is only for the
one film you're looking at, unless you have that film more than once, such as in HD
and 4K.

</details>

### On a phone

<details>
<summary><strong>Does it work on mobile?</strong></summary>

Yes. Marquee is responsive and installable as a PWA.

- Tap a poster for a full-size action sheet.
- Importing, orphans, settings and your Plex connection are behind the **⋯** Actions
  menu, and open as trays over the gallery.
- Search and sort stay pinned to the top while you scroll.
- Tap the bottom tab bar or swipe the grid sideways to move between categories. The swipe
  follows your thumb, so you can change your mind by sliding back, and it resists when
  there is no category further along.

</details>

## Security considerations

> [!IMPORTANT]
> **Security update, October 22, 2026: please update to 2.15.1 or later.**
> Earlier versions run PHP 8.4.16, which is vulnerable to CVE-2026-109618 and
> CVE-2026-109619 ("PHP2Shell"), critical flaws that allow remote code
> execution without logging in. 2.15.1 moved to PHP 8.5.12, and later releases
> build on the official PHP image, so each new release carries the newest PHP
> security fixes. See [Updating](#updating) to rebuild this fork.

By default, only the Plex server owner can sign in to Marquee. Every browser
with access acts with your stored Plex connection and can overwrite or delete
artwork. Use `PLEX_LOGIN_REQUIRED: "FALSE"` only where everyone who can reach the
app may edit your posters.

**What you should do**

- **Prefer a VPN over opening a port to the internet.**
  <a href="https://www.tailscale.com/" target="_blank" rel="noopener">Tailscale™</a> or a
  similar solution keeps Marquee off the public internet entirely.
- **Use HTTPS** (behind a reverse proxy) if you do expose it.
- **Decide whether `/wall` should be reachable.** The Poster Wall needs no sign-in, by
  design. Anyone who can reach it sees your Movie and TV Show posters and what is
  playing now. Season and Collection art is not served there, nor is the poster of a title
  you have hidden from the wall, and nothing on the wall can change anything. If that is
  more than you want, do not expose `/wall`.
- **Back up `/config` regularly,** and treat the backups as you would your Plex token,
  which is in there. An import can rebuild everything Plex already has, but not art you
  uploaded and never sent there.

**What Marquee does for you**

<details>
<summary><strong>Session cookie</strong></summary>

The cookie is `HttpOnly` and `SameSite=Lax`, and signing in issues a fresh session
identifier. It is deliberately *not* marked `Secure`: Marquee is normally reached over
plain HTTP on a LAN, and a `Secure` cookie is never sent over HTTP, so marking it would
stop those installs signing in at all.

</details>

<details>
<summary><strong>Protection against forged requests</strong></summary>

Every action that changes something carries a token proving the request came from a page
Marquee rendered. `SameSite=Lax` stops another *site* driving your session, but "site"
ignores the port, so every other container on the same address counts as the same site.
The token is what stops one of them acting as you.

</details>

<details>
<summary><strong>Poster URLs are fetched only from the public internet</strong></summary>

When you change a poster by pasting an address, or by applying a **Find Posters** result,
Marquee resolves the address first. It refuses anything private, loopback or link-local, at
every redirect, and allows ports 80 and 443 only. Without that, anyone who got hold of a
signed-in session could use the feature to probe your network from inside it.

This does not affect reaching your own Plex server: `PLEX_SERVER_URL_1` is normally a private
address and is deliberately exempt.

</details>

<details>
<summary><strong>Rate limiting on an internet-facing install</strong></summary>

Starting a sign-in is the one route that can be reached without a session and calls
plex.tv. Marquee's nginx limits how often it can be requested
([`marquee.conf`](docker/root/etc/nginx/http.d/marquee.conf)). That configuration is part of
the image, so every install runs the current one after updating, with nothing to copy by
hand. If Marquee sits behind Cloudflare, Traefik or Nginx Proxy Manager, their rate limiting
is better placed than this one and worth using instead.

</details>

## Development

Requires PHP 8.5+ and Composer.

```bash
composer install

composer test          # PHPUnit
composer stan          # PHPStan (level 10, max)
composer cs            # PHP-CS-Fixer (dry-run)
composer cs:fix        # PHP-CS-Fixer (apply)

# Run locally on http://localhost:8080
php -S localhost:8080 -t public public/index.php
```

| Guide | Covers |
| --- | --- |
| [`docs/development-workflow.md`](docs/development-workflow.md) | The VSCodium + Claude Code + OpenSpec setup and the `dev`/`main` branch flow |
| [`docs/docker.md`](docs/docker.md) | How the image sets the PHP version, and how to smoke-test a Dockerfile change locally |
| [`docs/testing.md`](docs/testing.md) | Checking the live Plex round-trip (poster locking and the Kometa label), including the [`scripts/marquee-plex-test.py`](scripts/marquee-plex-test.py) tester |

### Tech stack

- **PHP 8.5+**, Composer, PSR-4 autoloading, `strict_types` throughout
- **[Slim 4](https://www.slimframework.com/)** (PSR-7 / PSR-15) with **PHP-DI**
- **Twig** server-rendered templates + **Alpine.js** (no build step)
- **Guzzle** for outbound HTTP, **SQLite** (PDO) for metadata, **Monolog** for logs
- **Docker**: the official PHP image (`php:8.5-fpm-alpine`) with nginx, s6-overlay and cron
- Quality gates: **PHPUnit**, **PHPStan** (level 10, max), **PHP-CS-Fixer**, GitHub Actions

### Spec-driven development with OpenSpec

Every capability is specified before it is built. Specs and change proposals live
under `openspec/`.

```bash
openspec list                 # active changes
openspec validate <change>    # validate a change
openspec archive <change>     # fold an implemented change into the specs
```

## License

[MIT](LICENSE)

## Acknowledgements

Marquee is a rewrite of [Posteria](https://github.com/jeremehancock/Posteria).

**Find Posters** is served by [tvtime.dev](https://tvtime.dev), an online
poster search service.

The [Unraid Community Apps](https://ca.unraid.net/apps/marquee-185eiy60zl7wo2)
listing was created and is maintained by
[ctrlaltd1337ed](https://github.com/ctrlaltd1337ed). Thank you for bringing
Marquee to Unraid users.

## Support upstream Marquee

Marquee is free and self-hosted, and it stays that way. If it has been useful to you, you
can help keep it maintained at [getmarquee.now/#support](https://getmarquee.now/#support),
or from **Support Development** behind the **⋯** menu in the app.

For upstream Marquee,
[ideas](https://github.com/jeremehancock/Marquee/issues/new?template=feature_request.yml) and
[bug reports](https://github.com/jeremehancock/Marquee/issues/new?template=bug_report.yml)
are just as welcome.

[![Buy Me A Coffee](https://cdn.buymeacoffee.com/buttons/v2/default-yellow.png)](https://www.buymeacoffee.com/jeremehancock)

## AI Disclosure

This project was created with the help of AI.
