# Deploying the backend to cPanel

Production API: https://myzooapi.myzoo.asia/public (health check: `/public/up`)
Live commit: https://myzooapi.myzoo.asia/public/deployed.txt
Server folder: `public_html/backend/myzooapi.myzoo.asia` (a cPanel *Git Version Control* repository)

## How it works

The server deploys itself. Nothing outside connects to it: the host blocks GitHub's servers anyway.

1. A commit is pushed to `main` on GitHub (`MIR-FAHIM/store_based_ecom_backend`).
2. A cPanel cron job runs [`deploy/cron-pull.sh`](deploy/cron-pull.sh) every minute. It fetches `main` from GitHub. When there is a new commit, it fast-forwards the project folder.
3. It then runs [`deploy/server-deploy.sh`](deploy/server-deploy.sh), which:
   - runs `composer install --no-dev` if composer is on the server (otherwise it leaves `vendor/` alone),
   - lists pending migrations but does **not** run them,
   - clears and rebuilds the config, route, view and event caches (`artisan optimize`),
   - writes the live commit and time to `public/deployed.txt`.
4. Output goes to `~/deploy.log` on the server. The first cron deploy ran on 2026-12-17.

A deploy is done when `deployed.txt` shows the pushed commit's short hash, usually within 1–2 minutes.

**Migrations** never run automatically. After agreeing to it, run this in cPanel Terminal:

```
cd ~/public_html/backend/myzooapi.myzoo.asia && RUN_MIGRATIONS=1 bash deploy/server-deploy.sh
```

If the server copy has local changes, the fast-forward fails and nothing is deployed; `~/deploy.log` says so. To find them, run `git status` in cPanel Terminal.

## Who and what can reach it

- No inbound access: no SSH key, API token or webhook is used. Pushing to `main` on GitHub is the only way to deploy, and only the repo owner can push.
- The root [`.htaccess`](.htaccess) serves only `public/`; everything else in the project folder (`.env`, logs, keys, source) returns 403. A `robots.txt` and an `X-Robots-Tag: noindex` header tell search and AI crawlers to stay out.

## One-time setup (done by the repo owner)

1. cPanel > *Git Version Control* > *Manage* > *Pull or Deploy* > **Update from Remote** once, so the scripts are on the server.
2. cPanel > *Cron Jobs* > *Add New Cron Job*: set *Common Settings* to **Once Per Minute** (or every 2–5 minutes if the host limits it). Command:

   ```
   /bin/bash $HOME/public_html/backend/myzooapi.myzoo.asia/deploy/cron-pull.sh >> $HOME/deploy.log 2>&1
   ```

## Deploying by hand (fallback)

In cPanel > *Git Version Control* > *Manage* > *Pull or Deploy*, click **Update from Remote**, then **Deploy HEAD Commit** (runs [`.cpanel.yml`](.cpanel.yml)).

## Checking a deploy

```
git rev-parse --short origin/main
curl -s https://myzooapi.myzoo.asia/public/deployed.txt
curl -s -o /dev/null -w "%{http_code}\n" https://myzooapi.myzoo.asia/public/up
```
