# Deploying the backend to cPanel

Production API: https://myzooapi.myzoo.asia/public (health check: `/public/up`)
Server folder: `public_html/backend/myzooapi.myzoo.asia` (a cPanel *Git Version Control* repository)

## How it works

1. A commit is pushed to `main` on GitHub (`MIR-FAHIM/store_based_ecom_backend`).
2. GitHub Actions runs [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml). It calls the cPanel API on port 2083 with an API token. It does not use SSH.
   - `VersionControl/update` is the same as the **Update from Remote** button. It pulls `main` from GitHub.
   - `VersionControlDeployment/create` is the same as the **Deploy HEAD Commit** button. It runs [`.cpanel.yml`](.cpanel.yml).
3. `.cpanel.yml` runs [`deploy/server-deploy.sh`](deploy/server-deploy.sh) in the project folder. The script:
   - runs `composer install --no-dev` if composer is on the server (otherwise it leaves `vendor/` alone),
   - lists pending migrations but does **not** run them,
   - clears and rebuilds the config, route, view and event caches (`artisan optimize`).
4. The workflow calls `/public/up` and fails if the API doesn't answer with 200.

**Migrations** never run automatically. After agreeing to it, run this in cPanel Terminal:

```
cd ~/public_html/backend/myzooapi.myzoo.asia && RUN_MIGRATIONS=1 bash deploy/server-deploy.sh
```

cPanel deploys only a clean working tree. If someone edits tracked files on the server, or leaves new files there that aren't in `.gitignore`, the deploy fails. Check with `git status` in cPanel Terminal.

## Who and what can reach it

- **Only the repo owner deploys.** The job runs only when `MIR-FAHIM` both pushed and triggered it. Pushes or runs from bots (Dependabot, other apps) or other accounts are skipped. Pull requests from forks never run it and never see the secrets.
- The job uses no third-party actions: only `curl` and `jq` on GitHub's runner.
- It runs in the GitHub environment `production`. In *Settings > Environments > production* you can limit it to the `main` branch, and keep the secrets there instead of as repository secrets.
- The root [`.htaccess`](.htaccess) serves only `public/`; everything else in the project folder (`.env`, logs, keys, source) returns 403. A `robots.txt` and an `X-Robots-Tag: noindex` header tell search and AI crawlers to stay out.

## One-time setup (done by the repo owner, never by Claude)

GitHub > repo > *Settings* > *Secrets and variables* > *Actions*:

| Secret | Value |
| --- | --- |
| `CPANEL_API_TOKEN` | cPanel > *Security* > *Manage API Tokens* > *Create* (copy it; cPanel shows it once) |
| `DEPLOY_USER` | the cPanel username |
| `DEPLOY_PATH` | `/public_html/backend/myzooapi.myzoo.asia` |

Optional **variable** `CPANEL_HOST` if cPanel is not reachable at `myzooapi.myzoo.asia:2083`.

`DEPLOY_HOST` and `DEPLOY_SSH_KEY` were for the SSH version and are no longer used. You can delete them, and deauthorize that SSH key in cPanel > *SSH Access*.

## Deploying by hand (fallback)

In cPanel > *Git Version Control* > *Manage* > *Pull or Deploy*, click **Update from Remote**, then **Deploy HEAD Commit**.

## Checking a deploy

```
gh run list --workflow deploy.yml --limit 3
gh run watch <run-id> --exit-status
gh run view <run-id> --log-failed
curl -s -o /dev/null -w "%{http_code}\n" https://myzooapi.myzoo.asia/public/up
```

The server-side log of each deployment is in `~/.cpanel/logs/` (file names contain `git_deploy`).
