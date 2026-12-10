# Splynx Customer Network Add-on

[![Splynx 6.0+](https://img.shields.io/badge/Splynx-6.0%2B-1f6feb)](https://splynx.com)
[![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777bb4?logo=php&logoColor=white)](#dependencies)
[![Yii2](https://img.shields.io/badge/Yii2-add--on%20base-0073bb)](#how-it-works)
[![No Composer dependencies](https://img.shields.io/badge/dependencies-none-brightgreen)](#dependencies)
[![One-script install](https://img.shields.io/badge/install-one%20script-success)](#installation)
[![Status: prototype](https://img.shields.io/badge/status-prototype-orange)](#splynx-customer-network-add-on)
[![License: MIT](https://img.shields.io/github/license/serge-kushnarov/splynx-customer-network-addon)](LICENSE)
[![Last commit](https://img.shields.io/github/last-commit/serge-kushnarov/splynx-customer-network-addon)](https://github.com/serge-kushnarov/splynx-customer-network-addon/commits/main)

**One tab in the Splynx customer card that shows every device the customer has on your network:
status, ping history, IP and MAC, the service it belongs to, its upstream, and the online RADIUS session.**

The add-on puts a **CPE & Network** tab next to Services, Billing and Statistics. It joins data Splynx already
keeps on three separate screens (inventory items, Hardware monitoring and the customer's internet services) into
one grid per customer. Support can see which cabin, office or tower link is down without leaving the card. A
technician can add a new CPE in one form: stock item, Hardware record, IPAM booking and ping, all in one step.

![CPE & Network tab](docs/screenshots/01-devices-table.jpg)

> **Status: prototype.** It has been run on a Splynx 6.0 test installation and is built for one real workflow: compound
> customers with 6–20 devices on one service. Splynx services and billing are never changed by the add-on.

---

## Contents

- [Why](#why)
- [Features](#features)
- [Screenshots](#screenshots)
- [Dependencies](#dependencies)
- [Installation](#installation)
  - [Installation with an AI assistant](#installation-with-an-ai-assistant)
- [Updating](#updating)
- [Uninstalling](#uninstalling)
- [Troubleshooting](#troubleshooting)
- [Settings](#settings)
- [API key permissions](#api-key-permissions)
- [What the add-on writes to Splynx](#what-the-add-on-writes-to-splynx)
- [How it works](#how-it-works)
- [Tests](#tests)
- [Limitations](#limitations)
- [Project layout](#project-layout)

## Why

In Splynx a customer's network is spread over several places:

| Where | What it holds |
|---|---|
| Customers → Services | the internet service, its IP and routed networks |
| Inventory → Items | the CPE assigned to the customer (MAC in barcode or serial) |
| Networking → Hardware | the monitored device: IP, ping, upstream |
| Networking → IPv4 networks | the IPAM row of the address |
| Customers → Online | the RADIUS session |

Nothing ties them together on the customer card. For a business or compound customer with many devices on one
service, "which building is down?" means opening several screens and matching IPs by hand. This add-on does the
matching and shows the answer in one table.

## Features

**The device grid**
- One row per inventory item assigned to the customer **and its sub-accounts**, joined to the Hardware device the
  item is linked to.
- **Status** badge (Good, Down, No recent check) with the time of the last check on hover or tap.
- **Availability bar** for the last 24 hours or 7 days, built from the Splynx ping checks. Green means every check
  was answered, orange means some were lost, red means none were answered, grey means there was no data.
  Each device has a **Chart** button with hourly bars for 7 days.
- **IP / MAC** in one column with copy buttons. The IP becomes a link when *Direct access* (HTTP or HTTPS) is set
  for the device.
- **Service** the device belongs to: by IP inside the service's address or routed networks, or by MAC for a
  service whose IP comes from RADIUS.
- **Model / Upstream**: the upstream device is a link to its Hardware page.
- Sub-account devices carry the sub-account's login as a label, and the label opens that account's card.

**Online sessions** (loaded after the page has opened)
- Under each device's service: "● online · LOGIN · since 02:13 (by MAC)" or "no online session".
- A **Session** column in Services, and a **Session** button that opens the same fields Splynx shows in
  Statistics → Online sessions → Actions, with a link to Statistics.
- A service with no IP of its own shows the session's address, marked "from the online session".

**Adding and editing devices** (for the admin roles you allow)
- **Add device**: take a free item from stock (or create one), create the Hardware record with IP, upstream and
  ping, link them and book the IP in IPAM. It runs as one action and reports each step.
- **IP picker** over the customer's routed networks, then static, management and pool networks from IPAM. It
  offers only free addresses and warns about gateways and pools.
- **Paste many**: one device per line, checked first, then added line by line.
- **Edit**: description, MAC, upstream (with a loop check), ping, direct access. Devices listed under *Possible
  matches* can be edited too.

**The tables below the grid**
- **Addresses without a device**: service IPs and IPAM hosts of the customer that no device uses. It links to the
  IPAM network and has an in-place **Edit** of the IPAM title.
- **Possible matches (not confirmed)**: Hardware devices whose IP is inside the customer's networks but which are
  not linked to any of its items. They are matched by IP only, so check them before trusting.
- **Services**: login and status badge (both open the account's Services tab), session, IPv4, routed networks,
  MAC.
- Each section has an **i** hint that explains what it lists.

**Fast**
- The tab opens from a saved copy straight away and checks Splynx for changes in the background. It reloads only
  when something changed.
- The first open shows a light page within a second and builds the copy in the background. Online sessions and
  charts load only after the page is shown.

## Screenshots

| | |
|---|---|
| ![Availability chart](docs/screenshots/02-availability-chart.jpg) **Chart**: hourly availability for 7 days | ![Add device](docs/screenshots/03-add-device.jpg) **Add device**: stock item, IP picker, upstream, ping, direct access |
| ![Lower tables](docs/screenshots/04-addresses-matches-services.jpg) **Addresses, possible matches, services** with sessions | ![Online session](docs/screenshots/05-online-session.jpg) **Session window**: the same fields as Splynx Statistics |

The screenshots show demo data; names are blurred.

## Dependencies

Close these before installing. `install.sh` checks every one; for the ones marked **offered** it asks
*"… is missing. Install it now? [Y/n]"* and installs it on Enter (or without asking with `--fix-deps`).
`./install.sh --dry-run` lists what is missing without changing anything.

**On the server**

| Dependency | Why | If missing |
|---|---|---|
| Splynx **6.0** or newer, on this server | the add-on runs inside Splynx | stops: update Splynx first |
| Root access (`sudo`) | writes the nginx and cron files, registers the add-on | stops |
| **splynx-addon-base-2** (`/var/www/splynx/addons/splynx-addon-base-2`) | the framework every Splynx add-on runs on | **offered**: `apt-get install splynx-addon-base-2` (from the Splynx apt repository) |
| PHP **SQLite** (`pdo_sqlite`) | the ping history is kept in SQLite | **offered**: `apt-get install php8.3-sqlite3` (your PHP version) |
| **rsync** | copies the add-on and removes files a new version dropped | **offered**: `apt-get install rsync` |
| **cron** service running | runs the ping history collector every minute | **offered**: `systemctl enable --now cron` |
| nginx site of Splynx includes `sites-available/splynx-*.addons` | serves `/customer-network` | warns only: add `include sites-available/splynx-*.addons;` to Splynx's nginx site yourself (the installer never edits Splynx's own files) |

No Composer, Node or database changes are needed: the add-on has no libraries of its own.

**In Splynx** (needed to add devices; the tab shows devices without them)

| What | Where | Used for |
|---|---|---|
| A Hardware type for CPEs | Config → Networking → Hardware types | the type of each new Hardware record |
| A customer premises stock and a warehouse stock | Config → Inventory → Stocks | where new items are created and where assigned items move |
| At least one CPE product | Inventory → Products | the product of a new item when none is picked |
| The CPE vendor | Config → Networking → Vendors | the vendor of each new Hardware record |
| Roles that may add devices | Administration → Roles | the setting *Admin roles that may add and edit devices* |
| RADIUS sessions (optional) | Customers → Online | the *online / Session* column; without RADIUS it shows "no online session" |

`./yii setup/configure` (step 6 of the installer) lists what it found and leaves a setting empty when nothing fits,
so a missing item never blocks the installation: add it in Splynx and run `./yii setup/configure` again.

## Installation

One script does the whole installation: [`install.sh`](install.sh). Every step is safe to repeat.

Installing with an AI assistant? See [Installation with an AI assistant](#installation-with-an-ai-assistant).

### Step 1. Get the code onto the Splynx server

```bash
sudo git clone https://github.com/serge-kushnarov/splynx-customer-network-addon.git /opt/splynx-customer-network-addon
cd /opt/splynx-customer-network-addon
```

Or download the ZIP from GitHub (**Code → Download ZIP**), copy it to the server and unpack it.

### Step 2. Preview (optional)

```bash
./install.sh --dry-run
```

It checks the [dependencies](#dependencies), lists the missing ones and prints every step without changing
anything.

### Step 3. Install

```bash
sudo ./install.sh
```

What it does:

| # | Step | Details |
|---|---|---|
| 1 | Checks the [dependencies](#dependencies) | offers to install the missing ones (base package, PHP SQLite, rsync, cron) |
| 2 | Copies the add-on | to `/var/www/splynx/addons/splynx-addon-customer-network`, owner `splynx`; creates `runtime/logs` for the collector |
| 3 | nginx | writes `/etc/nginx/sites-available/splynx-customer-network.addons` (location `/customer-network`) and runs `nginx -t`; if the test fails, the previous file is put back and the script stops |
| 4 | Registers it in Splynx | the standard `./yii install`: creates the API key with [these permissions](#api-key-permissions), the module, the **CPE & Network** tab and the API settings. **It restarts nginx at the end** (a second or two). |
| 5 | Settings page | `reload-configs`: the settings fields with their **i** hints |
| 6 | Settings for adding devices | `./yii setup/configure` (as user `splynx`) reads your stocks, products, Hardware types, groups, vendors and admin roles from Splynx, suggests a value for each and asks you to confirm (see below) |
| 7 | Cron | `/etc/cron.d/splynx-customer-network`: the ping history collector, every minute as user `splynx` |
| 8 | PHP-FPM | graceful reload, so the new code and settings page are used at once |
| 9 | Check | `./yii setup/check` as user `splynx`: settings, API access, cron, nginx, `runtime/` writable, ping history (see [Troubleshooting](#troubleshooting)) |

Step 6 looks like this; press **Enter** to accept a suggestion or type another id:

```text
Hardware type
       1  Router
       2  Switch
       7  CPE
       8  PTMP
    suggested: 7 (CPE — Hardware type CPE)
    value, Enter to accept: [7]
...
  + Inventory product for new devices            4                                  chosen
  + Stock where new items are created            1                                  chosen
  + Stock for items on a customer                2                                  chosen
  + Hardware type                                7                                  chosen
  + Hardware group                               1                                  chosen
  + Hardware vendor                              6                                  chosen
  + Admin roles that may add and edit devices    super-administrator,administrator  chosen

Saved. Adding and editing devices are on for: super-administrator,administrator.
```

How the suggestions are made: a stock named "customer" for items on a customer, the first warehouse stock for new
items, the Hardware type named CPE, the first monitoring group, the vendor "Other", a product named CPE (else the
first product), and the roles `super-administrator` and `administrator` when they are in use.

**Without questions** (for scripts). Only settings matched by name are filled in: the customer stock, the warehouse
stock, the Hardware type CPE, the vendor "Other", the only monitoring group, a product named CPE, the roles. A guess
such as "the first product" is never written; that setting stays empty and the tab stays read-only until you set it.
Give the ids that cannot be matched by name:

```bash
sudo ./install.sh --yes --product=4 --vendor=6 --roles=super-administrator,administrator,engineer
```

Add `--fix-deps` to install missing dependencies without asking. Options: `--product`, `--stock-new`, `--stock-customer`, `--type`, `--group`, `--vendor` (ids) and `--roles`
(comma-separated role names). A setting that is already filled in is kept unless you add `--force-settings`.

### Step 4. Open it

Open any customer in Splynx → tab **CPE & Network**. The settings are in **Config → Modules list → Customer Network →
Edit**; every field has an **i** hint. You can change them there at any time, or run `sudo ./yii setup/configure`
again in the add-on folder (`sudo -u splynx ./yii setup/configure`; preview with `--dryRun=1`).

To rename the tab: Config → Modules list → Customer Network → Edit entry points → Title. Updates do not overwrite it.

### Installation with an AI assistant

If you install with an AI coding assistant (Claude Code, Codex, Cursor or similar) that can reach the Splynx server
over SSH, give it the handoff [docs/AI_INSTALL_HANDOFF.md](docs/AI_INSTALL_HANDOFF.md). It tells the assistant the
order of the steps, what to ask you before each change, and what it must never touch: the add-on's API key and
secret, Splynx's own nginx site and the Splynx database.

Paste this prompt to the assistant:

```text
Install the Splynx Customer Network add-on on my Splynx server.
Read and follow this handoff exactly:
https://github.com/serge-kushnarov/splynx-customer-network-addon/blob/main/docs/AI_INSTALL_HANDOFF.md
Start with the questions in its section 3. Ask me before every command that changes the server,
never show me or copy the API key or secret, and finish with the report from its section 8.
```

For an update, replace the first line with *Update the Splynx Customer Network add-on on my Splynx server.*

## Updating

```bash
cd /opt/splynx-customer-network-addon
sudo git pull
sudo ./install.sh --update
```

An update keeps the API key, the settings and the ping history. It **does not restart nginx**; it reloads nginx
gracefully only if the add-on's nginx file changed. What it does:

1. Saves the installed add-on, its nginx and cron files to `/var/backups/splynx-customer-network/<date>.tgz`
   (readable by root only: it holds the API key; `runtime/` is not in it and is never touched).
2. Copies the new code with `rsync --delete`: files removed from the add-on are removed on the server too.
3. Adds new API permissions (`./yii install/permissions`). It only adds; if the add-on's API key was renamed in
   Splynx, it stops and changes nothing.
4. Reloads the settings page and PHP-FPM, and runs the check.

If a step fails, the script stops and prints the exact command to go back. To roll back by hand later:

```bash
B=/var/backups/splynx-customer-network/<date>.tgz
sudo find /var/www/splynx/addons/splynx-addon-customer-network -mindepth 1 -maxdepth 1 ! -name runtime -exec rm -rf {} +
sudo tar -xzf "$B" -C /
sudo nginx -t && sudo systemctl reload nginx && sudo systemctl reload php8.3-fpm
```

API permissions added by an update stay on the key after a rollback (they are read-only list permissions or ones the
older version also used). Old backups are not deleted automatically.

## Uninstalling

```bash
sudo rm /etc/cron.d/splynx-customer-network /etc/nginx/sites-available/splynx-customer-network.addons
sudo nginx -t && sudo systemctl reload nginx
sudo rm -r /var/www/splynx/addons/splynx-addon-customer-network
```

Then, in Splynx, delete the module (Config → Modules list → Customer Network) and its API key (Administration → API
keys → Customer Network). Devices, items, Hardware and IPAM rows created through the tab stay in Splynx.

## Troubleshooting

Run the check at any time; it only reads:

```bash
cd /var/www/splynx/addons/splynx-addon-customer-network && sudo -u splynx ./yii setup/check
```

```text
  OK    Splynx version                     6.0.x
  OK    PHP SQLite (ping history)          pdo_sqlite loaded
  OK    API key in the module settings     set
  OK    Settings for adding devices        all set
  OK    API: Customers                     readable
  OK    API: Customers online              readable
  ...
  OK    Cron (ping history collector)      /etc/cron.d/splynx-customer-network
  OK    nginx location /customer-network   /etc/nginx/sites-available/splynx-customer-network.addons
  OK    runtime/ writable by splynx        /var/www/splynx/addons/splynx-addon-customer-network/runtime (owner splynx)
  OK    runtime/logs/ writable by splynx   /var/www/splynx/addons/splynx-addon-customer-network/runtime/logs (owner splynx)
  OK    Ping history                       updated 0 min ago
```

| Problem | Fix |
|---|---|
| `API: … refused` | The key lacks a permission: `sudo ./yii install/permissions` |
| `install/permissions`: "is not the key in the module settings" | The add-on's API key was renamed: give it back the title *Customer Network (prototype)* in Administration → API keys |
| `API not reachable` | Wrong **API domain** in the settings: use the server's local address, e.g. `http://127.0.0.1/` |
| The tab is read-only | Some settings are empty, or your role is not in **Admin roles that may add and edit devices** |
| Sessions show "session not checked" | The key lacks *Customers online*: `sudo ./yii install/permissions` |
| Availability bars stay grey | Ping is off for the device, or cron is not running; see `runtime/logs/collect.err` |
| `runtime/… writable by splynx` fails | `sudo chown -R splynx:splynx /var/www/splynx/addons/splynx-addon-customer-network/runtime` |
| The tab shows a 404 | The nginx location is missing: run `sudo ./install.sh --update` |
| New settings fields do not appear | `sudo /var/www/splynx/system/setup/setup reload-configs --moduleName=splynx_addon_customer_network`, then reload PHP-FPM |

## Settings

Config → Modules list → **Customer Network** → Edit. Each field has an **i** hint in Splynx. The installer fills in the
API fields, and `./yii setup/configure` suggests the rest (see [Installation, step 3](#step-3-install)).

![Add-on settings with hints](docs/screenshots/06-settings.jpg)
*The settings page with a hint open. The API key and secret are hidden in this screenshot.*

| Setting | What it is for |
|---|---|
| **API domain** | Address at which the add-on calls the Splynx API of this server. Use the local address (for example `http://127.0.0.1/`), not the public URL. |
| **API key / API secret** | The add-on's own API key (Administration → API keys → Customer Network). Its permissions decide what the tab can read and change. |
| **Inventory product for new devices** | Product given to a new item when a device is added without a stock item or a product picked in the form. Inventory → Products. |
| **Stock where new items are created** | Stock in which the tab creates a new item for a device that was not taken from stock. Inventory → Stocks. |
| **Stock for items on a customer** | Stock to which an item moves when it is assigned to a customer, normally the customer premises stock. |
| **Hardware type** | Type of the Hardware record created for each new device. Config → Networking → Hardware types (for example CPE). |
| **Hardware group** | Monitoring group of each new Hardware record. |
| **Hardware vendor** | Vendor (producer) of each new Hardware record. |
| **Admin roles that may add and edit devices** | Comma-separated Splynx role names. These roles can add, edit, set IPAM titles and direct access; everyone else sees the tab read-only. Empty means nobody can change anything. |

Direct access (HTTP or HTTPS per device) is set in the Add and Edit forms and kept in the add-on
(`runtime/direct-access.json`), not in Splynx.

## API key permissions

The add-on works only through the Splynx API, with its own key. The installer sets exactly these permissions:

| Splynx API | Actions | Why |
|---|---|---|
| Administrators | index, view | the signed-in admin's role and partner |
| Customers | index, view | the customer, its sub-accounts, partner |
| Customer internet services | index, view | service IPs, routed networks, MAC |
| Inventory items | index, view, add, update, link hardware | the customer's devices; add and assign items |
| Inventory products | index, view | product names and models |
| Networking → Monitoring (Hardware) | index, view, add, update | status, ping, upstream; create and edit devices |
| Networking → IPv4 networks | index, view | the IPAM network of an address |
| Networking → IPv4 IPs | index, view, update | book an address, set its title |
| Customers online | index, view | online RADIUS sessions |
| Config → Stocks, Hardware types, groups, vendors | index | the lists `./yii setup/configure` suggests settings from |

There are **no delete permissions**, and the key has no access to billing, finance or tickets.

## What the add-on writes to Splynx

Only when an admin with a write role presses **Save**:

| Action | Splynx changes |
|---|---|
| Add device | Hardware record (IP, upstream, model, type, group, vendor, partner, location), inventory item (new or from stock) assigned to the customer and linked to the Hardware, IPAM row (title, customer, used), ping on. |
| Edit device | Hardware title, upstream and ping; the item's MAC (barcode). |
| Edit IPAM title | The title of that one IPAM row. |

Services, tariffs, invoices and payments are never touched. If a step of *Add device* fails after the Hardware was
created, the Hardware is renamed `[unlinked] …` and the error is shown. Nothing is deleted. Every write is logged
in `runtime/logs/writes.log` (admin, customer, what changed).

## How it works

```
Splynx customer card ──iframe──> /customer-network/?customer_id=N
                                     │
          saved copy (runtime/page-cache) ──> page in ~0.1 s
                                     │  background: network/refresh  (reads Splynx, reloads only on change)
                                     │  after load:  network/sessions (Customers online)
                                     │  on demand:   network/chart    (ping history)
                                     ▼
                         Splynx REST API (add-on key)

cron, every minute: ./yii history/collect ──> runtime/ping-history.sqlite (15-minute buckets, 31 days)
```

- **Matching.** A row is an inventory item assigned to the customer or a sub-account. Its Hardware comes from the
  item's link. Its service is the account's service whose IP or routed network holds the device IP, else the one
  with the device's MAC. A session is matched by MAC, else by IP, within the same account.
- **Ping history.** Splynx pings Hardware about every 3 minutes but keeps no history in the API. The collector
  stores each new check, and the bars and chart are drawn from it. Splynx stores no latency, so the chart shows
  answered checks, not milliseconds.
- **Speed.** Each Splynx API call costs about 0.2 s, so the tab is served from a saved copy that the background
  refresh keeps current. Writes drop the copy.
- **Access.** Partner-scoped admins see only customers of their partner. Writes need a role listed in the settings.

## Tests

The pure parts (IP and MAC parsing, network maths, ping buckets, IP picker, session matching, page cache, settings suggestions) have
plain PHP tests with no framework:

```bash
php tests/NetTest.php
php tests/PingHistoryTest.php
php tests/SetupDefaultsTest.php
```

## Limitations

- Prototype. Tested on one Splynx 6.0 installation with demo data.
- *Possible matches* are found by IP only, in networks up to /24.
- The ping history starts when the cron job is installed. Gaps mean the collector or the Splynx pinger was not
  running.
- Direct access settings live in the add-on, not in Splynx.
- No delete: devices are removed in Splynx itself.

## Project layout

| Path | What it does |
|---|---|
| `install.sh` | installs and updates the add-on on the Splynx server |
| `controllers/NetworkController.php` | the page and its JSON endpoints: add, edit, check, ipam-title, refresh, sessions, chart, ip-networks, free-ips |
| `models/CustomerNetwork.php` | reads and joins items, Hardware, services and IPAM for one customer |
| `models/DeviceWriter.php` | add and edit through the API, with checks and an audit line per write |
| `models/Ipam.php` | finds an address's IPAM network and row, picks free addresses, books and titles rows |
| `models/Settings.php` | module settings and write roles |
| `components/PingHistory.php` | SQLite ping history: buckets, bars, hourly chart |
| `components/Sessions.php` | matches online sessions to devices and services |
| `components/PageCache.php` | the saved copy of each customer's tab |
| `components/DirectAccess.php` | HTTP / HTTPS link per device |
| `components/Net.php` | IP, MAC and network helpers |
| `commands/InstallController.php` | Splynx registration: API key and permissions, module, tab; `install/permissions` for updates |
| `commands/SetupController.php` | `setup/configure` (suggests and saves the settings) and `setup/check` (read-only health check) |
| `components/SetupDefaults.php` | how the settings are suggested from the Splynx lists |
| `commands/HistoryController.php` | `./yii history/collect`, the ping collector |
| `config/config.json` | module settings schema with the **i** hints |
| `views/network/*.twig`, `web/js/*.js` | the tab, forms, tips, chart, sessions, background refresh |

## License

[MIT](LICENSE).
