# Deploying Choronai (one server)

Everything runs with Docker on one Linux server (tested size: AWS EC2
**t2.micro**, 1 GB RAM, in Singapore). Four containers:

| Container | What | Open to the internet |
| --- | --- | --- |
| `web` | Caddy: the web server, HTTPS when you have a domain | **yes** (80, 443) |
| `front` | Next.js frontend (`next start`) | no |
| `api` | Laravel on PHP-FPM | no |
| `db` | PostgreSQL 16, data kept in a Docker volume | no |

The browser only talks to the frontend; the frontend talks to Laravel inside
the server. Product photos stay in Cloudflare R2.

All commands below run **on the server**, in the `Choronai-backend` folder,
unless it says "on your computer". To keep them short:

```bash
alias dc='docker compose -f deploy/compose.prod.yaml --env-file deploy/.env.production'
```

## 1. AWS (once)

1. EC2 → Instances → select the server → **Instance state → Start**.
2. Security group of the server, **inbound rules**:
   - SSH (22): **My IP** only
   - HTTP (80) and HTTPS (443): Anywhere (`0.0.0.0/0`)
3. The address is the server's Elastic IP — keep it in your own notes; it is
   deliberately not written in this repository.
4. Connect: `ssh -i your-key.pem ubuntu@<your-server-ip>`
   (Amazon Linux: user `ec2-user`).

## 2. Prepare the server (once)

```bash
# 2 GB swap: building the frontend needs more than 1 GB of memory.
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab

# Docker (Ubuntu). Amazon Linux: sudo dnf install -y docker git && sudo systemctl enable --now docker
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker $USER   # then log out and in again

# The two projects side by side (folder names matter).
git clone https://github.com/Ratha-gift/Choronai_back.git Choronai-backend
git clone https://github.com/Ratha-gift/Choronai_front.git Choronai-front
cd Choronai-backend
```

## 3. Settings (once)

```bash
cp deploy/.env.production.example deploy/.env.production
nano deploy/.env.production
```

Fill in:

- `DB_PASSWORD`: a long random password (`openssl rand -hex 24`).
- `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`: the R2 token (same as in your
  development `.env`).
- `APP_URL`, `FRONTEND_URL`: `http://<your-server-ip>` (or your domain later).
- `APP_KEY`: after the first build (step 4):
  `dc run --rm api php artisan key:generate --show`, paste the result.

`deploy/.env.production` is in `.gitignore`. Never commit it, never send it in chat.

## 4. Start

```bash
dc up -d --build                         # first time: 5–15 minutes on a t2.micro
dc exec api php artisan migrate --force  # create the tables
```

Open **http://<your-server-ip>**.

`dc ps` must show six containers: `db`, `api`, `scheduler`, `queue`, `front`,
`web`. `scheduler` runs Laravel's scheduled commands (daily cleanup of expired
login tokens); without it those commands never run. Check it with
`dc logs --tail 20 scheduler`. `queue` delivers the Settings → Mobile App push
broadcasts; without it a message stays `queued` forever — check it with
`dc logs --tail 20 queue`.

### Data

For the real shop, restore your database dump — **do not run the seeder on
production**, because its sample accounts and records have nothing to do with
your shop:

```bash
# On your computer (Choronai-backend):
docker compose exec -T db pg_dump -U choronai -Fc choronai > choronai.dump
scp -i your-key.pem choronai.dump ubuntu@<your-server-ip>:~/Choronai-backend/

# On the server:
dc exec -T db pg_restore -U choronai -d choronai --clean --if-exists --no-owner < choronai.dump
rm choronai.dump
```

Everyone signs in again afterwards (the old sign-in tokens are from the other
computer).

Only for a **trial server**: `dc exec api php artisan db:seed --force`. It prints
`SEED_ADMIN_PASSWORD:` and `SEED_CASHIER_PASSWORD:` with random passwords once;
copy the owner one and change both in People → Users.

## 5. Update to a new version

On the server:

```bash
cd ~/Choronai-backend
sh deploy/backup.sh
deploy/deploy.sh
```

The script pulls both repos, builds the new images while the old containers keep
serving, runs migrations with the new API image, and only then switches the
containers. If the build or a migration fails, it stops before switching.

Or run the same steps by hand:

```bash
cd ~/Choronai-front && git pull --ff-only
cd ~/Choronai-backend && git pull --ff-only
dc build api front
dc run --rm --no-deps -T api php artisan migrate --force
dc up -d --no-build
```

## 6. Every day

| What | Command |
| --- | --- |
| Is everything running? | `dc ps` (six containers: db, api, scheduler, queue, front, web) |
| Logs | `dc logs -f --tail 100 api front web scheduler queue` |
| Restart | `dc restart` |
| Back up the database | `sh deploy/backup.sh` (keeps 14 days) |
| Memory use | `docker stats --no-stream` |

Make a backup every day, for example with `crontab -e`:

```cron
0 2 * * * cd ~/Choronai-backend && sh deploy/backup.sh >> "$HOME/backups/backup.log" 2>&1
```

`backup.sh` deletes dumps older than `BACKUP_KEEP_DAYS` (14), refuses to keep
an empty dump (db down) and can copy every dump off the server:
`BACKUP_REMOTE=r2:choronai-backups` (needs `rclone config` once) and/or ping
`BACKUP_PING_URL` (healthchecks.io) so a missed night sends you an alert.

### Test a backup once a month

A backup nobody has restored is only a guess. Restoring into a scratch
database never touches the live shop:

```bash
dc exec -T db createdb -U choronai choronai_restoretest
dc exec -T db pg_restore -U choronai -d choronai_restoretest --no-owner < ~/backups/choronai-2026-11-28-0200.dump
dc exec -T db psql -U choronai choronai_restoretest -c "select count(*) from sales;"
dc exec -T db psql -U choronai choronai             -c "select count(*) from sales;"
dc exec -T db dropdb -U choronai choronai_restoretest
```

The two counts must match.

## 7. Domain and HTTPS (recommended)

With only the IP address the site runs on plain HTTP: passwords travel
unencrypted, and browsers allow fewer features (no installable app, no offline
start). With a domain:

1. In your DNS, point an `A` record (e.g. `pos.example.com`) to the server's
   Elastic IP.
2. In `deploy/.env.production`: `SITE_ADDRESS=pos.example.com`,
   `APP_URL` / `FRONTEND_URL` = `https://pos.example.com`, and
   `SESSION_SECURE_COOKIE=true` so the session cookie is HTTPS-only.
3. `dc up -d`. Caddy gets the certificate by itself.
4. Rebuild the mobile app with `EXPO_PUBLIC_API_URL=https://pos.example.com/api/v1`;
   Android release builds refuse plain http.

## 8. Cloudflare in front (optional, free)

Cloudflare hides the server's address and filters bots. Do the domain steps
above first, in this order:

1. **Get the certificate first.** Leave Cloudflare DNS on **DNS only** (grey
   cloud) while Caddy gets its Let's Encrypt certificate (step 7.3). A proxied
   (orange) record before that answers the HTTP challenge with a redirect.
2. In Cloudflare: add the site, copy every existing DNS record (A, CNAME, MX,
   TXT), then change the nameservers at the registrar. Records are mostly
   public; the MX/TXT ones matter if the domain has email.
3. Turn the **orange cloud** on for the POS record and set SSL/TLS to
   **Full (strict)**, Always Use HTTPS on, Minimum TLS 1.2.
4. **Lock the AWS Security Group**: HTTP 443 (and 80) should accept only
   Cloudflare's ranges from https://www.cloudflare.com/ips/ — otherwise the
   origin is still reachable directly and `X-Forwarded-For` could be spoofed.
   SSH (22) stays "My IP only".
5. `bootstrap/app.php` already trusts Cloudflare's edge ranges, so the audit
   log, sign-in history and Telegram alerts keep showing the real client IP.
   If Cloudflare publishes a new range, add it there and redeploy.
6. Bot Fight Mode helps with night scanners. If the Expo app starts getting a
   challenge page, add a WAF skip rule for `/api/v1/*`.

## Problems

| Problem | Fix |
| --- | --- |
| The build stops with "Killed" | No swap: do step 2 again (`free -h` should show 2 GB swap). |
| "Cannot reach the Choronai API" | `dc logs api`: often `APP_KEY` or `DB_PASSWORD` missing. After changing `.env.production`: `dc up -d`. |
| Photos do not upload | R2 keys missing or wrong in `.env.production`. |
| Site does not open at all | Security group: port 80 must be open; `dc ps` shows `web` running. |
