# Notes for Claude

Laravel 12 API backend (PHP 8.2+). Production: https://myzooapi.myzoo.asia/public on cPanel. Repo: `MIR-FAHIM/store_based_ecom_backend`, branch `main`.

## "Deploy" means

When the user asks to deploy a change (for example "deploy: fix X"):

1. Make the change and run `php artisan test` (in-memory SQLite, no `.env` or MySQL needed). Some older tests fail locally for environment reasons. Compare with `main` before blaming the change, and report failures as they are.
2. Commit only the files you changed, then push to `main` (`git push origin main`). Use `gh` for GitHub; don't rely on credentials embedded in the git remote URL.
3. The push starts the **Deploy to cPanel** GitHub Actions workflow. Find its run with `gh run list --workflow deploy.yml --limit 3` and wait with `gh run watch <id> --exit-status`.
4. Confirm the API answers: `curl -s -o /dev/null -w "%{http_code}" https://myzooapi.myzoo.asia/public/up` should print 200. Also check one endpoint that the change touched.
5. Tell the user which commit is live, or show the failing step's log (`gh run view <id> --log-failed`).

Migrations never run on deploy. If a change adds a migration, **ask the user first**. The user runs it in cPanel Terminal: `cd ~/public_html/backend/myzooapi.myzoo.asia && RUN_MIGRATIONS=1 bash deploy/server-deploy.sh`.

Never add, read or print deploy secrets (cPanel API token, `.env`). The user manages them in GitHub repo secrets and cPanel. Full details are in [DEPLOY.md](DEPLOY.md).

Other Claude sessions may share this folder: don't switch branches, stash or reset.
