# Docnalyze API

The backend of Docnalyze: a JSON API (Laravel 13, PHP 8.5, Doctrine ORM) where users upload PDF
documents, organise them in folders, open them in the browser, share them and comment on them. The web client is
[docnalyze-web](../docnalyze-web).

Everything runs in Docker: you don't need PHP, Composer or MySQL on your machine.

## What runs where

`docker compose up -d` starts these containers (see [docker-compose.yml](docker-compose.yml)):

| Service | Container | Port | What it does |
|---|---|---|---|
| `app` | `docnalyze-api` | 8000, 8090 | The API (8000), the Reverb WebSocket server (8090) and the queue workers, run from this folder |
| `mysql` | `docnalyze-mysql` | 3306 | MySQL 8.4: users, files, folders, shares, comments, notifications |
| `redis` | `docnalyze-redis` | 6379 | Cache, the PDF viewer's open documents, and Reverb's pub/sub |
| `redis-queue` | `docnalyze-redis-queue` | 6380 (localhost only) | Queued jobs (e.g. the email sent when a file is shared) |
| `pdfviewer` | `docnalyze-pdfviewer` | 6001 | Syncfusion PDF Viewer server, reached only through `/api/pdfviewer` |
| `word-processor` | `docnalyze-word-processor` | 6002 | Syncfusion Word Processor server, reached only through `/api/word-processor` |
| `phpmyadmin` | `docnalyze-phpmyadmin` | 8080 | Optional database UI: `docker compose --profile tools up -d` |

> **Every port except `redis-queue`'s is published on all interfaces (`0.0.0.0`)**, so the stack can be reached from outside the machine
> (e.g. from the host of a VM). Redis has no password and the Syncfusion servers have no authentication, so only
> run it on a network you trust, and never expose these ports to the internet.

## Requirements

### Software

- **Docker Engine** with the **Compose v2** plugin (`docker compose version`).
- **Git**.
- About **4 GB of free RAM** for the whole stack (MySQL and the two .NET Syncfusion servers use most of it).
- These ports free on the host: 8000, 8090, 3306, 6379, 6380, 6001, 6002 (and 8080 for phpMyAdmin). Each one can be
  changed with the `FORWARD_*_PORT` variables in `.env`.

### Accounts and keys

| What | Needed for | Required? |
|---|---|---|
| [Cloudinary](https://cloudinary.com) account (the free plan is enough) | Storing every uploaded file | **Yes** |
| [Syncfusion](https://www.syncfusion.com/products/communitylicense) license key (the free Community License if you qualify) | The PDF viewer and Word Processor servers | **Yes** |
| A public HTTPS tunnel to port 8000, e.g. [cloudflared](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/do-more-with-tunnels/trycloudflare/) or [ngrok](https://ngrok.com) | Cloudinary's upload webhook, which marks an upload as processed | **Yes**, for uploads to finish |
| [Mailgun](https://www.mailgun.com) account | Sending real emails (verification, share notifications) | No: by default emails are written to the log |
| Google Cloud OAuth client ID (type *Web application*) | "Sign in with Google" | No |

## Running it locally

### 1. Create the `.env` file

```bash
cp .env.example .env
```

Then fill in at least:

| Variable | Value |
|---|---|
| `DB_PASSWORD` / `DB_ROOT_PASSWORD` | Any passwords: MySQL is created with them on first start |
| `CLOUDINARY_URL` | Cloudinary console → *Settings* → *API Keys* → "API environment variable": `cloudinary://<api_key>:<api_secret>@<cloud_name>` |
| `SYNCFUSION_LICENSE_KEY` | Your Syncfusion license key |
| `DOCKER_UID` / `DOCKER_GID` | The output of `id -u` and `id -g`, so the files the container writes stay yours (both are 1000 on most single-user Linux machines) |
| `FRONTEND_URL` | Where docnalyze-web runs (default `http://localhost:5173`): email verification links redirect there |

Leave `DB_HOST`, `REDIS_HOST` and the other service addresses as they are: inside the container they are replaced
with the compose service names.

### 2. Build the image and install the dependencies

```bash
docker compose build app
docker compose run --rm --no-deps app composer install
```

### 3. Generate the keys

```bash
docker compose run --rm --no-deps app php artisan key:generate
docker compose run --rm --no-deps app php artisan jwt:secret
```

Then generate the Reverb credentials and paste the three lines into `.env` (replacing the empty `REVERB_APP_*`):

```bash
docker compose run --rm --no-deps app php -r 'echo "REVERB_APP_ID=", random_int(100000, 999999), PHP_EOL, "REVERB_APP_KEY=", bin2hex(random_bytes(10)), PHP_EOL, "REVERB_APP_SECRET=", bin2hex(random_bytes(10)), PHP_EOL;'
```

### 4. Start the stack

```bash
docker compose up -d
docker compose ps
```

The first start takes a few minutes (it builds the PDF viewer server). Wait until `docnalyze-api` shows
`(healthy)`.

### 5. Create the database tables

The app's tables come from Doctrine migrations; Laravel's own tables (cache, jobs, password resets) from Laravel
migrations. Run both:

```bash
docker compose exec app php artisan doctrine:migrations:migrate --no-interaction
docker compose exec app php artisan migrate --force
```

### 6. Check it works

```bash
curl http://localhost:8000/api      # the API
curl http://localhost:8090/up       # Reverb: {"health":"OK"}
```

### 7. Connect Cloudinary's upload webhook

Files are uploaded by the browser straight to Cloudinary with a signature from `POST /api/files/upload-signature`.
When an upload finishes, Cloudinary calls the API's webhook at `POST /api/upload`, which records the file and tells
the uploader's browser over Reverb. Cloudinary can't reach `localhost`, so expose port 8000 through a tunnel:

```bash
cloudflared tunnel --url http://localhost:8000    # prints an https://<random>.trycloudflare.com URL
```

Then, in the Cloudinary console → *Settings* → *Webhook Notifications*, add the URL `https://<your-tunnel>/api/upload`
for the **Upload** notification type. The webhook checks Cloudinary's signature with your API secret, so nothing
else needs configuring. A quick tunnel's URL changes every time you start it: update the webhook when it does.

Without this step uploads reach Cloudinary but stay "processing" in the app.

### 8. Run the frontend

Set up [docnalyze-web](../docnalyze-web) following its README. Its `.env` must match this one:

| docnalyze-web | docnalyze-api |
|---|---|
| `VITE_API_BASE_URL` | `APP_URL` + `/api` (default `http://localhost:8000/api`) |
| `VITE_REVERB_APP_KEY` | `REVERB_APP_KEY` |
| `VITE_REVERB_HOST` / `VITE_REVERB_PORT` / `VITE_REVERB_SCHEME` | `REVERB_HOST` / `REVERB_PORT` / `REVERB_SCHEME` |
| `VITE_SYNCFUSION_LICENSE_KEY` | `SYNCFUSION_LICENSE_KEY` |
| `VITE_GOOGLE_CLIENT_ID` | `GOOGLE_CLIENT_ID` |

### 9. Create a user

Register from the frontend (or `POST /api/auth/register`). Users can only log in once their email is verified. With
the default `MAIL_MAILER=log` no email is sent: the verification link is written to `storage/logs/laravel.log`.
Open it in the browser.

### 10. Index the files for search (optional)

[docnalyze-rag](../docnalyze-rag) indexes the text of each upload. Set the same token in both projects
(`DOCNALYZE_RAG_TOKEN` here, `API_TOKEN` there) and start it following its README. Each upload is then sent to it, and
it reports back when the file is indexed.

Every 5 minutes the container's scheduler runs `files:sync`, which sends again the files that are still pending and
deletes the chunks of files that no longer exist, so both services agree again after either was down. It also sends the
files that existed before. In production, run Laravel's scheduler (`php artisan schedule:run` every minute) for it.

A file that could not be indexed is marked as failed and left alone. To try those again, run
`docker compose exec app php artisan files:ingest` (`--all` indexes every file again).

## Optional services

- **Real emails**: set `MAIL_MAILER=mailgun`, `MAILGUN_DOMAIN`, `MAILGUN_SECRET` (and `MAILGUN_ENDPOINT=api.eu.mailgun.net`
  for an EU domain), and a `MAIL_FROM_ADDRESS` on that domain.
- **Sign in with Google**: create an OAuth client ID of type *Web application* in Google Cloud console, add the
  frontend's URL to its authorised JavaScript origins, and set `GOOGLE_CLIENT_ID` here and `VITE_GOOGLE_CLIENT_ID`
  in docnalyze-web.
- **phpMyAdmin**: `docker compose --profile tools up -d`, then http://localhost:8080.

## Day-to-day commands

Run Artisan, Composer and the tests inside the container:

```bash
docker compose exec app php artisan <command>
docker compose exec app composer <command>
docker compose exec app php artisan test --compact     # tests use in-memory SQLite, not your MySQL
docker compose exec app vendor/bin/pint --dirty        # code style
```

| To | Run |
|---|---|
| Follow the logs of the API, Reverb and the workers | `docker compose logs -f app` (the app's own log is `storage/logs/laravel.log`) |
| See the processes in the container | `docker compose exec app supervisorctl status` |
| Reload Reverb after changing channels, events or its config | `docker compose exec app php artisan reverb:restart` |
| Apply changes to `.env` | The API and the workers read it again on the next request or job; for Reverb, or for the `FORWARD_*`, `QUEUE_WORKERS` and `DOCKER_*` variables, run `docker compose up -d --force-recreate app` |
| Change the database schema | Edit the entity in `app/Entities`, then `doctrine:migrations:diff`, review the file in `database/doctrine-migrations`, and `doctrine:migrations:migrate` |
| Stop everything | `docker compose stop` (`docker compose down -v` also deletes the database and queue volumes) |

Code changes apply immediately: the API serves the mounted folder and the queue workers (`queue:listen`) reload the
code for every job. Only Reverb needs a restart.

## Troubleshooting

- **`port is already allocated`**: something else uses that port, often a `php artisan serve` or `composer dev` on
  the host. Stop it, or change the matching `FORWARD_*_PORT` in `.env`. Don't run `composer dev` while the `app`
  container is up: they run the same processes on the same ports.
- **Uploads stay "processing"**: the Cloudinary webhook can't reach the API. Check the tunnel is running and the
  webhook URL in Cloudinary matches it (step 7).
- **The PDF viewer or Word Processor shows a license banner or fails**: check `SYNCFUSION_LICENSE_KEY`, then
  `docker compose up -d pdfviewer word-processor`.
- **Permission errors in `storage/` or `vendor/`**: `DOCKER_UID` / `DOCKER_GID` don't match your user. Fix them,
  `sudo chown -R "$(id -u):$(id -g)" storage bootstrap/cache vendor`, and `docker compose up -d app`.
- **Real-time updates don't arrive**: the `VITE_REVERB_*` variables in docnalyze-web must match `REVERB_*` here, and
  port 8090 must be reachable from the browser.
