# Deployment Guide — Lorem Ipsum Checker (Docker / Render)

This application is packaged as a `php:8.3-apache` Docker image (`Dockerfile`) with detached PHP CLI background workers (`worker.php`), fail-closed HTTP Basic Authentication, and configurable storage via `APP_DATA_DIR`.

---

## 1. Docker Deployment (Render)

1. Push the repository to GitHub (ensure `Dockerfile`, `.dockerignore`, `.htaccess`, `docker-entrypoint.sh`, and `index.php` are included).
2. In **Render**, create a new **Web Service** connected to your repository and select **Docker** as the runtime (Render automatically detects `Dockerfile`).
3. Configure the required **Environment Variables** below.
4. Deploy the service. `docker-entrypoint.sh` automatically binds Apache to Render's injected `PORT` environment variable and initializes `${APP_DATA_DIR}/{projects,logs,sitemaps,locks}`.

---

## 2. Required Environment Variables

| Variable | Required | Recommended Value | Description |
| --- | --- | --- | --- |
| `APP_USERNAME` | **Yes** | `<strong-username>` | HTTP Basic Auth username protecting the dashboard (`index.php`) and `api.php`. |
| `APP_PASSWORD` | **Yes** | `<strong-password>` | HTTP Basic Auth password protecting the dashboard and `api.php`. |
| `APP_DATA_DIR` | **Yes** | `/data` | Directory for projects, logs, sitemaps, and locks (defaults to `./data` locally). |
| `PORT` | Automatic | `8080` (local) / Render-assigned | Port Apache listens on at runtime. |

---

## 3. HTTP Basic Authentication (Fail-Closed)

- Both `index.php` (serving `index.html`) and `api.php` enforce HTTP Basic Authentication via `includes/auth_helper.php` (`hash_equals`).
- **Fail-closed behavior**: If `APP_USERNAME` or `APP_PASSWORD` is missing or empty, web and API endpoints return **HTTP 503** rather than allowing unauthenticated access.
- `.htaccess` blocks direct HTTP access to `data/`, `includes/`, `tests/`, `config.php`, `worker.php`, `Dockerfile`, `docker-entrypoint.sh`, and dotfiles while preserving CLI execution of `worker.php`.
- `api.php` enforces the browser Same-Origin Policy (no wildcard `Access-Control-Allow-Origin: *` headers).

---

## 4. Storage Limitations on Render Free

- **Ephemeral filesystem on Render Free**: Render's Free Web Service tier does **not** include a persistent disk. Any scans, logs, and generated sitemaps written to `APP_DATA_DIR` (`/data` or `./data`) are **lost whenever the container restarts, redeploys, or spins down due to inactivity**.
- **Persistent storage upgrade**: To retain scan history across restarts/deploys on Render, attach a paid **Render Persistent Disk** mounted at `/data` and set `APP_DATA_DIR=/data`.

---

## 5. Background Worker Limitations (Needs Production Verification)

- **Detached CLI worker model**: `api.php` spawns `php worker.php <project_id>` as a detached background process (`nohup ... &`) using PHP CLI inside the Apache container.
- **Items requiring production verification on Render**:
  - Render Free services spin down after ~15 minutes of HTTP inactivity; an active long-running `worker.php` scan could be terminated if the container idles down or restarts.
  - Memory (`512M` PHP limit on `worker.php`) and CPU usage during concurrent `curl_multi` scans should be observed under Render Free's 512 MB container RAM limit to ensure the OOM killer does not terminate `apache2` + `worker.php`.
  - Docker container build and live Render runtime behavior have not yet been verified in a live Render/Docker environment where the Docker daemon is running.
