#!/usr/bin/env bash
# Runs ON THE cPANEL SERVER from a cPanel cron job, every minute or two.
# The server checks GitHub for a new commit on main; nothing outside connects to the server.
# If there is one, it fast-forwards the project folder and runs deploy/server-deploy.sh,
# which records the live commit in public/deployed.txt.
#
# cPanel > Cron Jobs, command (see DEPLOY.md):
#   /bin/bash $HOME/public_html/backend/myzooapi.myzoo.asia/deploy/cron-pull.sh >> $HOME/deploy.log 2>&1
set -euo pipefail

cd "$(dirname "$0")/.."
REPO_URL="https://github.com/MIR-FAHIM/store_based_ecom_backend.git"

# One deploy at a time.
exec 9>"$HOME/.myzooapi-deploy.lock"
flock -n 9 || exit 0

git fetch --quiet "$REPO_URL" main
remote=$(git rev-parse FETCH_HEAD)
head=$(git rev-parse HEAD)
deployed=$(cut -d' ' -f1 public/deployed.txt 2>/dev/null || true)

# Nothing new, and the current commit was deployed already.
if [ "$remote" = "$head" ] && [ -n "$deployed" ] && [ "${head#"$deployed"}" != "$head" ]; then
  exit 0
fi

echo "==== $(date -u +%FT%TZ) deploying ${head:0:7} -> ${remote:0:7}"
if [ "$remote" != "$head" ]; then
  if ! git merge --ff-only --quiet FETCH_HEAD; then
    echo "!! Cannot fast-forward: the server copy has local changes. Run 'git status' here and clean it up."
    exit 1
  fi
  git update-ref refs/remotes/origin/main "$remote" || true
fi

/bin/bash deploy/server-deploy.sh
