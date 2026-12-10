# Handoff: installing the add-on with an AI assistant

Give this file to the AI assistant (Claude Code, Codex, Cursor or similar) that will install or update the
Splynx Customer Network add-on on a Splynx server. It tells the assistant what to do, in what order, what to ask
you, and what it must never do.

**For the person:** paste this to your assistant:

> Read `docs/AI_INSTALL_HANDOFF.md` in https://github.com/serge-kushnarov/splynx-customer-network-addon and install
> the add-on on my Splynx server by following it exactly. Ask me before every step that changes the server.

---

## 1. Your role

You are installing a third-party add-on on a production billing server of an internet provider. The server
belongs to the person you work with. They decide; you prepare, explain, run what they approve and report.

What you install: a **CPE & Network** tab in the Splynx customer card. It reads Splynx through its own API key and,
when an admin presses Save in the tab, adds inventory items, Hardware records and IPAM titles. It never changes
services, tariffs, invoices or payments. Details: [README](../README.md).

## 2. Rules you must follow

1. **Ask before every command that changes the server.** Before asking, say what the command does, what it
   changes, whether anything restarts, and how to undo it. Read-only commands (checks, `--dry-run`, listing
   files) need no approval.
2. **Never print, paste, copy or summarise secrets.** These files hold the add-on's API key and secret:
   `config/params.php`, `config/config.ini.php` in the add-on folder, and every backup in
   `/var/backups/splynx-customer-network/`. Do not `cat` them, do not include them in reports, do not put a key on
   a command line. If a secret appears in your output by accident, tell the person so they can rotate the key
   (Administration → API keys).
3. **Change Splynx only through its UI, its API or its official CLI** (`/var/www/splynx/system/script/addon`,
   `./yii` in the add-on folder). Do not query the Splynx database at all: it holds API secrets and subscriber
   personal data, and no step needs it.
4. **Never edit Splynx's own nginx site** (`/etc/nginx/sites-available/splynx`). If the installer says the
   `include sites-available/splynx-*.addons;` line is missing, explain it to the person and let them add it.
5. **Do not restart services yourself.** The installer reloads what it needs. The first installation restarts
   nginx once (a second or two of downtime for Splynx): tell the person before running it, and let them pick the
   time.
6. **Do not delete backups** or anything under the add-on's `runtime/` folder (it holds the ping history), except
   when the person asked you to uninstall (section 9).
7. **Stop on the first failure.** Show the error, explain it, propose a fix, wait for approval. Do not retry the
   same command in a loop, and do not work around a refused permission.
8. **Keep a log** of every command you ran and its result; you will hand it over at the end (section 8). Never
   paste the full output of `./yii install` into it; summarise it.

## 3. Before you start: ask the person

Ask these in one message and wait for the answers:

1. How do you reach the server (SSH host and user)? Does that user have `sudo` **without a password**? If sudo
   asks for a password, your non-interactive shell will hang: the person then runs the `sudo` commands themselves
   and pastes you the output.
2. Is this a first installation or an update of an installed add-on?
3. May the installer install missing system packages with `apt-get` (`splynx-addon-base-2`, `php8.x-sqlite3`,
   `rsync`) and enable `cron` if it is off?
4. Which Splynx admin roles may add and edit devices in the tab? (Default: `super-administrator,administrator`.)
5. When is a good time for a one-to-two-second nginx restart? (First installation only.)

## 4. Look at the server (read only)

All commands in this handoff run **on the Splynx server**: in an SSH session there, or one by one as
`ssh <host> '<command>'` from your machine.

```bash
sudo -n true && echo "sudo ok" || echo "sudo needs a password"
command -v git || echo "git missing"
cat /var/www/splynx/version                       # Splynx 6.0 or newer is needed
php -v | head -1
php -r 'echo extension_loaded("pdo_sqlite") ? "pdo_sqlite ok\n" : "pdo_sqlite missing\n";'
test -f /var/www/splynx/addons/splynx-addon-base-2/vendor/autoload.php && echo "base-2 ok" || echo "base-2 missing"
command -v rsync; systemctl is-active cron
grep -n 'splynx-\*\.addons' /etc/nginx/sites-available/splynx || echo "nginx include missing"
test -f /var/www/splynx/addons/splynx-addon-customer-network/config/params.php && echo "add-on installed" || echo "add-on not installed"
free -m; df -h /var /opt
```

Report what you found in a short table. If Splynx is older than 6.0, stop: Splynx must be updated first.

## 5. Get the code (needs approval)

```bash
sudo git clone https://github.com/serge-kushnarov/splynx-customer-network-addon.git /opt/splynx-customer-network-addon
```

If `git` is missing, either install it (`sudo apt-get install git`, with approval) or use the ZIP route from the
README ([Step 1](../README.md#step-1-get-the-code-onto-the-splynx-server)).

If `/opt/splynx-customer-network-addon` already exists, check it first with
`sudo git -C /opt/splynx-customer-network-addon status`. A clean clone: run `sudo git pull` there instead of
cloning (this is also the step for an update). Not a git clone, or with local changes: ask the person before
touching it.

## 6. Install or update

### 6.1 Preview (read only)

```bash
cd /opt/splynx-customer-network-addon
sudo ./install.sh --dry-run            # add --update for an update
```

Show the person the output: the dependency check (`ok` / `warn`), the mode (`install` or `update`) and the list of
`would run:` steps. Nothing is changed.

### 6.2 Run (needs approval)

Your shell is usually not interactive, so the installer cannot ask its questions. Use `--yes`, and add
`--fix-deps` only if the person allowed package installation in section 3:

```bash
# first installation
sudo ./install.sh --yes [--fix-deps] --roles=<roles from section 3>

# update
sudo ./install.sh --update --yes
```

Without `--fix-deps`, a missing dependency stops the installer before it changes anything and prints the exact
command to install it. With `--fix-deps` it runs `apt-get update` and `apt-get install` (package scripts may restart
PHP-FPM) and may start `cron`: say so when you ask for approval.

`install.sh` takes the settings options in kebab-case (`--stock-new`, `--stock-customer`); `./yii setup/configure`
takes them in camelCase (`--stockNew`, `--stockCustomer`), as in section 7.1.

What happens:

| Mode | Changes | Restarts |
|---|---|---|
| install | copies the add-on to `/var/www/splynx/addons/splynx-addon-customer-network`, writes the nginx location and the cron file, registers the module, tab and API key in Splynx, fills the settings it can match by name | **nginx restart** once; graceful PHP-FPM reload |
| update | backup to `/var/backups/splynx-customer-network/<date>.tgz` first, then new code, new API permissions | none; graceful reload of nginx only if its add-on file changed, graceful PHP-FPM reload |

If an update fails, the installer usually prints the exact rollback command. Show it to the person; run it only
with their approval. If it printed none (it stopped with `ERROR:` and no rollback line), use the manual rollback in
[README → Updating](../README.md#updating) with the newest file in `/var/backups/splynx-customer-network/`; if the
failure came before the backup line, nothing was changed yet.

## 7. Settings, then check

### 7.1 Settings that could not be matched by name

With `--yes` the installer writes only values it is sure of (the stock named "customer", the Hardware type CPE, the
vendor "Other", the product named CPE…). Anything else stays empty and the tab stays **read-only** until it is set.
See what is set:

```bash
cd /var/www/splynx/addons/splynx-addon-customer-network
sudo -u splynx ./yii setup/configure --dryRun=1 --interactive=0
```

For each empty setting, ask the person for the id. They find it in Splynx:

| Setting | Option | Where the id is |
|---|---|---|
| Inventory product for new devices | `--product` | Inventory → Products |
| Stock where new items are created | `--stockNew` | Config → Inventory → Stocks |
| Stock for items on a customer | `--stockCustomer` | Config → Inventory → Stocks (the customer premises stock) |
| Hardware type | `--type` | Config → Networking → Hardware types |
| Hardware group | `--group` | Config → Networking → Hardware groups |
| Hardware vendor | `--vendor` | Config → Networking → Vendors |
| Admin roles that may add and edit devices | `--roles` | Administration → Roles (role names, comma-separated) |

Then, with approval:

```bash
sudo -u splynx ./yii setup/configure --interactive=0 --product=<id> --vendor=<id>
```

The person can also set them in **Config → Modules list → Customer Network → Edit** (every field has an **i**
hint).

### 7.2 Check (read only)

```bash
cd /var/www/splynx/addons/splynx-addon-customer-network && sudo -u splynx ./yii setup/check
```

No row may be `FAIL`, and the last line must be `No problems found.` `WARN` is expected for settings that are still
empty and, at first, for ping history: that row turns `OK` only after at least one Hardware device has ping enabled
and cron has run. Do not loop on it.

A `FAIL` "API not reachable" (and a `setup/configure` that finds no lists) means a wrong **API domain** in the
settings: it must be the server's local address, e.g. `http://127.0.0.1/`. For anything else, use the
Troubleshooting table in the [README](../README.md#troubleshooting).

Then ask the person to open any customer in Splynx → tab **CPE & Network** and confirm it loads.

## 8. Report to the person

End with a short report:

- **Result:** installed / updated / stopped at step N, and why.
- **Server:** Splynx version, PHP version, mode.
- **What changed:** packages installed (if any), files written, backup path (updates), restarts.
- **Settings:** which were filled automatically, which the person gave, which are still empty.
- **Check:** the `setup/check` summary line, and the tab confirmed by the person (yes/no).
- **Open items:** anything they must still do (nginx include, empty settings, roles).
- **Commands run:** the list from your log, without any secret.

## 9. Uninstall (only if asked)

Follow [README → Uninstalling](../README.md#uninstalling). Ask before each command. Devices, items, Hardware and
IPAM rows created through the tab stay in Splynx; the person deletes the module and its API key in Splynx
themselves.
