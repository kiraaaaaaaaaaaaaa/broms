# Connecting Google Drive to BROMS

BROMS keeps task attachments, document scans and liaison proof photos in **one central Google Drive account** that belongs to the office. Each user does not connect their own Drive. An administrator connects the office account once, and BROMS builds this folder tree inside it:

```
BROMS/
└── FY 2026/
    ├── PAP-2026-001 …/
    │   ├── Activities/
    │   └── Proof of Liaison/
    └── General Documents/
        ├── Incoming/
        ├── Outgoing/
        └── Digital Files/
```

Until Drive is connected, BROMS still works. Files are stored on the BROMS server, and each page says so.

**Time needed:** about 15 minutes.
**You need:**
- the Google account that will own BRO's files;
- access to [Google Cloud Console](https://console.cloud.google.com/);
- an administrator account in BROMS.

---

## Step 1: Choose the Google account

Use an **office account**, not a personal one. For example, a dedicated `broms.files@…` account in BRO's Google Workspace, or the account your ICT unit manages. Every file BROMS uploads is owned by this account. If the person who connected Drive leaves, the files stay with the office.

## Step 2: Create or open the Google Cloud project

1. Open https://console.cloud.google.com/ while signed in with the account from Step 1, or with an ICT admin account in the same organization.
2. Use the project selector at the top: **New project** → name it `BROMS` → **Create**.
3. **APIs & Services → Library**, search **Google Drive API**, then **Enable**.

## Step 3: Configure the OAuth consent screen

**APIs & Services → OAuth consent screen** (in newer consoles: **Google Auth Platform → Branding / Audience / Data access**).

| Setting | Value |
|---|---|
| App name | BROMS |
| User support email | the office account |
| Audience / User type | **Internal** if BRO uses Google Workspace (only your organization can sign in). Otherwise **External**. |
| Scopes (Data access) | `openid`, `.../auth/userinfo.email`, `.../auth/drive.file` |
| Developer contact | ICT focal person's email |

**About the scopes:**
- `drive.file` lets BROMS see **only the files and folders it creates**. It can't read anything else in the account.
- It's a non-sensitive scope, so Google does not require an app review.

> **Important for "External" apps:** while the app's publishing status is **Testing**, Google expires the connection after **7 days**, and uploads then start failing. Do one of these:
> - **Publish** the app (*Audience → Publish app*). With only non-sensitive scopes, it needs no verification.
> - Or use **Internal** if you have Workspace.
>
> While it's still in Testing, add the office account under **Test users**.

## Step 4: Create the OAuth client

**APIs & Services → Credentials → Create credentials → OAuth client ID**

| Field | Value |
|---|---|
| Application type | Web application |
| Name | BROMS (Docker, local) |
| Authorized JavaScript origins | `http://127.0.0.1:8003` |
| Authorized redirect URIs | `http://127.0.0.1:8003/google/drive/callback` and `http://127.0.0.1:8003/auth/google/callback` |

Click **Create**. Copy the **Client ID** and **Client secret** from the dialog.

**About the redirect URIs:**
- They must match **exactly**: same `127.0.0.1` (not `localhost`), same port `8003`, no trailing slash.
- Google allows plain `http://` only for `127.0.0.1` and `localhost`. When BROMS moves to a server, add its `https://` addresses here as well, and update `.env`.

## Step 5: Put the credentials in BROMS

Open `bro360/.env` in a text editor. The values may already be there from earlier development. If they belong to a different Cloud project, replace them:

```dotenv
GOOGLE_DRIVE_CLIENT_ID=<client id from step 4>
GOOGLE_DRIVE_CLIENT_SECRET=<client secret from step 4>
GOOGLE_DRIVE_REDIRECT_URI=http://127.0.0.1:8003/google/drive/callback
GOOGLE_LOGIN_REDIRECT_URI=http://127.0.0.1:8003/auth/google/callback
```

Restart the containers so they read the new values:

```bash
docker compose up -d --force-recreate
```

Never commit `.env`, and never paste the client secret into chat or email. `.gitignore` already excludes `.env`.

## Step 6: Connect the office account

1. Open http://127.0.0.1:8003 and sign in as a **System or Super Administrator**. Only they have the *Google Drive* link in the sidebar.
2. Go to **http://127.0.0.1:8003/google/drive/connect**.
3. Google asks you to choose an account. Pick the office account from Step 1.
4. Review the permissions ("See, edit, create and delete only the specific Google Drive files you use with this app") → **Continue**.
5. You land back on the dashboard with a "connected" message.

## Step 7: Create the root folder

1. Open **http://127.0.0.1:8003/google/drive/folders** (the sidebar link **Google Drive**).
2. Click **Create root folder**.
3. BROMS creates `BROMS/` in the office Drive and shows its folder ID. The fiscal-year, PAP and document folders are created automatically the first time each is needed.
   If the account already has a `BROMS/` folder, or a `BRO360/` folder from before the system was renamed, that folder is used instead, so nothing is duplicated.

## Step 8: Check that uploads work

| Try this | Where | What you should see |
|---|---|---|
| Upload a task attachment | Any task → Attachments | The file appears in Drive under `BROMS/FY 2026/<PAP>/Activities/…` |
| Upload a document version | Any document → Versions → Upload | The version row says **Google Drive** instead of "BROMS server" |
| Liaison proof photo | A task with external routing → liaison page → Take/upload photo | The photo is in `Proof of Liaison/` |
| Sign in with Google | Login page → *Sign in with Google* | Works only for users whose email already exists in BROMS. The `@broms.test` demo accounts can't use it. |

Files uploaded before Drive was connected stay on the BROMS server. They don't move to Drive by themselves.

---

## Troubleshooting

| Message | Cause | Fix |
|---|---|---|
| `Error 400: redirect_uri_mismatch` | The URI in Step 4 doesn't match `.env` exactly | Copy the URI from the error page into Credentials. Check `127.0.0.1` vs `localhost`, the port, and slashes. |
| `Error 403: access_denied` | The app is External + Testing and the account isn't a test user | Add it under **Test users**, or publish the app. |
| "Google Drive credentials are not configured." | `.env` values are missing, or the containers weren't restarted | Do Step 5 again, then `docker compose up -d --force-recreate`. |
| Uploads worked, then stopped after about a week | The app is still in **Testing**, so the token expired | Publish the app (Step 3), then connect again (Step 6). |
| `invalid_grant` in `docker compose logs app` | Access was removed in the Google account, or the password changed | Connect again (Step 6). |
| A page says "kept on the BROMS server" after connecting | Drive isn't connected for this fiscal year, or the upload failed | Open `/google/drive/folders` and check the status. Look at `docker compose logs app` for the error. The file itself is safe on the server. |

## Who can manage the connection

Only users with the `google-drive.manage` permission can open `/google/drive/*`. By default these are the System and Super Administrator roles. To disconnect, remove BROMS from the office account at https://myaccount.google.com/permissions, then connect again whenever needed.
