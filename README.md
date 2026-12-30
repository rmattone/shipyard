<p align="center">
  <img src="docs/images/logo.png" alt="ShipYard Logo" width="120" height="120">
</p>

<h1 align="center">ShipYard</h1>

<p align="center">
  <strong>Self-hosted server management and deployment platform</strong>
</p>

<p align="center">
  Deploy Laravel, Node.js, and static sites to your servers without Docker.<br>
  A self-hosted alternative to Laravel Forge, Ploi, and similar platforms.
</p>

<p align="center">
  <a href="#features">Features</a> •
  <a href="#installation">Installation</a> •
  <a href="#usage">Usage</a> •
  <a href="#development">Development</a> •
  <a href="#license">License</a>
</p>

---

## The Problem

Deploying applications to servers can be complex and time-consuming:

- **Manual SSH sessions** - Connecting to servers, running commands, hoping nothing breaks
- **Inconsistent deployments** - Different team members deploy differently
- **No rollback strategy** - When things go wrong, recovery is painful
- **Environment variable chaos** - Managing secrets across multiple servers
- **SSL certificate hassle** - Manual certificate generation and renewal
- **No visibility** - Hard to track what's deployed where

## The Solution

ShipYard provides a clean web interface to manage your servers and automate deployments:

- **One-click deployments** - Push to Git, deploy automatically
- **Atomic deployments** - Zero-downtime releases with instant rollback
- **Centralized secrets** - Encrypted environment variables in one place
- **Automatic SSL** - Let's Encrypt certificates with auto-renewal
- **Real-time logs** - Watch deployments happen live
- **Multi-server support** - Manage all your servers from one dashboard

---

## Features

### Server Management
- **Multi-server support** - Connect unlimited servers via SSH
- **Connection testing** - Verify server connectivity before deploying
- **Server metrics** - Monitor CPU, memory, and disk usage
- **Software detection** - Automatically detect installed software (PHP, Node.js, MySQL, etc.)

### Application Deployment
- **Laravel applications** - Full support with migrations, caching, and queue restart
- **Node.js applications** - PM2 process management included
- **Static sites** - Build and deploy frontend applications
- **Custom build commands** - Define your own deployment scripts

### Atomic Deployments
- **Zero-downtime releases** - Symlink-based deployment strategy
- **Instant rollback** - Revert to any previous release in seconds
- **Release history** - Keep track of all deployments

### Git Integration
- **GitHub support** - Connect your GitHub repositories
- **GitLab support** - Full GitLab integration
- **Bitbucket support** - Works with Bitbucket too
- **Webhook deployments** - Automatic deploys on push
- **Branch selection** - Deploy from any branch

### Domain & SSL Management
- **Multiple domains** - Add multiple domains per application
- **Automatic SSL** - Free Let's Encrypt certificates
- **Auto-renewal** - Certificates renew automatically
- **Nginx configuration** - Automatically generated and optimized

### Database Management
- **MySQL support** - Install and manage MySQL databases
- **PostgreSQL support** - Full PostgreSQL support
- **Database creation** - Create databases and users from the UI
- **PostgreSQL schemas** - List schemas inside each database and create them with an explicit application owner
- **Secure credentials** - Encrypted storage for database passwords

### Environment Variables
- **Encrypted storage** - All secrets encrypted at rest
- **Easy editing** - Add, edit, delete variables from the UI
- **Sync to server** - Push changes to servers instantly

### Security
- **SSH key authentication** - Secure server connections
- **Encrypted secrets** - All sensitive data encrypted
- **API tokens** - Secure API access with Laravel Sanctum
- **Webhook secrets** - Protected webhook endpoints

---

## Installation

### Quick Install (Recommended)

Run this single command to install ShipYard:

```bash
curl -fsSL https://raw.githubusercontent.com/rmattone/shipyard/main/install.sh | bash
```

The installer will prompt you for:
- **Admin credentials** - Name, email, and password for your admin account
- **HTTP/HTTPS ports** - Which ports to expose (default: 80/443)
- **Database credentials** - Database name, username, and password

The server IP is auto-detected and ShipYard will be accessible at `http://YOUR_SERVER_IP/app`

### Prerequisites

- **Git** installed
- **Docker** and **Docker Compose** (if Docker is missing, the installer offers to install it for you using Docker's official install script)

That's it! Node.js and all other dependencies run inside Docker.

### Manual Installation

If you prefer to install manually:

```bash
# 1. Clone the repository
git clone https://github.com/rmattone/shipyard.git
cd shipyard

# 2. Copy environment files
cp .env.example .env
cp backend/.env.example backend/.env

# 3. Edit .env and set your database credentials
nano .env

# 4. Edit backend/.env and configure your settings
nano backend/.env

# 5. Start Docker containers
docker compose up -d

# 6. Wait for MySQL to be ready (about 30 seconds)
docker compose logs -f mysql
# Press Ctrl+C when you see "ready for connections"

# 7. Install PHP dependencies
docker compose exec app composer install

# 8. Generate application key
docker compose exec app php artisan key:generate

# 9. Run database migrations
docker compose exec app php artisan migrate --seed --force

# 10. Build the frontend (inside Docker)
docker compose exec app bash -c "cd /var/www/frontend && npm install && npm run build"

# 11. Access ShipYard at http://localhost/app
```

#### Local development

The example file has production values, so a copied file never shows error details to visitors. To work on ShipYard on your own machine, set these values in `backend/.env`:

```bash
APP_ENV=local
APP_DEBUG=true
```

Never use them on a server that other people can reach. Debug pages show code, paths, and configuration.

---

### Enabling HTTPS

If a domain points at your server, ShipYard can obtain a free Let's Encrypt certificate and serve everything over HTTPS with automatic renewal. The installer offers this as an optional step. On an existing installation, run:

```bash
bash scripts/enable-https.sh yourdomain.com
```

Requirements: the domain's DNS A record must point at the server (a proxy such as Cloudflare in front is fine) and ShipYard must be running on the default ports 80 and 443.

The script obtains the certificate with a one time certbot run, switches nginx to HTTPS (plain HTTP then redirects, keeping only the certificate renewal path), updates `APP_URL`, and starts a certbot container that renews automatically. All of its state lives in `docker-compose.override.yml`, `docker/nginx/conf.d-generated/`, and `docker/certbot/`, none of which are tracked by git.

Behind Cloudflare, switch the SSL/TLS encryption mode to Full (strict) right after enabling HTTPS. Flexible mode combined with the new redirect causes a redirect loop.

To return to plain HTTP, delete `docker-compose.override.yml` and `docker/nginx/conf.d-generated/`, then run `docker compose up -d --remove-orphans` (this also stops the certbot container). Finally, set `APP_URL` back to your server address in `backend/.env` and refresh it with `docker compose exec app php artisan config:cache`.

### Updating

ShipYard updates itself from Settings > System. The page shows the installed version, commit, and branch, compares the commit with the tip of `main` on GitHub, and offers Update now when they differ. The update runs as a queued job in the `queue` container, which pulls `main` (fast-forward only), installs PHP dependencies, runs migrations, rebuilds the frontend, clears caches, and restarts the queue worker. The app is in maintenance mode while it runs and the page streams the log.

Requirements for the in-app updater:

- The install directory is a git checkout on `main` with no local modifications (the installer produces exactly this).
- The checkout is mounted at `/var/www/shipyard` in the `app`, `queue`, and `scheduler` containers. `docker-compose.yml` already does this. Installs created before it existed need this once on the host, after their first `bash update.sh`:

  ```bash
  docker compose up -d
  docker compose restart nginx
  ```

  The first line recreates the containers with the new mount. The second loads the nginx configuration that resolves the PHP container at request time; without it, a recreated app container can leave nginx pointing at a stale address and every request returns 502.

The same script works from the host:

```bash
cd /path/to/shipyard
bash update.sh
```

Changes to `docker-compose.yml`, the Dockerfile, or the nginx configuration cannot be applied from inside a container. When an update touched them, the log ends with a notice naming the command to run on the host: `docker compose up -d --build` for container definitions, `docker compose restart nginx` for nginx configuration.

Set `SHIPYARD_REPO` (owner/repo) and `SHIPYARD_BRANCH` in `backend/.env` to follow a fork or another branch.

## Usage

### Adding a Server

1. Go to **Servers** → **Add Server**
2. Enter your server details:
   - **Name** - A friendly name for the server
   - **IP Address** - The server's IP address
   - **SSH Port** - Usually 22
   - **SSH User** - The user to connect as (e.g., `root` or `deploy`)
   - **SSH Key** - Your private SSH key
   - **Trusted SSH host public key** - Optional. Leave blank to trust and save the server's host key on the first successful connection, or supply a verified key yourself. Later connections reject a changed host key.
3. Click **Test Connection** to verify
4. Save the server

> **Note on non-root users:** software installation, nginx configuration, and SSL certificate management need root privileges. When the SSH user is not `root`, ShipYard runs those commands with `sudo -n`, so the user must have passwordless sudo. On the target server, run `visudo` and add a line like `deploy ALL=(ALL) NOPASSWD:ALL` (replace `deploy` with your SSH user).

### Recommended server layout

After connecting a server, provision a deploy user from Server Settings, Users, "Create deploy user" (the default name is shipyard). ShipYard creates the user with a home directory restricted to mode 711 (this applies to every user created through this screen, so nginx can traverse into webroots without listing home contents), installs its own SSH key, and can switch the connection to it. New applications then default to /home/shipyard/{app}, and PHP applications run through a ShipYard managed PHP-FPM pool owned by that user, so deployed code and the PHP processes share one owner.

Servers connected before this feature keep their existing /var/www layout and behavior. Nothing changes until you provision a deploy user.

A vhost written before the server gained its deploy user keeps the distro FPM socket until the application's domains change or a certificate is first issued, since those are the operations that rewrite the vhost (deployments and certificate renewals do not). All Laravel apps on a provisioned server share one FPM pool per PHP version (pm.max_children is 10 by default), so heavy multi-app servers may need pool tuning. A "reset to generated configuration" action in the nginx editor is a noted follow-up that would give operators an immediate switch.

On servers with a deploy user, run daemons (queue workers) and scheduled tasks as that same user. Files created at runtime in storage/ belong to whoever created them, and PHP-FPM offers no per-pool umask, so mixing users across FPM, workers, and cron leads to permission errors on shared files. The panel defaults new daemons and tasks to the deploy user on these servers for exactly this reason.

### Updating PHP on managed servers

Open **Server → Software → PHP Updates** to see installed PHP branches and their full package versions. Organization owners and admins can select **Update PHP 8.x** to update that branch and its installed extensions from the server's configured APT repositories. This requires Ubuntu or Debian with systemd and root SSH access or passwordless sudo.

Updates run in the background, with a persisted log that remains available after reopening the page. The updater validates PHP-FPM configuration, checks the package upgrade plan, preserves existing configuration files, and verifies installed package versions. Active PHP-FPM, Apache with mod_php, and detected ShipYard PHP workers are restarted and checked; sites may briefly be interrupted. PHP workers managed outside ShipYard need a separate restart.

The action stays within the selected PHP branch. A successful update confirms package and service checks; confirmation of a particular security fix comes from the package vendor's advisory, including any backported fixes in distro package revisions.

### Deploying an Application

Open **New Application** on a ready server and follow the four steps:

1. **Repository**: choose a Git provider, repository and branch, or enter a repository URL.
2. **Application**: set the name, type, runtime and deploy path. Expand deployment settings to load and customize the default atomic deployment script, including build commands.
3. **Configuration**: optionally add a domain and paste your environment variables. Production defaults can supply a repository template or built-in defaults before applying your overrides. For Laravel and Node.js, select an active local MySQL or PostgreSQL connection to create a dedicated database and user; existing or remote database credentials can be supplied in the environment instead. Node.js applications must consume the supplied DB_* variables.
4. **Deploy**: review the settings and select **Create and deploy**. ShipYard saves the environment before starting the first deployment and opens the live deployment log.

Point the domain's DNS at the server; enable HTTPS and configure webhooks from the application afterward. No database engine is installed by this wizard. Leaving the environment empty with production defaults unchecked preserves a server-managed environment.

If setup fails, completed steps are retained while the wizard remains open. Retry continues those steps without recreating confirmed resources; reopening or refreshing the wizard starts a new flow. Use **Open application** to inspect a partially configured application. If a request lost its response, verify its resources before retrying.

Frontend setup regression tests: `cd frontend && npm run test:setup`.

### Uploading Application Files

Open an application and select **Files**. Drop a file (up to 100 MiB), browse to its destination folder, and select **Upload to this folder**. You can create a folder, copy the completed upload's absolute server path, and review the last 20 successful transfers. Uploads and folder creation require an organization owner or admin; members can browse.

The initial destination is private storage: `storage/app/private` for in-place Laravel applications, `shared/storage/app/private` for atomic Laravel applications, `shared/uploads` for other atomic applications, and `.shipyard/uploads` for other in-place applications. The folder is created on the first upload. Deploy the application before uploading files. Files in shared storage survive atomic release changes; custom deploy scripts can still modify them. For Node.js and static applications, configure your application to read the copied path if needed.

The folder picker stays within the application's deployment directory, including symlinks that resolve within it. Known public destinations are labelled **Web-accessible** and require explicit acknowledgement; release destinations warn that deployments can replace or remove their contents. Custom application routes or Nginx configuration can expose other directories, so keep confidential files outside anything your application serves. Existing files require a replacement confirmation. Transfers are staged privately and published only when complete; Shipyard stores transfer metadata, not a permanent copy of the uploaded file.

When upgrading an existing installation, apply the database migration and reload Shipyard's Nginx configuration so the upload endpoint accepts the full 100 MiB plus multipart headers: `docker compose exec app php artisan migrate --force` and `docker compose restart nginx` (the updater also reports the Nginx reload requirement).

### Setting Up Automatic Deployments

1. Go to your application's **Settings**
2. Copy the **Webhook URL** and the **Webhook Secret**
3. Add it to your Git provider (all use the same URL, `/api/webhook/{app-id}`):
   - **GitHub**: Settings → Webhooks → Add webhook. Set the secret to the webhook secret. Content type `application/json`.
   - **GitLab**: Settings → Webhooks → Add webhook. Put the webhook secret in the **Secret token** field.
   - **Bitbucket**: Settings → Webhooks → Add webhook. Paste the secret in the **Secret** field, so it is only used to sign the request. If your Bitbucket version has no such field, append it as a query string instead: `/api/webhook/{app-id}?token=YOUR_SECRET`.
4. Push to your repository. ShipYard deploys automatically when the pushed branch matches the application's branch.

### Managing Environment Variables

1. Go to your application's **Environment** tab
2. Add variables one by one or paste a `.env` file
3. Click **Sync to Server** to push changes
4. Restart your application if needed

---

## Configuration

### Environment Variables

#### Root `.env` (Docker configuration)

| Variable | Description | Default |
|----------|-------------|---------|
| `HTTP_PORT` | HTTP port for Nginx | `80` |
| `HTTPS_PORT` | HTTPS port for Nginx | `443` |
| `DB_DATABASE` | Database name | `server_management` |
| `DB_USERNAME` | Database username | (required) |
| `DB_PASSWORD` | Database password | (required) |
| `DB_ROOT_PASSWORD` | MySQL root password | (required) |

#### Backend `.env` (Laravel configuration)

| Variable | Description |
|----------|-------------|
| `APP_URL` | Your ShipYard URL (auto-detected during install) |
| `APP_KEY` | Application encryption key (auto-generated) |
| `DB_*` | Database connection settings |
| `REDIS_*` | Redis connection settings |
| `ADMIN_NAME` | Initial admin name |
| `ADMIN_EMAIL` | Initial admin email |
| `ADMIN_PASSWORD` | Initial admin password |
| `MAIL_*` | Outgoing email (SMTP). Set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS`. Users cannot change their account email until this is configured, because the new address has to be confirmed |
| `GIT_INTERNAL_HOSTS` | Self-hosted Git servers on an internal network that ShipYard may connect to (comma separated host names or IP addresses, no ports) |

**Note:** To use a custom domain, just point your domain's DNS A record to your server's IP address. ShipYard accepts any hostname automatically.

---

## Uninstallation

### Using the Uninstall Script

```bash
./uninstall.sh
```

The script will prompt you to:
- Stop and remove containers
- Remove database volumes (optional)
- Remove configuration files (optional)
- Remove the installation directory (optional)

### Manual Uninstallation

```bash
# Stop and remove containers
docker compose down

# Remove volumes (deletes all data)
docker compose down -v

# Remove configuration files
rm -f .env backend/.env

# Remove installation directory (if desired)
cd .. && rm -rf shipyard
```

---

## Architecture

### Tech Stack

| Component | Technology |
|-----------|------------|
| **Backend** | Laravel 11 (PHP 8.2) |
| **Frontend** | React 18 + TypeScript + Vite |
| **Database** | MySQL 8 |
| **Cache/Queue** | Redis |
| **Web Server** | Nginx |
| **SSH** | phpseclib |
| **Auth** | Laravel Sanctum |

### Docker Services

| Service | Purpose |
|---------|---------|
| `app` | PHP-FPM application server |
| `nginx` | Web server and reverse proxy |
| `mysql` | Database server |
| `redis` | Cache and queue backend |
| `queue` | Background job processor |
| `scheduler` | Laravel scheduler (stale deployment reaper, maintenance tasks) |

### Project Structure

```
shipyard/
├── backend/                 # Laravel API
│   ├── app/
│   │   ├── Http/Controllers/Api/   # API controllers
│   │   ├── Models/                 # Eloquent models
│   │   ├── Services/               # Business logic
│   │   └── Jobs/                   # Background jobs
│   ├── database/migrations/        # Database migrations
│   └── routes/api.php              # API routes
├── frontend/                # React application
│   ├── src/
│   │   ├── pages/                  # Page components
│   │   ├── components/             # Reusable components
│   │   └── services/               # API client
│   └── package.json
├── docker/                  # Docker configuration
│   ├── Dockerfile
│   └── nginx/default.conf
├── docker-compose.yml
├── install.sh               # Installation script
└── uninstall.sh             # Uninstallation script
```

---

## Development

### Running Locally

```bash
# Start all services
docker compose up -d

# Frontend development (with hot reload) - inside Docker
docker compose exec app bash -c "cd /var/www/frontend && npm run dev"

# Or if you have Node.js locally installed
cd frontend && npm run dev

# View backend logs
docker compose logs -f app

# View queue worker logs
docker compose logs -f queue
```

### Running Tests

Backend tests run against a dedicated MySQL database (`server_management_testing`) on the Docker MySQL service, so the stack must be up. The test database is created automatically on fresh installs. If your MySQL volume predates this feature, create it once with:

```bash
docker compose exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS server_management_testing; GRANT ALL PRIVILEGES ON server_management_testing.* TO \"$MYSQL_USER\"@\"%\"; FLUSH PRIVILEGES;"'
```

```bash
# Backend tests (require docker compose up -d)
docker compose exec app php artisan test

# Frontend tests (inside Docker)
docker compose exec app bash -c "cd /var/www/frontend && npm test"
```

Note: running `php artisan test` outside Docker will not work by default because MySQL is not exposed on the host. The test suite never touches the `server_management` development database.

### Useful Commands

```bash
# Access Laravel shell
docker compose exec app php artisan tinker

# Run migrations
docker compose exec app php artisan migrate

# Clear caches
docker compose exec app php artisan optimize:clear

# Restart queue workers
docker compose exec app php artisan queue:restart
```

---

## API Reference

### Authentication

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/api/auth/login` | POST | Login and get token. With the header `X-Requested-With: XMLHttpRequest`, the token is set as an HttpOnly cookie and is not in the response |
| `/api/auth/logout` | POST | Logout and invalidate token |
| `/api/auth/user` | GET | Get current user |

### Servers

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/api/servers` | GET | List all servers |
| `/api/servers` | POST | Create a server |
| `/api/servers/{id}` | GET | Get server details |
| `/api/servers/{id}` | PUT | Update a server |
| `/api/servers/{id}` | DELETE | Delete a server |
| `/api/servers/{id}/test-connection` | POST | Test SSH connection |

### Applications

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/api/applications` | GET | List all applications |
| `/api/applications` | POST | Create an application |
| `/api/applications/{id}` | GET | Get application details |
| `/api/applications/{id}` | PUT | Update an application |
| `/api/applications/{id}` | DELETE | Delete an application |
| `/api/applications/{id}/deploy` | POST | Trigger deployment |
| `/api/applications/{id}/setup-ssl` | POST | Setup SSL certificate |

### Environment Variables

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/api/applications/{id}/env` | GET | List variables |
| `/api/applications/{id}/env` | POST | Create variable |
| `/api/applications/{id}/env/{key}` | PUT | Update variable |
| `/api/applications/{id}/env/{key}` | DELETE | Delete variable |

### Webhooks

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/api/webhook/{app-id}` | POST | Push webhook (GitHub, GitLab, or Bitbucket; the provider is inferred from the application) |

---

## Security

- **SSH Keys** - Encrypted at rest using Laravel's encryption
- **Environment Variables** - Stored encrypted in the database
- **API Authentication** - Token-based auth via Laravel Sanctum. The web interface keeps its token in an HttpOnly cookie. If HTTPS ends at a proxy in front of ShipYard, set `SESSION_SECURE_COOKIE=true` in `backend/.env` so that the cookie is only sent over HTTPS
- **Webhook Protection** - Secret token validation
- **Database Isolation** - MySQL and Redis only accessible internally

---

## Troubleshooting

### Container won't start

```bash
# Check container logs
docker compose logs app

# Verify .env file exists
ls -la .env backend/.env
```

### Database connection failed

```bash
# Wait for MySQL to be ready
docker compose logs -f mysql

# Test connection
docker compose exec app php artisan db:show
```

### Frontend not loading

```bash
# Rebuild frontend
cd frontend && npm run build

# Check if dist exists
ls frontend/dist/
```

### Deployment fails

1. Check the deployment logs in the UI
2. Verify SSH connection: **Servers** → **Test Connection**
3. Check server has required software installed

---

## Contributing

Contributions are welcome! Please feel free to submit a Pull Request.

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/amazing-feature`)
3. Commit your changes (`git commit -m 'Add some amazing feature'`)
4. Push to the branch (`git push origin feature/amazing-feature`)
5. Open a Pull Request

---

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

---

<p align="center">
  Made with passion for developers who deploy their own servers
</p>
