# Deploying the backend to cPanel

Production API: https://myzooapi.myzoo.asia/public (health check: `/public/up`)

## How it works

1. A commit is pushed to `main` on GitHub (`MIR-FAHIM/store_based_ecom_backend`).
2. GitHub Actions runs [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml). It connects to the cPanel server over SSH, goes to the project folder, and pulls the commit with `git merge --ff-only`.
3. On the server it runs [`deploy/server-deploy.sh`](deploy/server-deploy.sh), which:
   - runs `composer install --no-dev` if composer is on the server (otherwise it leaves `vendor/` alone),
   - runs migrations **only** when you ask for them (see below),
   - clears and rebuilds the config, route, view and event caches (`artisan optimize`).
4. The workflow calls `/public/up` and fails if the API doesn't answer with 200.

Pushes do **not** run migrations. To apply migrations: GitHub > Actions > *Deploy to cPanel* > *Run workflow*, tick **migrate**. Or from a terminal:

```
gh workflow run deploy.yml -f migrate=true
```

If the server copy has local edits, the fast-forward pull fails and nothing is deployed. Fix the server copy first, in cPanel Terminal with `git status`.

## Who and what can reach it

- **Only the repo owner deploys.** The job runs only when `MIR-FAHIM` both pushed and triggered it. Pushes or runs from bots (Dependabot, other apps) or other accounts are skipped. Pull requests from forks never run it and never see the secrets.
- The job uses no third-party actions: only plain `ssh` and `curl` on GitHub's runner.
- It runs in the GitHub environment `production`. In *Settings > Environments > production* you can limit it to the `main` branch, and keep the secrets there instead of as repository secrets.
- The root `.htaccess` serves only `public/`; everything else in the project folder (`.env`, logs, keys, source) returns 403. A `robots.txt` and an `X-Robots-Tag: noindex` header tell search and AI crawlers to stay out. Crawlers that ignore those can still call the public API like any client, but they can't read server files.

## One-time setup (done by the repo owner, never by Claude)

1. **SSH key for GitHub Actions.** In cPanel > *SSH Access* > *Manage SSH Keys*, generate a new key with no passphrase, then **Authorize** it. Open *View/Download* on the **private** key and copy it.
2. **Repository secrets.** GitHub > repo > *Settings* > *Secrets and variables* > *Actions* > *New repository secret*:

   | Secret | Value |
   | --- | --- |
   | `DEPLOY_SSH_KEY` | the private key from step 1 (all of it, including the BEGIN/END lines) |
   | `DEPLOY_HOST` | the server hostname for SSH (cPanel shows it as *Server Name* / shared IP) |
   | `DEPLOY_USER` | the cPanel username |
   | `DEPLOY_PATH` | the project folder on the server, the one with `artisan` in it: `/public_html/backend/myzooapi.myzoo.asia` (relative to the cPanel home folder; a full `/home/<user>/...` path also works) |

   Optional repository **variables** (same page, *Variables* tab): `DEPLOY_PORT` if SSH is not on port 22, and `PHP_BIN` if the command-line `php` is not PHP 8.2+. For example, `/opt/cpanel/ea-php82/root/usr/bin/php`.
3. Re-run the latest *Deploy to cPanel* run, or push any commit.

## Deploying by hand (fallback)

In cPanel Terminal:

```
cd <project folder>
git pull --ff-only https://github.com/MIR-FAHIM/store_based_ecom_backend.git main
bash deploy/server-deploy.sh                    # RUN_MIGRATIONS=1 bash deploy/server-deploy.sh to migrate
```

## Checking a deploy

```
gh run list --workflow deploy.yml --limit 3
gh run watch <run-id> --exit-status
curl -s -o /dev/null -w "%{http_code}\n" https://myzooapi.myzoo.asia/public/up
```
