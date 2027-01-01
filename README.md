# AISU web application

This repository contains the website, PHP API, and optional Socket.IO quiz server. Deploy the contents of this repository as the website document root; do not deploy the adjacent development tools or local runtime data.

## Requirements

- Apache with PHP 8.1 or newer, `pdo_mysql`, URL rewriting, and `.htaccess` support
- MySQL-compatible database
- Composer 2 for the PHP dependencies
- Node.js 20 LTS for the optional quiz server
- A LiveKit server for quiz audio/video rooms

The PHP data layer is MySQL-only. `DB_DRIVER` does not switch it to SQLite.

## Deploy

1. Create a MySQL database and a dedicated database user with access only to that database.
2. Import `backend-php/schema_mysql.sql`, then apply the SQL files in `backend-php/migrations/` in filename order.
3. Copy `backend-php/.env.example` to `backend-php/.env` and set the database, JWT, and enabled integration credentials. Set `JWT_SECRET_KEY` to a unique random value (`openssl rand -hex 32`); never reuse the example or publish `.env`.
4. Install backend dependencies from `backend-php/`:

   ```sh
   composer install --no-dev --prefer-dist --optimize-autoloader
   ```

5. Make `backend-php/data/` and `backend-php/uploads/` writable by the PHP process. These directories contain runtime state and user files; do not put their contents in source control.
6. Point the domain document root at this directory and enable HTTPS. The included `.htaccess` handles API routing, clean URLs, and access restrictions.

Payment, SMTP, and SMS integrations require their respective credentials. LiveKit access is disabled until `LIVEKIT_URL`, `LIVEKIT_API_KEY`, and `LIVEKIT_API_SECRET` are configured.

## cPanel deployment

For the Razorhost `dev2.aisu.in` document root, `.cpanel.yml` deploys the checked-out commit to `$HOME/dev2.aisu.in/`. In cPanel Git Version Control, use **Update from Remote**, then **Deploy HEAD Commit**. The deployment sync does not delete existing files and preserves `.env` files, uploaded files, runtime data, and installed dependencies. Change the target path before using this recipe for another domain or hosting account.

## Quiz server

The quiz server is an optional separate Node.js service. In `quiz-server/`, install production dependencies with `npm ci --omit=dev`, then run `node quiz-server.js` under a process manager. Configure `AISU_API_URL` to the public API base (for example, `https://your-domain.example/api`), set `QUIZ_ALLOWED_ORIGINS` to the comma-separated website origins, and optionally set `QUIZ_MAX_PARTICIPANTS` and `PORT` (default `3001`). When `NODE_ENV=production`, the server requires the API URL and origin allowlist and rejects other origins. Proxy `/socket.io/` over HTTPS/WSS to the service; the website clients use this same-origin proxy. Do not expose the service directly to the public internet.

## Local smoke test

From this directory, run the PHP development server with `php -S 127.0.0.1:8000 router.php`. Open `http://127.0.0.1:8000/` to check the website and `http://127.0.0.1:8000/api/health` to check the API after the database and configuration are set.
