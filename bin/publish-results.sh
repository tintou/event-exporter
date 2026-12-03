#!/bin/sh
# Updates all sites, commits the .ics files to the "results" branch and pushes it (served by GitHub Pages).
# Meant for a daily cron on your own server, e.g.: 0 3 * * * /path/to/bin/publish-results.sh
# The "results" branch is rewritten to a single commit on every change (force push).
# Env: PAGES_URL (required, public URL of the Pages site, e.g. https://user.github.io/repo),
#      RESULTS_BRANCH (default: results), RESULTS_REMOTE (default: origin).
set -eu

root=$(cd "$(dirname "$0")/.." && pwd)
branch=${RESULTS_BRANCH:-results}
remote=${RESULTS_REMOTE:-origin}
wt="$root/cache/results-worktree"

: "${PAGES_URL:?PAGES_URL is required}"
export PAGES_URL

status=0
php "$root/bin/update.php" --all || status=1

if [ ! -d "$wt" ]; then
    if git -C "$root" fetch "$remote" "$branch" 2>/dev/null; then
        git -C "$root" worktree add -B "$branch" "$wt" "$remote/$branch"
    else
        git -C "$root" worktree add --detach "$wt"
        git -C "$wt" checkout --orphan "$branch"
        git -C "$wt" rm -rfq --ignore-unmatch .
    fi
fi

cp "$root"/public/*.ics "$wt/"
# Only keep the images that the feeds still reference.
rm -rf "$wt/images"
mkdir "$wt/images"
for n in $(cat "$root"/public/*.ics | perl -0pe 's/\r?\n //g' | grep -oE 'images/[0-9a-f]{40}\.[a-z0-9]+' | sort -u); do
    cp "$root/public/$n" "$wt/images/"
done
{
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><title>Agendas</title></head><body>'
    echo '<h1>Agendas (iCalendar)</h1><ul>'
    for f in "$wt"/*.ics; do n=$(basename "$f"); echo "<li><a href=\"$n\">${n%.ics}</a></li>"; done
    echo '</ul></body></html>'
} > "$wt/index.html"
git -C "$wt" add -A -- '*.ics' index.html images
# The branch is generated data: keep a single commit so old images do not pile up in the history.
old=$(git -C "$wt" rev-parse -q --verify 'HEAD^{tree}' || true)
new=$(git -C "$wt" write-tree)
if [ "$old" != "$new" ]; then
    commit=$(git -C "$wt" commit-tree "$new" -m "Update calendars $(date -u +%Y-%m-%d)")
    git -C "$wt" reset -q --soft "$commit"
    git -C "$wt" push --force "$remote" "$branch"
fi

# Forget downloaded images that no feed references any more.
for f in "$root"/public/images/*; do
    n=$(basename "$f")
    if [ -e "$f" ] && [ ! -e "$wt/images/$n" ]; then
        rm -f "$f" "$root/cache/images/${n%.*}.json"
    fi
done

exit $status
