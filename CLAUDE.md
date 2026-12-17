# Notes for Claude

Laravel 12 API backend (PHP 8.2+). Production: https://myzooapi.myzoo.asia/public on cPanel. Repo: `MIR-FAHIM/store_based_ecom_backend`, branch `main`.

## "Deploy" means

When the user asks to deploy a change (for example "deploy: fix X"):

1. Make the change and run `php artisan test` (in-memory SQLite, no `.env` or MySQL needed). Some older tests fail locally for environment reasons. Compare with `main` before blaming the change, and report failures as they are.
2. Commit only the files you changed, then push to `main` with gh's credentials, not the token in the remote URL: `git -c credential.helper= -c "credential.helper=!gh auth git-credential" push https://github.com/MIR-FAHIM/store_based_ecom_backend.git main:main`.
3. The server's cron job pulls `main` within 1–2 minutes and deploys it. Poll `curl -s https://myzooapi.myzoo.asia/public/deployed.txt` (about every 30 s, for up to 5 minutes) until it starts with the pushed commit's short hash (`git rev-parse --short HEAD`).
4. Confirm the API answers: `curl -s -o /dev/null -w "%{http_code}" https://myzooapi.myzoo.asia/public/up` should print 200. Also check one endpoint that the change touched.
5. Tell the user which commit is live. If `deployed.txt` doesn't change after 5 minutes, say so and ask the user to check `~/deploy.log` on the server. Claude can't reach the server's files.

Migrations never run on deploy. If a change adds a migration, **ask the user first**. The user runs it in cPanel Terminal: `cd ~/public_html/backend/myzooapi.myzoo.asia && RUN_MIGRATIONS=1 bash deploy/server-deploy.sh`.

Deploys need no secrets: the server pulls from GitHub by itself. Never read or print the server `.env`. Full details are in [DEPLOY.md](DEPLOY.md).

Other Claude sessions may share this folder: don't switch branches, stash or reset.
