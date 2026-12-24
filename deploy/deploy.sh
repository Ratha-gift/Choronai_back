#!/usr/bin/env bash
#
# deploy.sh — update Choronai to the latest code (RUN THIS ON THE SERVER).
#
# It pulls both repos, builds the Docker images, runs migrations and then
# replaces the running containers. Safe to run as often as you like.
#
#   Usage (on the server):
#     cd ~/Choronai-backend/deploy && ./deploy.sh
#   or from anywhere:
#     ~/Choronai-backend/deploy/deploy.sh
#
set -euo pipefail

# --- where the two repos live on the server (change if yours differ) ---------
FRONT_DIR="${FRONT_DIR:-$HOME/Choronai-front}"
BACK_DIR="${BACK_DIR:-$HOME/Choronai-backend}"

# docker compose shortcut (same as the README `dc` alias)
dc() {
  docker compose \
    -f "$BACK_DIR/deploy/compose.prod.yaml" \
    --env-file "$BACK_DIR/deploy/.env.production" "$@"
}

say() { printf '\n\033[1;36m==> %s\033[0m\n' "$1"; }

# --- 0. sanity checks --------------------------------------------------------
[ -d "$FRONT_DIR/.git" ] || { echo "Frontend repo not found at $FRONT_DIR"; exit 1; }
[ -d "$BACK_DIR/.git" ]  || { echo "Backend repo not found at $BACK_DIR"; exit 1; }
[ -f "$BACK_DIR/deploy/.env.production" ] || {
  echo "Missing $BACK_DIR/deploy/.env.production — copy .env.production.example and fill it in first."
  exit 1
}

# --- 1. get the latest code --------------------------------------------------
say "Updating frontend ($FRONT_DIR)"
git -C "$FRONT_DIR" pull --ff-only

say "Updating backend ($BACK_DIR)"
git -C "$BACK_DIR" pull --ff-only

# --- 2. build the new images (old containers keep serving) -------------------
say "Building new images (this can take a few minutes)"
dc build api front

# --- 3. run database migrations with the new image ---------------------------
# The old containers are still serving while migrations add columns/tables, so
# a failed migration stops here instead of replacing the API with code the
# database cannot serve yet.
say "Running database migrations"
dc run --rm --no-deps -T api php artisan migrate --force

# --- 4. switch to the new containers -----------------------------------------
say "Restarting containers"
dc up -d --no-build

# --- 5. show the result ------------------------------------------------------
say "Done. Current containers:"
dc ps

echo
echo "If the site misbehaves, check logs:  ~/Choronai-backend/deploy/deploy.sh is done,"
echo "  cd ~/Choronai-backend && docker compose -f deploy/compose.prod.yaml --env-file deploy/.env.production logs -f --tail 100 api front web"
