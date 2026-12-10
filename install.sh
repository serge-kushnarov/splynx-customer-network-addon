#!/usr/bin/env bash
# Splynx Customer Network add-on: install or update on the Splynx server.
#
#   sudo ./install.sh              install, or update when it is already installed; asks for the settings
#   sudo ./install.sh --yes        the same without questions (suggested settings are used)
#   ./install.sh --dry-run         show what would be done, change nothing
#   ./install.sh --help            all options
#
# Run it from the cloned repository on the Splynx server. Every step is safe to repeat.
set -Eeuo pipefail

MODULE=splynx_addon_customer_network
SPLYNX=/var/www/splynx
TARGET=$SPLYNX/addons/splynx-addon-customer-network
BASE=$SPLYNX/addons/splynx-addon-base-2
NGINX_SRC=build/package-files/etc/nginx/sites-available/splynx-customer-network.addons
NGINX_DST=/etc/nginx/sites-available/splynx-customer-network.addons
CRON_SRC=build/package-files/etc/cron.d/splynx-customer-network
CRON_DST=/etc/cron.d/splynx-customer-network
BACKUPS=/var/backups/splynx-customer-network
SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)

MODE=auto
DRY=0
YES=0
FIX_DEPS=0
CONFIGURE_ARGS=()

usage() {
  cat <<'EOF'
Usage: sudo ./install.sh [options]

  --install          first installation (default when the add-on is not installed yet)
  --update           update the code of an installed add-on: keeps its API key, settings and ping history,
                     does not restart nginx
  --yes              no questions: settings that are empty get the suggested values
  --fix-deps         install missing dependencies without asking (apt-get; see README "Dependencies")
  --dry-run          run the checks and print the steps, change nothing (can run without root);
                     to preview the settings on an installed add-on: ./yii setup/configure --dryRun=1
  --product=ID --stock-new=ID --stock-customer=ID --type=ID --group=ID --vendor=ID --roles=a,b
                     set these settings instead of the suggested ones
  --force-settings   replace settings that are already filled in
  -h, --help         this help
EOF
}

for arg in "$@"; do
  case $arg in
    --install) MODE=install ;;
    --update) MODE=update ;;
    --yes|-y) YES=1 ;;
    --dry-run) DRY=1 ;;
    --fix-deps) FIX_DEPS=1 ;;
    --force-settings) CONFIGURE_ARGS+=(--force=1) ;;
    --product=*|--stock-new=*|--stock-customer=*|--type=*|--group=*|--vendor=*|--roles=*)
      key=${arg%%=*}; key=${key#--}
      case $key in
        stock-new) key=stockNew ;;
        stock-customer) key=stockCustomer ;;
      esac
      CONFIGURE_ARGS+=("--$key=${arg#*=}") ;;
    -h|--help) usage; exit 0 ;;
    *) echo "Unknown option: $arg" >&2; usage >&2; exit 2 ;;
  esac
done

step() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
ok() { printf '    ok   %s\n' "$*"; }
warn() { printf '    \033[33mwarn\033[0m %s\n' "$*"; }
done_() { [ "$DRY" = 1 ] || ok "$@"; }
die() { printf '\n\033[31mERROR:\033[0m %s\n' "$*" >&2; exit 1; }
run() {
  if [ "$DRY" = 1 ]; then printf '    would run: %s\n' "$*"; else "$@"; fi
}
# ./yii in the installed add-on: as root (Splynx registration) or as splynx (everything that may write runtime/).
yii() {
  if [ "$DRY" = 1 ]; then printf '    would run: ./yii %s\n' "$*"; else (cd "$TARGET" && ./yii "$@"); fi
}
yii_splynx() {
  if [ "$DRY" = 1 ]; then printf '    would run as splynx: ./yii %s\n' "$*"; else (cd "$TARGET" && runuser -u splynx -- ./yii "$@"); fi
}
# Owner splynx for everything but a .git folder (git refuses a repository owned by another user).
own() {
  if [ "$DRY" = 1 ]; then printf '    would run: chown -R splynx:splynx %s (except .git)\n' "$1"; return; fi
  find "$1" -path "$1/.git" -prune -o -exec chown splynx:splynx {} +
}

# A missing dependency: offer to install it now (Enter = yes), install it with --fix-deps, or stop with the command.
dry_missing=0
ask_yes() {
  local answer
  [ -t 0 ] || return 1
  read -r -p "    $1 [Y/n] " answer
  [ -z "$answer" ] || [[ $answer =~ ^[Yy] ]]
}
fix_dep() {
  local what=$1; shift
  local shown="$*"
  shown=${shown/#apt_install/apt-get install}
  if [ "$DRY" = 1 ]; then
    warn "$what is missing; the installer will offer: $shown"
    dry_missing=$((dry_missing + 1))
    return 1
  fi
  if [ "$FIX_DEPS" = 1 ] || { [ "$YES" = 0 ] && ask_yes "$what is missing. Install it now ($shown)?"; }; then
    "$@" || die "Installing $what failed: $shown"
    return 0
  fi
  die "$what is missing. Install it with: $shown   (or run ./install.sh --fix-deps)"
}
apt_install() { DEBIAN_FRONTEND=noninteractive apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$@"; }

# ---------------------------------------------------------------- 1. checks
step "Checking the server and dependencies"
if [ "$(id -u)" != 0 ]; then
  [ "$DRY" = 1 ] || die "Run as root: sudo ./install.sh"
  warn "not root: dry run only"
fi
[ -x "$SPLYNX/system/script/addon" ] || die "Splynx not found in $SPLYNX. Run this on the Splynx server."
version=$(cat "$SPLYNX/version" 2>/dev/null || echo unknown)
if [ "$version" = unknown ]; then
  warn "Splynx version not found in $SPLYNX/version; 6.0 or newer is needed"
elif [ "$(printf '6.0\n%s\n' "$version" | sort -V | head -1)" != 6.0 ]; then
  die "Splynx $version is too old: 6.0 or newer is needed. Update Splynx first (Administration -> Updates)."
else
  ok "Splynx $version"
fi

if [ -f "$BASE/vendor/autoload.php" ] || fix_dep "Splynx add-on base (splynx-addon-base-2)" apt_install splynx-addon-base-2; then
  [ -f "$BASE/vendor/autoload.php" ] && ok "splynx-addon-base-2" || [ "$DRY" = 1 ] || die "splynx-addon-base-2 is still missing in $BASE"
fi

command -v php >/dev/null || die "php not found: this does not look like a Splynx server"
php_version=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
if php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' || fix_dep "PHP SQLite (ping history)" apt_install "php${php_version}-sqlite3"; then
  if php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'; then ok "PHP $php_version with pdo_sqlite"; elif [ "$DRY" = 0 ]; then die "pdo_sqlite still not loaded after installing php${php_version}-sqlite3"; fi
fi

if command -v rsync >/dev/null || fix_dep "rsync" apt_install rsync; then
  command -v rsync >/dev/null && ok "rsync"
fi

if [ "$(systemctl is-active cron 2>/dev/null)" = active ] || fix_dep "the cron service (runs the ping history collector)" systemctl enable --now cron; then
  [ "$(systemctl is-active cron 2>/dev/null)" = active ] && ok "cron running"
fi

if grep -qs 'splynx-\*\.addons' /etc/nginx/sites-available/splynx; then
  ok "nginx includes sites-available/splynx-*.addons"
else
  warn "the Splynx nginx site does not include sites-available/splynx-*.addons (not changed automatically: it is Splynx's own file)."
  warn "Add this line inside its server { } block, then run nginx -t and systemctl reload nginx:"
  warn "    include sites-available/splynx-*.addons;"
fi
if [ "$DRY" = 1 ] && [ "$dry_missing" -gt 0 ]; then
  warn "$dry_missing dependency(ies) missing: the real run offers to install them (or use --fix-deps)"
fi
[ -f "$SRC/commands/InstallController.php" ] || die "Run install.sh from the add-on folder (commands/InstallController.php not found next to it)."

if [ "$MODE" = auto ]; then
  if [ -f "$TARGET/config/params.php" ]; then MODE=update; else MODE=install; fi
fi
if [ "$MODE" = update ] && [ ! -f "$TARGET/config/params.php" ]; then
  die "--update: the add-on is not installed in $TARGET yet. Run without --update."
fi
ok "mode: $MODE"

# ---------------------------------------------------------------- 2. files
step "Copying the add-on to $TARGET"
backup=
if [ "$MODE" = update ]; then
  backup="$BACKUPS/$(date +%Y%m%d-%H%M%S).tgz"
  run install -d -m 700 "$BACKUPS"
  # The backup holds config/params.php with the API key: readable by root only. The nginx and cron files go with it.
  if [ "$DRY" = 1 ]; then
    printf '    would run: tar -czf %s (add-on without runtime/, nginx and cron files)\n' "$backup"
  else
    (umask 077 && tar -czf "$backup" -C / --exclude='var/www/splynx/addons/splynx-addon-customer-network/runtime' \
      "${TARGET#/}" $( [ -f "$NGINX_DST" ] && echo "${NGINX_DST#/}" ) $( [ -f "$CRON_DST" ] && echo "${CRON_DST#/}" ))
    ok "backup $backup"
    # From here on, a failure prints how to go back (runtime/ with the ping history is left as it is).
    restore="sudo find $TARGET -mindepth 1 -maxdepth 1 ! -name runtime -exec rm -rf {} + && sudo tar -xzf $backup -C / && sudo nginx -t && sudo systemctl reload nginx"
    for service in $(systemctl list-units --type=service --state=running --no-legend 'php*-fpm.service' 2>/dev/null | awk '{print $1}'); do
      restore="$restore && sudo systemctl reload $service"
    done
    trap 'printf "\n\033[31mThe update stopped.\033[0m To go back to the previous version:\n  %s\n" "$restore" >&2' ERR
  fi
fi
if [ "$SRC" = "$TARGET" ]; then
  ok "already in place"
else
  run install -d -o splynx -g splynx "$TARGET"
  # --delete: a file removed from the add-on is removed on the server too. Kept: API key, settings files, runtime/.
  run rsync -a --delete --exclude=/.git --exclude=/config/params.php --exclude=/config/config.ini.php \
    --exclude=/config/dev.php --exclude=/runtime --exclude=/web/assets --exclude='._*' "$SRC/" "$TARGET/"
  done_ "files copied"
fi
run install -d -o splynx -g splynx "$TARGET/runtime" "$TARGET/runtime/logs" "$TARGET/web/assets"
own "$TARGET"

# ---------------------------------------------------------------- 3. nginx
step "nginx: location /customer-network"
nginx_changed=0
if cmp -s "$SRC/$NGINX_SRC" "$NGINX_DST"; then
  ok "$NGINX_DST is up to date"
elif [ "$DRY" = 1 ]; then
  printf '    would write %s and run nginx -t (the old file is put back if the test fails)\n' "$NGINX_DST"
else
  old_nginx=$(mktemp)
  had_nginx=0
  if [ -f "$NGINX_DST" ]; then cp -p "$NGINX_DST" "$old_nginx"; had_nginx=1; fi
  install -m 644 "$SRC/$NGINX_SRC" "$NGINX_DST"
  if ! nginx -t -q; then
    if [ "$had_nginx" = 1 ]; then cp -p "$old_nginx" "$NGINX_DST"; else rm -f "$NGINX_DST"; fi
    rm -f "$old_nginx"
    die "nginx -t failed with the new $NGINX_DST; the previous state is restored and nginx was not touched."
  fi
  rm -f "$old_nginx"
  nginx_changed=1
  ok "$NGINX_DST written, nginx -t passed"
fi

# ---------------------------------------------------------------- 4. Splynx registration
if [ "$MODE" = install ]; then
  step "Registering the add-on in Splynx (API key, permissions, module, tab)"
  warn "./yii install is the standard Splynx add-on installer; it restarts nginx at the end (a second or two)"
  if [ "$YES" = 1 ]; then yii install --interactive=0; else yii install; fi
  own "$TARGET"
else
  step "Updating the API key permissions"
  yii install/permissions
  if [ "$nginx_changed" = 1 ]; then
    run systemctl reload nginx
    done_ "nginx reloaded (graceful, only because its file changed)"
  else
    ok "nginx not touched"
  fi
fi

step "Loading the settings page (fields and hints)"
run "$SPLYNX/system/setup/setup" reload-configs "--moduleName=$MODULE"

# ---------------------------------------------------------------- 5. settings
step "Settings for adding devices"
if [ "$YES" = 1 ]; then
  CONFIGURE_ARGS+=(--interactive=0)
  echo "    Without questions: only settings matched by name are filled in; the others stay empty."
else
  echo "    For each setting: the Splynx list, a suggestion, Enter to accept it."
fi
if ! yii_splynx setup/configure "${CONFIGURE_ARGS[@]}"; then
  warn "settings not saved; run it again later: cd $TARGET && sudo -u splynx ./yii setup/configure"
fi

# ---------------------------------------------------------------- 6. cron
step "Cron: ping history collector (every minute, user splynx)"
if cmp -s "$SRC/$CRON_SRC" "$CRON_DST"; then
  ok "$CRON_DST is up to date"
else
  run install -m 644 "$SRC/$CRON_SRC" "$CRON_DST"
  done_ "$CRON_DST written"
fi

# ---------------------------------------------------------------- 7. reload PHP
step "Reloading PHP-FPM (new code and settings page)"
for service in $(systemctl list-units --type=service --state=running --no-legend 'php*-fpm.service' 2>/dev/null | awk '{print $1}'); do
  run systemctl reload "$service"
  done_ "$service reloaded (graceful)"
done

# ---------------------------------------------------------------- 8. check
step "Checking the installation"
yii_splynx setup/check || warn "see the lines marked FAIL above"
own "$TARGET/runtime"
trap - ERR

if [ "$DRY" = 1 ]; then
  printf '\nDry run (%s): nothing was changed.\n' "$MODE"
  exit 0
fi
cat <<EOF

Done ($MODE).
  The tab:      open any customer in Splynx -> CPE & Network
  Settings:     Config -> Modules list -> Customer Network -> Edit (every field has an "i" hint)
  Check again:  cd $TARGET && sudo -u splynx ./yii setup/check
EOF
if [ -n "$backup" ]; then
  echo "  Backup:       $backup"
fi
