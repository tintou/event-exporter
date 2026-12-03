# event-exporter

PHP scripts that turn the event agendas of several French municipal websites into public iCalendar (`.ics`) files.

| Site | Source | Notes |
|---|---|---|
| `ville-bondoufle.fr` | WordPress REST + per-page ICS form | all-day events (site times are placeholders) |
| `grandparissud.fr` | WordPress REST + per-event `/ical/` | feed is capped at 50, so each event is fetched; first run ~5 min |
| `valessonne.fr` | public JSON API (`api.valessonne.fr`) | times in UTC |
| `evrycourcouronnes.fr` | RSS feed `/evenements/feed/` | `Europe/Paris` timezone; descriptions are excerpts |
| `ville-lisses.fr` | WordPress REST + HTML date block | times only for single-day events |

## Requirements

- PHP 8.x CLI with the `curl`, `dom`, `mbstring`, `simplexml` and `json` extensions (no Composer packages)
- `git` and a POSIX `sh`, for `bin/publish-results.sh`
- Python 3 with `importer/requirements.txt`, for the Mobilizon import
- `cron` (or any scheduler) to run the scripts periodically

## CLI usage

```sh
php <site>/export.php [out.ics] [--all]
```

Besides the basics, events carry `STATUS`, `CLASS`, `LAST-MODIFIED`, `X-ALT-DESC` (HTML), `ATTACH` (image) and `GEO` when known, for [event-parser](https://github.com/dindy/event-parser). Street addresses without coordinates are geocoded with Nominatim (house-number matches only, cached in `cache/geocode.json`); helpers are in `lib/ics.php`.

`--all` (grandparissud, lisses only) also keeps past events. Default output is `events.ics` in the site folder.

## Update script

`php bin/update.php [<site>|--all]` does the same job from the command line (per-site lock, cache in `cache/`, atomic write to `public/<site>.ics`). With no argument it updates all sites. Example crontab: `0 * * * * php /path/to/bin/update.php`.

For grandparissud.fr, the first run fills the cache and takes several minutes.

## GitHub Pages

`bin/publish-results.sh` runs `php bin/update.php --all`, commits the resulting `.ics` files (and an index page) to a `results` branch and pushes it. Serve that branch with GitHub Pages (Settings → Pages → Source: Deploy from a branch → `results`); the feeds are then at `https://<user>.github.io/<repo>/<site>.ics`.

Some source websites block GitHub's runners, including for their images. With `PAGES_URL` set, `bin/update.php` therefore copies every event image to `public/images/<sha1 of the URL>.<ext>` (re-checked with ETag / Last-Modified, so unchanged images are not downloaded again) and points the feeds' `ATTACH` at `$PAGES_URL/images/…`. The publish script commits those files to the `results` branch under `images/`, dropping the ones no feed references any more. Images take space on the Pages site (limit: 1 GB). The `results` branch is rewritten to a single commit (force push) whenever something changes, so old images don't accumulate in its history, and unreferenced images are also deleted from the server's `public/images` and `cache/images`.

Run it daily from your server's crontab: `0 3 * * * PAGES_URL=https://<user>.github.io/<repo> /path/to/bin/publish-results.sh` (`PAGES_URL` is required by the script). The server needs push access to the repository (e.g. an SSH deploy key with write permission). `RESULTS_BRANCH` and `RESULTS_REMOTE` override the defaults (`results`, `origin`). The first run creates the branch.

## Import into Mobilizon

`importer/import_events.py` is a Python port of the ICS automation of [event-parser](event-parser/README.md): it parses the feeds, and creates or updates the events of a Mobilizon group through the GraphQL API. Events are matched by ICS `UID`, only new or modified ones (content hash, plus the image ETag) are sent, and past events are skipped. If the saved state is lost, existing events of the group are matched by title and start time to avoid duplicates. Unlike event-parser, it does not fetch the event web pages: it relies on what the feeds contain.

```sh
pip install -r importer/requirements.txt
python importer/import_events.py --dry-run public/*.ics     # parse only, no login
MBZ_EMAIL=… MBZ_PASSWORD=… python importer/import_events.py --state state.json public/*.ics
```

`.github/workflows/import.yml` runs it when GitHub Pages has built the `results` branch (or manually), with the state kept in the Actions cache. Add all of these as repository secrets (Settings → Secrets and variables → Actions); every one is required, and secrets are masked in the logs:

- `MBZ_URL`: base URL of the Mobilizon instance
- `MBZ_EMAIL` and `MBZ_PASSWORD`: the account used to log in through the API (it must be a member of the group)
- `MBZ_GROUP`: username of the target group
- `MBZ_ACTOR`: username of the identity used as organizer
