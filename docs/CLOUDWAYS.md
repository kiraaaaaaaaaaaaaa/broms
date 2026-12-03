# Deploying BROMS on Cloudways (without Docker)

This guide puts BROMS (BRO Monitoring System) on a **Cloudways Laravel application**: plain PHP on Cloudways' managed server, no Docker. For the Docker setup on the office machine, see [DOCKER.md](DOCKER.md).

> Cloudways changes its panel from time to time. If a menu name below doesn't match what you see, look for the closest one; the commands and settings stay the same.

## How it fits together

Each piece of the Docker setup has a Cloudways equivalent:

| Docker | Cloudways |
|---|---|
| `bro360-app` container (Apache + PHP 8.4) | The Cloudways application. Its web root points at `public_html/public`. |
| `bro360-queue` container (`queue:work`) | A **Supervisor job** that keeps `php artisan queue:work` running. |
| `bro360-scheduler` container (`schedule:work`) | A **cron job** that runs `php artisan schedule:run` every minute. |
| `docker/entrypoint.sh` | The commands you run over SSH after each deploy ([step 7](#7-every-update-deploy-commands)). |
| `docker/php.ini` | The PHP settings in the Cloudways panel ([step 3](#3-create-the-server-and-the-application)). |
| MySQL on the Windows host | The MySQL / MariaDB database Cloudways creates with the application. |

The scheduler runs these jobs (from `routes/console.php`):

| Job | When |
|---|---|
| `bro360:send-upcoming-reminders` | Every day at 07:00, Philippine time |
| `bro360:send-overdue-reminders` | Every day at 07:30, Philippine time |
| `bro360:close-stale-impersonations` | Every 15 minutes |

The reminders are **queued**, so they only go out when both the cron job and the queue worker are running.

The system was first called BRO360. Internal names keep that name on purpose so nothing breaks: the `bro360:*` commands, the `bro360` project folder, the `bro360-*` Docker containers and the `BRO360_DB_*` Docker settings.

## 1. Before you start

You need:

- a Cloudways account, and a server on it (2 GB RAM or more is comfortable);
- a domain or subdomain for BROMS (for example `broms.example.gov.ph`) and access to its DNS;
- the Google Cloud OAuth client used for Google sign-in and Drive ([GOOGLE-DRIVE-SETUP.md](GOOGLE-DRIVE-SETUP.md));
- on your own PC: Node.js 22 (to build the front-end files), and an SFTP client such as WinSCP or FileZilla;
- access to the project's GitHub repository, `bro-icd/bro-monitoring-sys` (branch `main`), for the recommended Git option. Keep the repository private.

## 2. Plan the paths

In the commands below, replace:

| Placeholder | Example | Where to find it |
|---|---|---|
| `<app-folder>` | `abcdefghij` | Application › **Access Details** (the folder name in the path), or the application's **Application Settings** page |
| `<domain>` | `broms.example.gov.ph` | Your domain |

The application's files live in `/home/master/applications/<app-folder>/public_html`. In this guide that folder is called **the app folder**.

## 3. Create the server and the application

1. **Add Server** › choose **Laravel** as the application, name the app `BROMS`, pick the provider, size and region (Singapore is closest to the Philippines).
2. Open the **server** › **Settings & Packages** › **Packages**: set **PHP 8.4** (`composer.json` needs PHP 8.3 or newer; the Docker image uses 8.4). Leave MySQL / MariaDB at the default.
3. Same page › **Basic** (or **PHP settings**), set:

   | Setting | Value |
   |---|---|
   | Upload max filesize | `50M` |
   | Memory limit | `512M` |
   | Max execution time | `120` |
   | Timezone | `Asia/Manila` |

4. Open the **application** › **Application Settings** › **PHP-FPM settings** and add:

   ```ini
   php_admin_value[post_max_size] = 55M
   php_admin_value[upload_max_filesize] = 50M
   ```

5. **Application Settings** › **General** › **Webroot**: set it to `public_html/public`. Laravel must be served from `public/`, never from the project root.
6. **Access Details**: note the **database name, username and password**, and the **SFTP/SSH** user. You can also add an application user there.

### Check the PHP extensions

Connect over SSH (server › **Master Credentials** gives the host, user and password, or add your SSH key) and run:

```bash
php -v
```

```bash
php -m
```

The list must include `pdo_mysql`, `gd`, `zip`, `intl`, `bcmath`, `mbstring`, `exif`, `openssl` and `Zend OPcache`. Cloudways servers have them by default. If one is missing, ask Cloudways support to enable it.

## 4. Upload the code

Cloudways creates a sample Laravel site in the app folder. Empty it first (SSH):

```bash
cd /home/master/applications/<app-folder>/public_html
```

```bash
rm -rf ./* ./.[!.]*
```

Then pick **one** way to get the code there.

### Option A: Git (recommended)

1. The code is already on GitHub: `https://github.com/bro-icd/bro-monitoring-sys`, branch `main`. `.gitignore` already leaves out `.env`, `vendor`, `node_modules` and `public/build`.
2. Application › **Deployment via Git** › **Generate SSH keys** › copy the public key and add it to the repository as a **read-only deploy key**.
3. Enter the repository's SSH address (`git@github.com:bro-icd/bro-monitoring-sys.git`), pick the `main` branch, set **Deployment path** to `public_html` (leave the field empty if the panel already starts at `public_html`), and click **Start Deployment**.
4. Later updates: click **Pull** on the same page, then run [step 7](#7-every-update-deploy-commands).

### Option B: SFTP

Upload the contents of the `bro360` folder into the app folder, **except**:

- `node_modules/`
- `vendor/` (Composer installs it on the server)
- `.env` (you create it on the server)
- `storage/logs/*` and anything in `storage/framework/` except the empty folders
- `public/storage` (a link created on the server)

### Front-end files (both options)

The CSS and JavaScript are built with Vite into `public/build/`. That folder is not in Git and not on the server, so build it on your PC and upload it:

```bash
npm ci
```

```bash
npm run build
```

Then upload the whole `public/build/` folder to `public_html/public/build/` with SFTP. Do this again **every time** files under `resources/` change.

(If `node -v` on the server shows Node 20.19 or newer, you can instead run `npm ci && npm run build` in the app folder over SSH. Building on your PC works on every plan.)

## 5. Create `.env`

In the app folder:

```bash
cp .env.example .env
```

```bash
nano .env
```

Set at least these values. Leave the rest as they are in `.env.example`.

```dotenv
APP_NAME="BRO Monitoring System"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://<domain>
APP_TIMEZONE=Asia/Manila

LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=<database name from Access Details>
DB_USERNAME=<database username from Access Details>
DB_PASSWORD=<database password from Access Details>

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database

# Email: Cloudways has no mail server of its own. Use the office's SMTP
# account, or an SMTP add-on from the Cloudways panel.
MAIL_MAILER=smtp
MAIL_SCHEME=null
MAIL_HOST=<smtp host>
MAIL_PORT=587
MAIL_USERNAME=<smtp user>
MAIL_PASSWORD=<smtp password>
MAIL_FROM_ADDRESS="broms@<domain>"
MAIL_FROM_NAME="${APP_NAME}"

# Google sign-in and Drive (see GOOGLE-DRIVE-SETUP.md)
GOOGLE_DRIVE_CLIENT_ID=<client id>
GOOGLE_DRIVE_CLIENT_SECRET=<client secret>
GOOGLE_LOGIN_REDIRECT_URI=https://<domain>/auth/google/callback
GOOGLE_DRIVE_REDIRECT_URI=https://<domain>/google/drive/callback

# Push notifications: filled in at step 6
VAPID_SUBJECT=https://<domain>
VAPID_PUBLIC_KEY=
VAPID_PRIVATE_KEY=

# Demo data: leave SEED_DEMO_DATA empty or false on a real install.
DEMO_USER_PASSWORD=
SEED_DEMO_DATA=false
```

Notes:

- The `BRO360_DB_USERNAME` / `BRO360_DB_PASSWORD` settings are only for Docker. Don't add them here.
- Keep `.env` out of Git and out of backups you share. It holds the app key and every password.
- Fill in `DEMO_USER_PASSWORD` only on a demo or training server.

## 6. First install (SSH, once)

All commands run in the app folder:

```bash
cd /home/master/applications/<app-folder>/public_html
```

1. Install the PHP packages:

   ```bash
   composer install --no-dev --optimize-autoloader --no-interaction
   ```

2. Create the app key (only when `APP_KEY` in `.env` is empty):

   ```bash
   php artisan key:generate
   ```

3. Create the tables:

   ```bash
   php artisan migrate --force
   ```

4. Load the reference data (roles, permissions, status lists). It is safe to run again later. Demo data follows `SEED_DEMO_DATA` and the System mode, and production never gets it:

   ```bash
   php artisan db:seed --force
   ```

5. Link `public/storage` to `storage/app/public` (files stored on the server while Google Drive is not connected):

   ```bash
   php artisan storage:link
   ```

6. Create the push-notification keys **once** per server. Copy the printed keys into `VAPID_PUBLIC_KEY` and `VAPID_PRIVATE_KEY` in `.env`. Never regenerate them later: phones that turned on notifications would stop receiving them.

   ```bash
   php artisan webpush:vapid --show
   ```

7. Choose the System mode. Show the current mode:

   ```bash
   php artisan bro360:mode
   ```

   For a real office install, switch to Production and keep the administrator account you will use:

   ```bash
   php artisan bro360:mode production --keep=admin@<domain>
   ```

   For a demo or training server, use `php artisan bro360:mode demo` instead (it needs `DEMO_USER_PASSWORD`). See [DOCKER.md › System mode](DOCKER.md#system-mode-demo--production) for what each mode does; the commands are the same without the `docker compose exec app` prefix.

8. Build the caches:

   ```bash
   php artisan optimize
   ```

9. In the panel: Application › **Application Settings** › **Reset File Permissions**. This makes `storage/` and `bootstrap/cache/` writable by the web server. Run it again whenever you see "Permission denied" in the logs.

## 7. Every update: deploy commands

After **Pull** (Git) or uploading new files (SFTP), and after uploading a fresh `public/build/` if the front end changed, run in the app folder:

```bash
php artisan down
```

```bash
composer install --no-dev --optimize-autoloader --no-interaction
```

```bash
php artisan migrate --force
```

```bash
php artisan optimize:clear
```

```bash
php artisan optimize
```

```bash
php artisan queue:restart
```

```bash
php artisan up
```

- `queue:restart` makes the worker pick up the new code. Without it, queued notifications keep running the old code.
- Never run `migrate:fresh` on this server. It deletes every table.
- If the update notes say so, also run `php artisan db:seed --force` (new permissions or status lists). It never adds demo data in Production mode.

Tip: Cloudways' Git page has no "after deploy" hook on every plan. Save the commands above as `deploy.sh` in your home folder and run `bash ~/deploy.sh` after each pull.

## 8. Queue worker (Supervisor)

Application › **Cron Job Management** › **Supervisor Jobs** › **Add new job**:

| Field | Value |
|---|---|
| Type | Laravel queue (or Custom) |
| Command | `php artisan queue:work --sleep=3 --tries=3 --max-time=3600` |
| Working directory | `/home/master/applications/<app-folder>/public_html` (if asked) |
| Connection / queue | `database` / `default` |

Supervisor restarts the worker when it stops (`--max-time=3600` ends it every hour on purpose, so memory is freed).

**If your plan has no Supervisor Jobs tab**, add this cron job instead (step 9). It starts a short-lived worker every minute:

```text
* * * * * cd /home/master/applications/<app-folder>/public_html && php artisan queue:work --stop-when-empty --max-time=55 >> /dev/null 2>&1
```

## 9. Scheduler (cron)

Application › **Cron Job Management** › **Advanced** tab, add:

```text
* * * * * cd /home/master/applications/<app-folder>/public_html && php artisan schedule:run >> /dev/null 2>&1
```

The schedule already pins Philippine time, so the server's own timezone doesn't matter. To check what will run and when:

```bash
php artisan schedule:list
```

## 10. Domain and HTTPS

1. Point the domain's DNS **A record** at the server's public IP (server › **Master Credentials**).
2. Application › **Domain Management**: add `<domain>` and make it the **primary domain**.
3. Application › **SSL Certificate**: choose **Let's Encrypt**, enter the domain and install. Turn on **auto-renewal** and **HTTPS redirection**.
4. Open `https://<domain>`. The login page should load with styles.

### Links that come out as `http://`

On Cloudways, Nginx handles HTTPS and passes requests to Apache. If links, redirects or the Google sign-in button use `http://` instead of `https://` (or the browser warns about "mixed content"), Laravel isn't trusting that proxy. Add this line inside `->withMiddleware(function (Middleware $middleware): void { … })` in `bootstrap/app.php`:

```php
$middleware->trustProxies(at: '*');
```

Then run `php artisan optimize:clear` and `php artisan optimize`. Make the change in the repository (not only on the server), so the next deploy keeps it.

## 11. Varnish (page cache)

Cloudways turns on Varnish by default. BROMS pages hold CSRF tokens and each user's own data, so they **must not** be cached.

Application › **Application Settings** › **General** › **Varnish**: turn it **off**.

Apache still reads `public/.htaccess`, which serves `sw.js` with `Cache-Control: no-cache` and the manifest with the right type, so the install-as-an-app feature works without further setup.

## 12. Google sign-in and Drive

1. In Google Cloud Console › your OAuth client › **Authorized redirect URIs**, add:
   - `https://<domain>/auth/google/callback`
   - `https://<domain>/google/drive/callback`
2. Sign in to BROMS as the administrator.
3. Open `https://<domain>/google/drive/connect` and approve access with the office Google account.
4. Open `https://<domain>/google/drive/folders` and create the root folder.

The full walk-through is in [GOOGLE-DRIVE-SETUP.md](GOOGLE-DRIVE-SETUP.md).

## 13. Backups

- Server › **Backups**: turn on scheduled backups (daily is a good default) and set how long to keep them. They cover the files and the database.
- Take an **on-demand backup** (Application › **Backup and Restore** › **Take backup now**) before every update and **always** before `php artisan bro360:mode production`, which deletes real records.
- A database-only copy over SSH:

  ```bash
  mysqldump -u <db user> -p <db name> > ~/broms-$(date +%F).sql
  ```

## 14. Install as an app

The install-as-an-app (PWA) feature needs HTTPS, which step 10 gives you. Everything in [DOCKER.md › Install as an app & HTTPS](DOCKER.md#install-as-an-app--https) about the service worker, icons and checking it in DevTools applies here too. Skip the Caddy / office-CA part: Let's Encrypt already gives a certificate every device trusts.

## Everyday commands

Run in the app folder:

| What | Command |
|---|---|
| Latest errors | `tail -n 100 storage/logs/laravel.log` |
| Open a PHP console | `php artisan tinker` |
| See the System mode | `php artisan bro360:mode` |
| See scheduled jobs | `php artisan schedule:list` |
| Failed queued jobs | `php artisan queue:failed` |
| Retry failed jobs | `php artisan queue:retry all` |
| Maintenance page on / off | `php artisan down` / `php artisan up` |

The web server's own logs are in the panel: Application › **Monitoring** › **Logs**.

## Troubleshooting

- **Error 500 right after a deploy**
  - Run `php artisan optimize:clear`, then `php artisan optimize`.
  - Run **Reset File Permissions** in the panel.
  - Read `storage/logs/laravel.log`.
- **The page loads without styles, or "Vite manifest not found"**: `public/build/` is missing or old. Build it on your PC and upload it again ([step 4](#front-end-files-both-options)).
- **"No application encryption key has been specified"**: `APP_KEY` is empty. Run `php artisan key:generate`, then `php artisan optimize`.
- **You see the Cloudways sample page, or a file list**: the Webroot is not `public_html/public` ([step 3](#3-create-the-server-and-the-application)).
- **Uploads over 2 MB fail**: the PHP upload limits weren't saved. Check both the server PHP settings and the application's PHP-FPM settings.
- **Reminders or notifications never arrive**
  - Check that the `schedule:run` cron job exists.
  - Check that the Supervisor job is running (or the fallback cron).
  - Run `php artisan queue:failed`.
- **Changes to `.env` have no effect**: the config is cached. Run `php artisan optimize:clear`, then `php artisan optimize`.
- **Google says `redirect_uri_mismatch`**: the address in `.env` and in Google Cloud Console must match exactly, including `https://` and no trailing slash.
- **Links or redirects use `http://`**: see [Links that come out as `http://`](#links-that-come-out-as-http).
- **Users are signed out at random, or "Page expired" (419)**: Varnish is caching pages. Turn it off ([step 11](#11-varnish-page-cache)).
