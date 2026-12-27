# CampusOps API

CampusOps owns the Management database and serves the organization dashboard, permissions, payment and attendance rules, and Google sign-in endpoints. [campusops-web](https://github.com/four-teen/campusops-web) serves the sign-in page and forwards Management and API requests to PHP.

## Local setup

1. Create an empty MySQL or MariaDB database named `campusops_db` with `utf8mb4_unicode_ci`. Existing installations named `campusops` can set that name explicitly.
2. Copy [.env.example](.env.example) to a private `.env` outside the HTTP document root. On Windows with VertrigoServ, use `%LOCALAPPDATA%\CampusOps\.env`. Fill in the database and Google settings, then run `php bin/install.php` with schema-install privileges.
3. Seed the first campus, college, organization, academic period, and Management assignment, or import the current ones from Synk using the cutover command below. A supervisor also needs an active faculty account link in `tbl_useraccount_faculty_links`.
4. Run `php -S 127.0.0.1:8080 -t public public/index.php`, then start the Vite app at `http://localhost:5173`.

Only `public/` is an HTTP document root. PHP requires mysqli with mysqlnd, OpenSSL, cURL, mbstring, SimpleXML, ZIP for attendance-workbook uploads, and GD with JPEG for optional student thumbnails.

### Private settings

The API reads one `KEY=value` per line. Blank lines and lines beginning with `#` are ignored. Use single or double quotes around values with leading or trailing spaces. Values are literal, without variable expansion. Keep the real file on the API host and out of Git and the Vite app.

Process environment variables override file settings. Set `CAMPUSOPS_CONFIG_FILE` to an explicit file path or let the API look for `%LOCALAPPDATA%\CampusOps\.env` on Windows, then `.env` in the API root. Use the API root only if the server exposes just `public/`. For compatibility, the old Windows `config.php` and `backend/config.local.php` are fallbacks when no environment file exists.

For local Google sign-in, set `CAMPUSOPS_GOOGLE_CLIENT_ID` and `CAMPUSOPS_GOOGLE_CLIENT_SECRET` from the same Web application client. Add `http://localhost:5173/api/auth/callback` to that client's authorized redirect URIs. [Google OAuth setup](https://developers.google.com/identity/protocols/oauth2/web-server#creatingcred)

## Synk cutover and roster updates

Use a source account with **SELECT** access to the relevant Synk tables. Configure `CAMPUSOPS_SYNK_DB_HOST`, `_PORT`, `_NAME`, `_USER`, and `_PASSWORD` on the machine running the import. Both database configurations accept an `SSL_CA` path. Use a current, backed-up Synk Management database as the source, with the latest Management schema installed there.

Run the following against a newly installed CampusOps database:

```powershell
php bin/import-synk.php cutover --dry-run
php bin/import-synk.php cutover
```

If the database contains only the initial login setup created by `local-login-bootstrap`, add `--complete-bootstrap` to both commands. The importer verifies the existing assignments and period before adding the source records. Once the cutover succeeds, use the roster command for later student and enrollment updates.

The one-time cutover carries over current Management organization assignments, officer grants, receipt numbers, transactions, attendance, permits, audit history, and period settings. Review the source’s active **2026–2027 / 1st Semester / Final** setting and compare the destination’s row totals, receipts, balances, and permit status before switching staff over. Pause Management writes in Synk during the final import and reconciliation. Existing source account passwords and faculty evaluation responses are excluded. The evaluation projection carries submission status only.

For subsequent student and enrollment updates, run `php bin/import-synk.php roster`. Add `--sync-academic-term` when CampusOps should adopt Synk’s current academic year and semester. CampusOps retains its own Midterm/Final settings. The importer uses a read-only source snapshot and a destination transaction. Synk credentials belong on the import worker only.

The student attendance pass is available at `/attendance-pass` and uses the school Google address in the roster. Optional JPEG profile photos can be mounted privately via `CAMPUSOPS_STUDENT_PHOTOS` using the filenames `student_<id>.jpg`.

## Platform Administration

CampusOps uses one Google sign-in at `/`. An account with one role opens its workspace directly. Accounts with multiple roles can switch workspaces from the same session. Revocations apply to the affected role, and newly granted roles are picked up on the next sign-in.

The Platform Administration page is at `/platform`. For an existing CampusOps database, apply [db/platform.sql](db/platform.sql) with the installation account. The full installer includes these tables for new databases.

```powershell
php bin/platform-admin.php grant <school-google-email>
php bin/platform-admin.php revoke <school-google-email>
```

The first successful sign-in binds the grant to the approved Google identity. Use the portal to create inactive organizations, assign faculty supervisors, preview the college-wide roster, choose a starting exam term, and activate or deactivate access. A supervisor account has one organization assignment. CampusOps logs each completed change.

In **User Accounts**, a Platform Administrator can edit display names, activate or deactivate accounts, assign faculty, and manage role access independently. Deactivation pauses sign-in and existing sessions while preserving assignments. Student Officers keep the operation permissions granted by their faculty supervisor. Student attendance requires a unique school email in the directory. Account and role changes appear in the account history.

Platform Administrators see and operate only within explicitly assigned organizations. An administrator with provisioning access can create organizations and delegate their own organization assignments in **User Accounts → Manage roles → Platform organization assignments**. Account-wide actions require provisioning access and coverage of all associated organizations. A new organization is assigned to its creator. New platform grants start with no assigned organizations.

After applying the platform schema to an existing database, initialize the owner's provisioning access and run the assignment command once for each organization the owner should manage.

```powershell
php bin/platform-admin.php provision <school-google-email>
php bin/platform-admin.php assign <school-google-email> <organization-id>
```

## Production hosting

- Deploy this repository to a PHP host with HTTPS and private network access to the dedicated database. Use the provided Dockerfile or configure the host to serve `public/` through its front controller. Persist PHP session storage if using multiple replicas.
- Configure `CAMPUSOPS_WEB_ORIGIN` to the public Vercel site origin. Register that exact origin followed by `/api/auth/callback` as the Web application redirect URI in Google Cloud. Keep the OAuth client secret on the PHP host. Use a separate origin, database, and callback for a production-like preview. [Google OpenID Connect](https://developers.google.com/identity/openid-connect/openid-connect)
- Give the runtime database account CRUD privileges on the CampusOps database. Use a separate installation account for DDL. Connect Vercel to `campusops-web` and set its `CAMPUSOPS_API_ORIGIN` to the PHP host’s public HTTPS origin. [Vercel GitHub integration](https://vercel.com/docs/git/vercel-for-github)
