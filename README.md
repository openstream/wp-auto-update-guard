# Openstream Auto-Update Guard

A WordPress must-use plugin that keeps sites up to date automatically – without the
risky part. It turns WordPress' built-in auto-updater on, then vetoes every update
that is likely to break a site.

- **Core:** minor and security releases only (e.g. 6.8.2 → 6.8.3), never a major release.
- **Plugins and themes:** only within the same major version (9.4 → 9.8, not 9.x → 10.0).
- **Translations:** along with core/plugin/theme updates, otherwise at most once a week.
- **Inactive plugins/themes:** always updated (they are not loaded and cannot break the site).
- **Works in Git checkouts:** WordPress normally disables auto-updates silently as soon as
  it finds a `.git` directory. This plugin lifts that block and can commit and push every
  update straight from production.

## Requirements

- WordPress 5.6+ (per-plugin/theme auto-update toggles), PHP 7.4+
- A working WP-Cron (or a real cron job calling `wp cron event run --due-now`)
- For the Git feature: `exec()` enabled, `git` on the server, push access from the server
  (e.g. a deploy key)

## Installation

The short version: copy `openstream-auto-updates.php` to `wp-content/mu-plugins/`. On a site
whose install directory is a Git repository, follow the steps below – the plugin commits
everything that is not ignored, so the working tree must be clean before it starts.

The plugin is only active when `wp_get_environment_type()` is `production` (the WordPress
default if `WP_ENVIRONMENT_TYPE` is not set) and the site does not run in DDEV
(`IS_DDEV_PROJECT` or a `*.ddev.site` host). Local and staging copies stay untouched
without any configuration.

### 1. Check the site (read-only)

In the WordPress install directory on production:

```bash
wp core version; php -v | head -1        # WordPress 5.6+ and PHP 7.4+ required
git status --short | head -20             # must be empty
git fetch -q && git status -sb | head -1  # must not be behind origin
git remote -v                             # the server must be able to push here
wp config get WP_ENVIRONMENT_TYPE 2>/dev/null || echo "not set = production"
crontab -l 2>/dev/null | grep -i cron     # real cron job for WP-Cron?
```

Go on only if WordPress is 5.6 or newer, the working tree is clean and the branch is not
behind `origin` (otherwise `git pull --ff-only` first). On WordPress below 5.5 the plugin
causes a fatal error. Also check:

- Hosting tools that update on their own (e.g. Plesk WP Toolkit) – detach the site there.
- Staging copies that share the branch – set `WP_ENVIRONMENT_TYPE` to `'staging'` there.

### 2. Configure `wp-config.php`

Back up the file **outside** the document root (a backup inside it would be untracked and
reported by mail as a manual change after the next update run), then add the constants you need (see
[Configuration](#configuration)). This is the setup openstream uses on its client sites:

```bash
cp wp-config.php ~/wp-config.backup-$(date +%Y%m%d).php
wp config set OPENSTREAM_AUTO_UPDATE_TICKET 'JIRATICKET-ID'    # open Jira update ticket, only for Git sites
wp config set OPENSTREAM_AUTO_UPDATE_EMAIL 'info@openstream.ch'  # always info@openstream.ch
wp config set OPENSTREAM_AUTO_UPDATE_NOTIFY_ADMIN false --raw    # no mails to the client
# OPENSTREAM_DASHBOARD_TOKEN: openstream sets it from the update dashboard
# ("Token einrichten" button), which writes it into wp-config directly.
```

Clients get no update mails; they receive a monthly report built from the
[update log](#update-log) instead. That is also why `OPENSTREAM_AUTO_UPDATE_CONTACT`,
`…_TEAM`, `…_GREETING` and `…_FORMAL` are not set: they only change the wording of mails
the client never sees.

Optional, per site:

```bash
wp config set OPENSTREAM_AUTO_UPDATE_MAX_RISK 'low'              # euronatur-shop.com: only low-risk updates
wp config set OPENSTREAM_AUTO_UPDATE_EXCLUDE 'w3-total-cache'    # never update these slugs automatically
wp config set OPENSTREAM_AUTO_UPDATE_GOODLAYERS true --raw       # koerpersprache-training.ch: GoodLayers theme plugins
wp config set OPENSTREAM_AUTO_UPDATE_TGMPA true --raw            # petalane.ch: plugins bundled with the Goya theme
```

Keep tokens out of chats, tickets and shell histories you share.

### 3. Install the plugin and commit it

```bash
mkdir -p wp-content/mu-plugins
curl -fsSL https://raw.githubusercontent.com/openstream/wp-auto-update-guard/main/openstream-auto-updates.php \
  -o wp-content/mu-plugins/openstream-auto-updates.php
git add wp-content/mu-plugins/openstream-auto-updates.php
git commit -m "JIRATICKET-ID: Add Openstream Auto-Update Guard" -- wp-content/mu-plugins/openstream-auto-updates.php
git push origin HEAD
```

Commit only the plugin file; anything else lying around belongs to someone else.

### 4. Verify

```bash
wp eval 'var_dump(has_filter("automatic_updates_is_vcs_checkout"));'  # int(...) = active
curl -s -o /dev/null -w "%{http_code}\n" https://alam-alkutub.ch/      # 200
```

A short 503 is normal: the request can fire WP-Cron and with it a real update run
(WordPress shows the maintenance page while updating). After the first run (WordPress
checks twice a day) the Git log shows a commit `JIRATICKET-ID: Automatic updates: …`; if
committing fails, a mail goes to `OPENSTREAM_AUTO_UPDATE_EMAIL`.

### Without shell access

Upload `openstream-auto-updates.php` to `wp-content/mu-plugins/` via SFTP or the hosting
file manager and add the constants to `wp-config.php` by hand, leaving out
`OPENSTREAM_AUTO_UPDATE_TICKET`. This is only suitable for sites **without** Git: on a Git
site, updates would either never reach the repository or the first automatic commit would
pick up unchecked changes.

### With a coding agent

An AI coding agent with SSH access can do all of the above. Have it run step 1 read-only
and report back, and give the go for steps 2–4 only after reading that report. Without
SSH access for the agent, run the commands yourself and paste the output back to it.

## What it does

### Lifts blocks that silently disable auto-updates

| Block | What the plugin does |
|---|---|
| `.git`/`.svn`/`.hg`/`.bzr` in or above the install directory | `automatic_updates_is_vcs_checkout` → `false` |
| `AUTOMATIC_UPDATER_DISABLED` | `automatic_updater_disabled` → `false` |
| `DISALLOW_FILE_MODS` | allowed **only** in the `automatic_updater` context – installing or editing in the admin stays locked |
| `WP_AUTO_UPDATE_CORE` | overridden: minor yes, major/dev no |
| A plugin switching off its own auto-updates (WP Rocket: `auto_update_plugin` → `false` for itself) | only with `OPENSTREAM_AUTO_UPDATE_UNBLOCK` (e.g. `'wp-rocket'`): the WordPress toggle decides again, then the same rules as for any other plugin apply (major version, risk, site check). WP Rocket's changelog is read by the risk API |

### Respects the WordPress toggles

The per-plugin/per-theme "Enable auto-updates" toggle in the admin stays in charge. The
plugin switches it on once for everything on first start, and afterwards only for
plugins/themes that are **new** since the last run. A toggle you switch off deliberately
stays off. Known items are tracked in the site option `openstream_auto_update_known`.

### Vetoes risky updates

For active plugins and the active theme (and its parent), an update only runs if

1. the major version stays the same,
2. the slug is not listed in `OPENSTREAM_AUTO_UPDATE_EXCLUDE`, and
3. the update risk is acceptable (see below).

### Themes and their paid add-ons move together

Some themes come with paid add-on plugins that must keep pace with the theme (Avada +
Avada Core + Avada Builder, Astra + Astra Pro, GeneratePress + GP Premium, Kadence +
Kadence Pro). Updating only one of them can break things – e.g. Astra 4.14 with Astra Pro
4.5 leaves the Astra settings page empty, and Avada 7.17 once went in with Avada Core while
Avada Builder stayed on 3.16 because its update risk was higher. So theme and add-ons are
one family: a member is held back (and logged) while another active member has a pending
update that cannot run in the same pass: no download package (license missing or
expired), or vetoed by the rules here (toggle off, excluded, rolled back, other major
version, risk). Once all of them can be updated, they go through together.

Avada additionally runs in lockstep: theme and plugins share the version after the major
number (7.17.1 / 5.17.1 / 3.17.1). There a member only moves if all of them end up on the
same release – also when Avada announces the theme before the plugin updates arrive.
Further lockstep themes via the filter `openstream_auto_update_lockstep_themes`.

Further pairs can be added with a filter (theme slug => plugin files):

```php
add_filter('openstream_auto_update_theme_addons', function (array $map) {
    $map['my-theme'] = ['my-theme-pro/my-theme-pro.php'];
    return $map;
});
```

### GoodLayers theme plugins

GoodLayers themes (OnePagePro, Infinite, Kingster …) need goodlayers-core, -portfolio,
Revolution Slider etc. They are not in the theme package: once the theme is registered
(ThemeForest purchase code or GoodLayers license), the theme downloads them from
goodlayers.com – but only offers them on its own "Install Plugins" page. WordPress' update
system, WP-CLI and auto-updates never see them.

`OPENSTREAM_AUTO_UPDATE_GOODLAYERS` announces them as regular plugin updates, with the same
download URL the theme uses. The vendor's version list is refreshed every 12 hours (the
theme does that on admin visits only). The usual rules apply (same major version, risk),
and the theme waits for goodlayers-core like for any other paid add-on. Without
registration nothing changes.

```php
define('OPENSTREAM_AUTO_UPDATE_GOODLAYERS', 'goodlayers-core,goodlayers-core-portfolio');
// or every GoodLayers plugin installed on the site:
define('OPENSTREAM_AUTO_UPDATE_GOODLAYERS', true);
```

### Plugins bundled with the theme (TGMPA)

ThemeForest themes such as Goya ship their own core plugin, WPBakery, Slider Revolution
etc. in the theme package and offer them on their "Install Plugins" page (TGM Plugin
Activation), which loads in the admin only. Envato Market delivers the theme itself, but
not these plugins: they are licensed through the theme, not bought with the Envato
account. Their own updaters meanwhile announce versions they cannot download without a
separate license (WPBakery 9.2 "available", no package).

`OPENSTREAM_AUTO_UPDATE_TGMPA` announces the version the installed theme ships as a
regular plugin update, with the theme's own download source (URL or zip in the theme).
It replaces what the plugin's own updater announces: whether that can be downloaded
depends on a license checked only at download time (WPBakery sets `package` to `true`).
With an own license for newer versions, leave the slug out of the list. Plugins the
theme also takes from wordpress.org (e.g. wc-ajax-product-filter) stay with WordPress.
Plugins the theme marks as required (Goya Core) form a family with the theme, see above.

The theme names its plugin versions only once it is installed, so a theme update goes
first and the [follow-up run](#follow-up-run) two minutes later brings the plugins of the
new theme version – the same order as by hand.

```php
define('OPENSTREAM_AUTO_UPDATE_TGMPA', 'goya-core,js_composer,revslider');
// or every plugin the theme bundles that is installed on the site:
define('OPENSTREAM_AUTO_UPDATE_TGMPA', true);
```

### Update risk

Without further configuration a cautious rule applies: an update may jump at most **one
minor version** (9.4 → 9.5 yes, 9.4 → 9.6 no).

Optionally the plugin asks a risk API before each run – one `POST {OPENSTREAM_DASHBOARD_URL}/api/risk`
with header `X-Dashboard-Token` and the body

```json
{"core_version": "6.8.3", "items": [
  {"type": "plugin", "slug": "woocommerce", "current": "9.4.1", "available": "9.8.0", "status": "active"}
]}
```

and expects

```json
{"items": [{"type": "plugin", "slug": "woocommerce", "available": "9.8.0", "level": "mittel", "score": 30}]}
```

with `level` one of `niedrig`/`low`, `mittel`/`medium`, `hoch`/`high`. Updates above
`OPENSTREAM_AUTO_UPDATE_MAX_RISK` (default `medium`, i.e. "high" never runs automatically)
are held back and logged; items the API does not rate are not updated automatically. If
the API is unreachable, the cautious rule applies. openstream runs its own scoring service
(release distance, changelog signals, "Tested up to", theme coupling); any service that
speaks this format will do.

### Plugins wait for the version they depend on

WPML add-ons (String Translation, WooCommerce Multilingual, ACFML, Media Translation …)
declare in `wpml-dependencies.json` which WPML core version they need. If an add-on is
updated while the core is held back – e.g. because the core update has a higher risk – the
add-on does not boot and WPML throws a fatal error on every AJAX request. The home page
keeps working, so WordPress' own fatal error check does not notice; cart and checkout are
broken. This happened on a shop for three and a half days.

So after the download, before the installed version is removed, the new package is
checked: if its `wpml-dependencies.json` or its `WC requires at least` header asks for a
newer version than the one installed, the update is aborted (logged as failed with
`openstream_dependency_unmet`) and the installed version stays. Once the dependency has
been updated – in the same run, the follow-up run or later – the add-on goes through.
Manual updates in the admin are not affected.

### Site check and rollback

After every run that changed something, the home page, `admin-ajax.php` and – with
WooCommerce – `wc-ajax` are requested (POST, past page caches). If one answers with HTTP
5xx twice in a row, the plugins and themes of this run are restored from the updater's
own backups (`wp-content/upgrade-temp-backup`, they exist until the end of the run), the
caches are flushed again and a mail goes to `OPENSTREAM_AUTO_UPDATE_EMAIL` (or the admin
address) saying what was rolled back and whether the site works again. The rolled-back
versions are remembered in the site option `openstream_auto_update_rolled_back` and not
installed automatically again; the next release is tried as usual. Rolled-back components
are logged as failed (`openstream_rolled_back`) and left out of the Git commit. Core
updates cannot be rolled back – the mail says so. No answer at all (loopback blocked,
timeout) proves nothing and does not trigger a rollback.

WordPress' "your site has a technical problem" mail (recovery mode) goes to the admin
address only. With `OPENSTREAM_AUTO_UPDATE_EMAIL` set, it goes there too.

### Follow-up run

If plugins or themes were updated, **one** more run follows two minutes later with
cleared update caches. This picks up updates that are only offered after the first one –
e.g. bundled plugins matching a new theme version, or WooCommerce extensions.

### Warning when a run broke off

A run that gets killed – typically by a web server time limit on `wp-cron.php`, or out of
memory – never reaches its end: the updates may be installed, but there is no site check,
no commit, no update log, no update mail and no cache flush. Each run leaves a marker
(`openstream_auto_update_running`) that it removes at its end. If the next run still finds
one older than an hour, a mail goes to `OPENSTREAM_AUTO_UPDATE_EMAIL` (or the admin address)
with the start time, the versions that changed since then, a fatal error if one was
recorded, and the number of uncommitted files. Nothing is committed for the broken run:
its state may be half-finished. The next run that updates something commits those
changes along with its own.

### Pause

While a major update is done by hand, automatic runs would get in the way (and commit
from production in between). Pause them for a while:

```bash
wp option update openstream_auto_update_pause '{"until": 1793700000, "by": "nick", "reason": "PROJ-123 WooCommerce 10"}' --format=json
wp option delete openstream_auto_update_pause   # resume early
```

`until` is a Unix timestamp; after it the pause ends by itself (the option is removed on
the next check). `by` and `reason` are optional and only for whoever looks at the site.
While paused, WordPress runs no automatic updates at all – core, plugins, themes and
translations.

### Translations

On most sites a new language pack arrives almost every day, and every run meant a commit,
a log entry and a cache flush. Translations therefore go along whenever the same run
updates core, a plugin or a theme (WordPress installs translations last in a run), and
otherwise at most every 7 days (`OPENSTREAM_AUTO_UPDATE_TRANSLATION_DAYS`, `0` = every run
as before). The time of the last run with translations is kept in the option
`openstream_auto_update_translations_last`; a deferred run writes
`translations deferred until …` to the PHP error log.

### Cache flush

After every run that changed something, the object cache and common page caches are
flushed (W3 Total Cache, WP Rocket, LiteSpeed, WP Super Cache, WP Fastest Cache,
Autoptimize, SiteGround, Breeze, Hummingbird). Otherwise a page cache may keep serving
HTML that references files of the old version.

Runs with translations only flush the object cache but keep the page caches. No file
references change, and on many sites such runs come almost daily: each flush left the page
cache cold, so visitors and scrapers hit PHP until it had filled up again. LiteSpeed Cache
purges on its own after every upgrade ("Purge All On Upgrade"); its hooks are skipped for
these runs as well. Changed strings show up once a page is cached anew (at the latest after
the cache TTL).

On a multisite the updater runs on the main site only, while page caches such as
Hummingbird and WP Rocket purge the current site only. The page caches are therefore
flushed on every site of the network (`switch_to_blog`), for Hummingbird with the site's
own host.

### Update mails

WordPress' own update mails stay as they are, with these optional additions:

- copies to `OPENSTREAM_AUTO_UPDATE_EMAIL` and `OPENSTREAM_AUTO_UPDATE_NOTIFY`,
- no mails to the site admin address (`OPENSTREAM_AUTO_UPDATE_NOTIFY_ADMIN` = `false`):
  only `…_EMAIL`/`…_NOTIFY` receive them – e.g. the agency instead of the client, who can
  get a monthly report from the update log instead. With no recipient left, no mail is sent,
- your own greeting instead of "Howdy!" (`OPENSTREAM_AUTO_UPDATE_GREETING`, e.g.
  `Guten Tag Frau Muster` or `Hallo Peter`),
- the form of address in German mails (`OPENSTREAM_AUTO_UPDATE_FORMAL`: `true` = "Sie",
  `false` = "du"). WordPress takes it from the translation: `de_DE` and `de_CH_informal`
  say "du", `de_DE_formal` and current `de_CH` say "Sie" (older `de_CH` translations, e.g.
  WordPress 6.7, still say "du" in the update mails). During the update run the plugin
  checks the translation actually loaded and, if needed, switches to the next variant that
  uses the wanted form (`de_CH` → `de_DE_formal`, `de_DE` → `de_DE_formal`, …) – installing
  its core translation on first use – and back afterwards. The site's language setting
  stays unchanged.
- your own contact instead of the WordPress.org support hint (`OPENSTREAM_AUTO_UPDATE_CONTACT`,
  `OPENSTREAM_AUTO_UPDATE_TEAM`; German or English depending on the site locale, German in
  the same form of address),
- the plugin/theme mail is also sent when core was updated in the same run (WordPress
  skips it in that case).

The mails are sent at the very end of the run, after site check, commit and log, each
wrapped in its own `try/catch`. WordPress sends them in the middle of the run, through
whatever mail plugin is active – possibly one that has just updated itself, with its old
classes still loaded next to the new files. A fatal error there used to end the whole run
(FluentSMTP 2.4.5 → 2.5.0: `Class "…\ServerReplies" not found`); now at most the mail is
lost, and the error goes to the PHP error log.

### Commit and push from production

With `OPENSTREAM_AUTO_UPDATE_TICKET` set and the install directory being a Git
repository, every run that changed tracked files ends with

```
PROJ-123: Automatic updates: WordPress 6.8.3, contact-form-7 6.1.2, translations (de_DE)
```

committed and pushed to `origin`. Only the paths of what was updated go into the commit:
the plugin or theme folder, for core the core files (`wp-admin`, `wp-includes`, the root
`wp-*.php` etc.), and `wp-content/languages` for core and translation updates – minus
whatever `.gitignore` excludes. The updater's work folders (`wp-content/upgrade`,
`wp-content/upgrade-temp-backup`) are excluded via `.git/info/exclude`. The plugin never
pulls. If `git add`, `commit` or `push` fails, a mail goes to `OPENSTREAM_AUTO_UPDATE_EMAIL`
(or the admin address) so someone can resolve it by hand.

Changes someone made by hand on production (a developer editing a plugin, a stray backup
file) stay out of the automatic commit, even if they were staged already. Instead the same
address gets a mail listing them (`git status --porcelain`, up to 30 lines), once per new
set of changes, so they can be committed with a fitting message. Their count is logged as
`git_uncommitted`. Up to 1.27.0 such changes ended up in the next "Automatic updates"
commit.

Make sure your `.gitignore` covers uploads, caches and other runtime files, and that
`wp-config.php` is not tracked.

## Configuration

All constants are optional and go into `wp-config.php`:

| Constant | Default | Purpose |
|---|---|---|
| `OPENSTREAM_AUTO_UPDATE_EXCLUDE` | – | Comma-separated plugin/theme slugs never updated automatically |
| `OPENSTREAM_AUTO_UPDATE_TICKET` | – | Enables commit + push; used as commit message prefix (e.g. a Jira key) |
| `OPENSTREAM_AUTO_UPDATE_EMAIL` | – | Copy of all update mails, recipient of Git error mails |
| `OPENSTREAM_AUTO_UPDATE_NOTIFY` | – | Further recipients of the update mails (comma list) |
| `OPENSTREAM_AUTO_UPDATE_NOTIFY_ADMIN` | `true` | `false` = no update mails to the site admin address |
| `OPENSTREAM_AUTO_UPDATE_CONTACT` | – | Contact (e.g. e-mail address) replacing the WordPress.org support hint |
| `OPENSTREAM_AUTO_UPDATE_TEAM` | – | Signature replacing "The WordPress Team" (only with `…_CONTACT`) |
| `OPENSTREAM_AUTO_UPDATE_GREETING` | – | Greeting replacing "Howdy!" at the start of the update mails |
| `OPENSTREAM_AUTO_UPDATE_FORMAL` | as translated | German mails: `true` = "Sie", `false` = "du" |
| `OPENSTREAM_AUTO_UPDATE_MAX_RISK` | `medium` | Highest risk level installed automatically: `low` or `medium` |
| `OPENSTREAM_AUTO_UPDATE_GOODLAYERS` | – | GoodLayers theme plugins as regular updates: comma list of slugs or `true` for all |
| `OPENSTREAM_AUTO_UPDATE_TGMPA` | – | Plugins bundled with the theme (TGMPA) as regular updates: comma list of slugs or `true` for all |
| `OPENSTREAM_AUTO_UPDATE_UNBLOCK` | – | Comma list of plugin slugs whose own "no auto-updates" filter is overruled (e.g. `wp-rocket`) |
| `OPENSTREAM_AUTO_UPDATE_TRANSLATION_DAYS` | `7` | Translations without a code update at most every N days (`0` = every run) |
| `OPENSTREAM_DASHBOARD_URL` | openstream's service | Base URL of the risk API |
| `OPENSTREAM_DASHBOARD_TOKEN` | – | Token for the risk API; without it the cautious rule applies |
| `OPENSTREAM_AUTO_UPDATE_ANY_ENV` | `false` | Also run outside production (testing only) |

Example:

```php
define('OPENSTREAM_AUTO_UPDATE_TICKET', 'PROJ-123');
define('OPENSTREAM_AUTO_UPDATE_EMAIL', 'ops@example.com');
define('OPENSTREAM_AUTO_UPDATE_CONTACT', 'support@example.com');
define('OPENSTREAM_AUTO_UPDATE_TEAM', 'Example Agency');
define('OPENSTREAM_AUTO_UPDATE_GREETING', 'Guten Tag Frau Muster');
define('OPENSTREAM_AUTO_UPDATE_FORMAL', true);
define('OPENSTREAM_AUTO_UPDATE_EXCLUDE', 'woocommerce-subscriptions');
```

## Logging

### Update log

Every run that changed something appends one entry per component to the site option
`openstream_auto_update_log` (not autoloaded; entries older than 400 days are dropped):

```json
{"time": "2026-10-27T10:45:59+00:00", "followup": false, "commit": "b5ab3ad", "git_error": null, "git_uncommitted": 0,
 "type": "plugin", "slug": "contact-form-7", "name": "Contact Form 7",
 "from": "6.1.1", "to": "6.1.2", "result": "updated"}
```

`result` is `updated` or `failed` (then with `error`: `<code>: <message>` from WordPress,
`messages: …` with what the upgrader reported when WordPress gave no error object, e.g.
a failed download of a premium package, or `unknown: …` when it reported nothing at all); `commit` is the commit made by the
run (see above). Translations are summarised in one entry per run (`slug` = languages).
Read it for reports with

```bash
wp option get openstream_auto_update_log --format=json
wp site option get openstream_auto_update_log --format=json   # multisite
```

### PHP error log

Held-back updates, unmet dependencies, failed site checks and rollbacks, risk API problems,
cache flushes and Git errors are written to the PHP
error log with the prefix `[openstream-auto-updates]`.

## Notes

- `OPENSTREAM_AUTO_UPDATE_ANY_ENV` really runs updates wherever WP-Cron fires – on a local
  copy too. Use it on a disposable copy only.

- Hosting tools that update on their own (e.g. Plesk WP Toolkit's "smart updates") bypass
  this plugin's veto. Detach the site there if the guard should be in charge.
- Premium plugins and themes only get updates if their vendor updater is licensed/registered.
- WordPress itself skips plugin updates that require a newer WordPress or PHP version.
- If a run gets killed by a web server time limit, use a real cron job
  (`DISABLE_WP_CRON` plus `wp cron event run --due-now` every 15 minutes).

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
