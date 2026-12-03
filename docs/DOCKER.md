# Running BROMS with Docker

BROMS runs in Docker containers. The database stays in the **MySQL server installed on your machine** (Windows service `MySQL80`, database `bro360_db`).

## How it fits together

| Container | What it runs |
|---|---|
| `bro360-app` | Apache + PHP 8.4. Serves the app at **http://127.0.0.1:8003**. This port matches the Google OAuth redirect URIs in `.env`. |
| `bro360-queue` | `php artisan queue:work`, which processes queued jobs and notifications (`QUEUE_CONNECTION=database`) |
| `bro360-scheduler` | `php artisan schedule:work`, which runs scheduled jobs such as reminders |

The containers reach the host's MySQL through `host.docker.internal`.

MySQL's `root` account only accepts connections from `localhost`, so the containers use a dedicated account:

- **User:** `bro360`@`%`
- **Access:** `ALL` on `bro360_db.*` only
- **Credentials in `.env`:** `BRO360_DB_USERNAME` / `BRO360_DB_PASSWORD`

The system is now called BROMS, but these setting names, the `bro360_db` database and the `bro360-*` containers keep the old name on purpose: renaming them would break the existing setup.

The original `DB_*` values in `.env` (root@127.0.0.1) still work for running `php artisan` directly on Windows.

`.env` is **not** copied into the image. Compose passes it in at runtime (`env_file`), so secrets never end up in an image layer.

## First-time setup

1. Make sure `.env` contains `APP_KEY`, `BRO360_DB_PASSWORD` and `DEMO_USER_PASSWORD`. They are already present on this machine.

2. Build the image and start the containers:

   ```bash
   docker compose up -d --build
   ```

3. Create the tables and load the demo data. This wipes `bro360_db`, so only use it on a fresh or dev database:

   ```bash
   docker compose exec app php artisan migrate:fresh --seed --force
   ```

   On later updates, use the non-destructive command instead:

   ```bash
   docker compose exec app php artisan migrate --force
   ```

4. Open **http://127.0.0.1:8003** and sign in with a demo account. All demo accounts use the password in `DEMO_USER_PASSWORD` (`.env`).

| Role | Email |
|---|---|
| Super / System Administrator | `admin@broms.test` |
| Sector Head | `sector.head@broms.test` |
| Division Head | `division.head@broms.test` |
| Supervisor | `supervisor@broms.test` |
| Staff | `staff@broms.test`, `staff2@broms.test` |
| Reviewer | `reviewer@broms.test` |

5. Google Drive (needed for attachments and document uploads):
   1. Sign in as the administrator.
   2. Open `/google/drive/connect` and approve access with the BRO Google account.
   3. Open `/google/drive/folders` to create the root folder.

   The OAuth client in Google Cloud must list `http://127.0.0.1:8003/google/drive/callback` and `http://127.0.0.1:8003/auth/google/callback` as authorized redirect URIs.

## Everyday commands

```bash
docker compose ps
```

```bash
docker compose logs -f app
```

```bash
docker compose exec app php artisan tinker
```

```bash
docker compose down
```

After changing PHP or Blade code, rebuild the image. The code is baked into the image, so a restart alone won't pick up the change:

```bash
docker compose up -d --build
```

## System mode (Demo / Production)

Administrators switch modes in **Settings › System mode**. IT can do the same from the command line:

```bash
docker compose exec app php artisan bro360:mode
docker compose exec app php artisan bro360:mode demo
docker compose exec app php artisan bro360:mode production --keep=admin@example.org
```

- **Demo** loads the demo office, accounts and sample work. It is refused in Production mode, once real work exists (PAPs, activities, tasks or documents not made by demo accounts), and when sectors, divisions or fiscal years exist that are not part of the demo. The **Load demo data** button also needs `DEMO_USER_PASSWORD` in `.env`.
- **Production** empties every table except roles, permissions, status lists, the Google Drive connection and settings, removes every account except `--keep`, deletes uploaded files, and starts the setup wizard at the next sign-in. Real records are deleted too, not only demo data. Make a MySQL backup first; `--force` skips the questions and counts as "I have a backup". On SQLite the database file is copied to `storage/backups` first, and the switch stops if that copy cannot be made.
- If you keep a demo account (for example `--keep=admin@broms.test`), its password is the shared demo password: sign in and change it under **My profile** first (the wizard reminds you, and the profile page stays open during setup).
- With `RUN_SEEDERS=true` the container runs `php artisan db:seed --force` on start. Production never gets demo data. Otherwise demo data is seeded when `SEED_DEMO_DATA=true`; when it is not set, when the system is in Demo mode, or when no mode has been chosen yet and `APP_ENV` is `local`, `development` or `testing`. Set `SEED_DEMO_DATA=false` to stop that on an unconfigured install. Demo data is never added over real work or set-up records.

## Troubleshooting

- **"MySQL not reachable" in the app logs**
  - Check that the `MySQL80` service is running.
  - Check that `bind_address` is `*` (it is on this machine).
  - Check that the Windows firewall allows port 3306 from the Docker network.
- **`Access denied for user 'bro360'`**
  - Re-create the user from the Windows host. The password is in `.env`.
  - Run this as root:

    ```sql
    CREATE USER 'bro360'@'%' IDENTIFIED BY '<password>';
    GRANT ALL PRIVILEGES ON bro360_db.* TO 'bro360'@'%';
    ```
- **Port 8003 already in use:** stop `php artisan serve --port=8003` if it is running locally, or change the port mapping in `docker-compose.yml`. If you change the port, also update the Google redirect URIs.

## Install as an app & HTTPS

BROMS can be installed as an app (a "progressive web app") on Windows, Android, iPhone and iPad. Staff follow the steps in the **User's Guide > Install the app** (`/help#install-the-app`). This section is for IT.

### What the app needs

Browsers only allow installing, and only run the service worker (`public/sw.js`), on a **secure context**:

| Address | Install / service worker |
|---|---|
| `https://bro360.office.lan` (trusted certificate) | Yes |
| `http://localhost:8003` or `http://127.0.0.1:8003` (on the server itself) | Yes (browsers treat localhost as secure) |
| `http://192.168.x.x:8003` (another PC on the LAN) | **No.** BROMS works in the browser but cannot be installed. The User's Guide explains this to the user. |

So for staff PCs and phones, serve BROMS over **HTTPS with a certificate their devices trust**.

### Options for HTTPS on the office LAN

1. **Caddy as a TLS reverse proxy (recommended).** Run Caddy next to the containers and let it terminate HTTPS with its internal CA:

    ```
    bro360.office.lan {
        tls internal
        reverse_proxy 127.0.0.1:8003
    }
    ```

    Install Caddy's root certificate (`caddy trust`, or copy `pki/authorities/local/root.crt` from Caddy's data folder) on every staff device. Point `bro360.office.lan` at the server in the office DNS or the router.
2. **Office certificate authority.** If the office already has a CA (e.g. Active Directory Certificate Services), issue a certificate for the server name and configure it in the reverse proxy (or Apache). Domain-joined PCs already trust it; phones need the CA certificate installed.
3. **mkcert (development and testing only).** `mkcert -install`, then `mkcert broms.test localhost 127.0.0.1`, gives a locally trusted certificate on one machine. Do not use it for the whole office.

Never ask users to click past certificate warnings: install the CA certificate on their devices instead.

### Laravel settings behind HTTPS

- `.env`: `APP_URL=https://bro360.office.lan` (the address people use) and `SESSION_SECURE_COOKIE=true`.
- Behind a reverse proxy, Laravel must trust it so generated links use `https://`: in `bootstrap/app.php` add `$middleware->trustProxies(at: ['127.0.0.1', '172.16.0.0/12']);` (the proxy's address or the Docker network range), then run `php artisan config:clear`.
- **Google sign-in and Drive:** add the new redirect URIs (`https://bro360.office.lan/auth/google/callback` and the Drive callback) in Google Cloud Console and in `.env`. Google only accepts `https://` redirect URIs, or `http://localhost` / `http://127.0.0.1`.

### What the service worker does (and does not do)

- It **never caches pages** (HTML carries CSRF tokens and personal data, and office PCs are shared). When the network is down it shows `public/offline.html`.
- It caches the static files under `css/`, `js/`, `vendor/` and `images/`, never `/storage` uploads or downloads. Versioned files (`?v=`) come from the cache first; files without `?v=` (the logo, web fonts) come from the network first, and the cached copy is used only when the network is down, so a new logo shows at once.
- Signing out sends `Clear-Site-Data: "cache"`, so the browser drops its cached files.
- `public/.htaccess` serves `.webmanifest` as `application/manifest+json`, and `sw.js` with `Cache-Control: no-cache` and `Service-Worker-Allowed: /` (Apache needs `mod_headers`, which the image enables).
- To make every browser drop the cached files, bump `VERSION` at the top of `public/sw.js`.

### Icons

The app icons in `public/images/icons/` are made from `public/images/mfbm.png`:

```bash
php artisan app:pwa-icons
```

Run it again only when the logo changes, and commit the PNG files.

### Checking it

In Chrome or Edge, on the server (`http://127.0.0.1:8003`) or on an HTTPS address, open DevTools > **Application**. **Manifest** shows BROMS with its icons and no errors; **Service workers** shows `sw.js` as activated. Tick **Offline** and reload: the "You are offline" page appears.
