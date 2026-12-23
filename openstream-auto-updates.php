<?php
/**
 * Plugin Name: Openstream Auto-Update Guard
 * Plugin URI:  https://github.com/openstream/wp-auto-update-guard
 * Description: Safe WordPress auto-updates: core minor/security releases only, plugins and themes only within the same major version, translations along with them or weekly. Plugins wait for the version they depend on, themes and their paid add-ons only move together; a site check after each run rolls back what broke it. Works in Git checkouts and can commit and push the updates straight from production.
 * Version:     1.28.0
 * Author:      Openstream Internet Solutions
 * Author URI:  https://www.openstream.ch
 * License:     GPL-2.0-or-later
 *
 * Install as a must-use plugin: wp-content/mu-plugins/openstream-auto-updates.php
 * Documentation: README.md
 *
 * Optional constants in wp-config.php:
 *   define('OPENSTREAM_AUTO_UPDATE_EXCLUDE', 'slug-a,slug-b');     // never update automatically (plugin/theme slugs)
 *   define('OPENSTREAM_AUTO_UPDATE_TICKET', 'PROJ-123');           // commit + push updates with this ticket prefix
 *   define('OPENSTREAM_AUTO_UPDATE_EMAIL', 'ops@example.com');     // copy of all update mails + Git error mails
 *   define('OPENSTREAM_AUTO_UPDATE_NOTIFY', 'client@example.com'); // further recipients of the update mails (comma list)
 *   define('OPENSTREAM_AUTO_UPDATE_NOTIFY_ADMIN', false);          // no update mails to the site admin address (default true)
 *   define('OPENSTREAM_AUTO_UPDATE_CONTACT', 'support@example.com'); // replaces the WordPress.org support hint in update mails
 *   define('OPENSTREAM_AUTO_UPDATE_TEAM', 'Example Agency');       // replaces "The WordPress Team" signature
 *   define('OPENSTREAM_AUTO_UPDATE_GREETING', 'Guten Tag Frau Muster'); // replaces "Howdy!" at the start of update mails
 *   define('OPENSTREAM_AUTO_UPDATE_FORMAL', true);                 // German mails: true = "Sie", false = "du"
 *   define('OPENSTREAM_AUTO_UPDATE_ANY_ENV', true);                // also run outside production (testing)
 *   define('OPENSTREAM_DASHBOARD_URL', 'https://dashboard.example.com'); // risk API (see README)
 *   define('OPENSTREAM_DASHBOARD_TOKEN', '…');                     // token for the risk API
 *   define('OPENSTREAM_AUTO_UPDATE_MAX_RISK', 'medium');           // highest risk installed automatically: low|medium
 *   define('OPENSTREAM_AUTO_UPDATE_GOODLAYERS', 'goodlayers-core,goodlayers-core-portfolio'); // GoodLayers theme plugins as regular updates (true = all)
 *   define('OPENSTREAM_AUTO_UPDATE_TGMPA', 'goya-core,js_composer,revslider'); // plugins bundled with the theme (TGMPA) as regular updates (true = all)
 *   define('OPENSTREAM_AUTO_UPDATE_UNBLOCK', 'wp-rocket');         // plugins that switch off their own auto-updates: the toggle decides again
 *   define('OPENSTREAM_AUTO_UPDATE_TRANSLATION_DAYS', 7);          // translations without a code update at most every N days (0 = every run)
 */

defined('ABSPATH') || exit;

// Only on production (the WordPress default without WP_ENVIRONMENT_TYPE) and never in DDEV,
// so local copies stay untouched without any configuration.
$openstream_is_ddev = getenv('IS_DDEV_PROJECT') === 'true'
    || substr((string) parse_url((string) (defined('WP_HOME') ? WP_HOME : ($_SERVER['HTTP_HOST'] ?? '')), PHP_URL_HOST) ?: (string) ($_SERVER['HTTP_HOST'] ?? ''), -10) === '.ddev.site';
if ((wp_get_environment_type() !== 'production' || $openstream_is_ddev)
    && !(defined('OPENSTREAM_AUTO_UPDATE_ANY_ENV') && OPENSTREAM_AUTO_UPDATE_ANY_ENV)) {
    return;
}
unset($openstream_is_ddev);

// Turn on the WordPress "auto-updates" toggle for new plugins/themes: on first start
// (option missing) for all of them, afterwards before each run for new ones only.
// Toggles switched off deliberately in the admin stay off.
add_action('init', function () {
    if (get_site_option('openstream_auto_update_known') === false) {
        openstream_auto_update_sync_toggles();
    }
});
add_action('wp_maybe_auto_update', 'openstream_auto_update_sync_toggles', 1);

function openstream_auto_update_sync_toggles(): void
{
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $known = (array) get_site_option('openstream_auto_update_known', ['plugins' => [], 'themes' => []]);
    $known += ['plugins' => [], 'themes' => []];
    $current = [
        'plugins' => array_keys(get_plugins()),
        'themes' => array_keys(wp_get_themes()),
    ];
    foreach (['plugins' => 'auto_update_plugins', 'themes' => 'auto_update_themes'] as $type => $option) {
        $new = array_diff($current[$type], (array) $known[$type]);
        if ($new !== []) {
            $enabled = (array) get_site_option($option, []);
            update_site_option($option, array_values(array_unique(array_merge($enabled, $new))));
        }
        $known[$type] = $current[$type];
    }
    update_site_option('openstream_auto_update_known', $known);
}

// WordPress silently disables auto-updates as soon as it finds a .git (or .svn, .hg, .bzr)
// in the install directory or above. Here the code base lives in Git on purpose.
add_filter('automatic_updates_is_vcs_checkout', '__return_false', 1);

// Override AUTOMATIC_UPDATER_DISABLED from wp-config.php (the filter takes precedence).
add_filter('automatic_updater_disabled', '__return_false', 99);

// Pause, e.g. while a major update is done by hand: no automatic run (and no follow-up run)
// until the time in the site option openstream_auto_update_pause has passed. Expires by
// itself, so a forgotten pause cannot switch auto-updates off for good.
add_filter('automatic_updater_disabled', function ($disabled) {
    return openstream_auto_update_paused() !== null ? true : $disabled;
}, 100);

/**
 * Active pause or null. Option: ['until' => Unix time, 'by' => who, 'reason' => why].
 *
 * @return array{until:int, by?:string, reason?:string}|null
 */
function openstream_auto_update_paused(): ?array
{
    $pause = get_site_option('openstream_auto_update_pause');
    if ($pause === false) {
        return null;
    }
    if (!is_array($pause) || (int) ($pause['until'] ?? 0) <= time()) {
        delete_site_option('openstream_auto_update_pause');
        return null;
    }
    return $pause;
}

// DISALLOW_FILE_MODS (common on Git-managed sites) also blocks the automatic updater.
// Allow only that context – installing/editing in the admin stays locked.
add_filter('file_mod_allowed', function ($allowed, $context) {
    return $context === 'automatic_updater' ? true : $allowed;
}, 10, 2);

// Core: minor/security releases only. The filters take precedence over
// WP_AUTO_UPDATE_CORE in wp-config.php.
add_filter('allow_minor_auto_core_updates', '__return_true', 99);
add_filter('allow_major_auto_core_updates', '__return_false', 99);
add_filter('allow_dev_auto_core_updates', '__return_false', 99);

// Translations: on most sites a new language pack arrives almost every day, and each run
// meant a commit, a log entry and a cache flush. They go along whenever the same run
// updates core, a plugin or a theme (translations come last in a run), otherwise at most
// every OPENSTREAM_AUTO_UPDATE_TRANSLATION_DAYS days (default 7, 0 = every run).
add_action('upgrader_process_complete', 'openstream_auto_update_note_code_update', 1, 2);
add_filter('auto_update_translation', 'openstream_auto_update_translation_due', 10, 2);
add_action('automatic_updates_complete', 'openstream_auto_update_translations_done', 1);

/** Remember that this automatic run updated core, a plugin or a theme successfully. */
function openstream_auto_update_note_code_update($upgrader, $hook_extra = []): void
{
    if (in_array($hook_extra['type'] ?? '', ['core', 'plugin', 'theme'], true)
        && is_object($upgrader) && isset($upgrader->skin) && $upgrader->skin instanceof Automatic_Upgrader_Skin
        && !empty($upgrader->result) && !is_wp_error($upgrader->result)) {
        $GLOBALS['openstream_auto_update_code_updated'] = true;
    }
}

function openstream_auto_update_translation_days(): int
{
    return defined('OPENSTREAM_AUTO_UPDATE_TRANSLATION_DAYS') ? max(0, (int) OPENSTREAM_AUTO_UPDATE_TRANSLATION_DAYS) : 7;
}

function openstream_auto_update_translation_due($update, $item = null): bool
{
    $days = openstream_auto_update_translation_days();
    if ($days === 0 || !empty($GLOBALS['openstream_auto_update_code_updated'])) {
        return true;
    }
    $last = get_site_option('openstream_auto_update_translations_last', false);
    if ($last === false) {
        // First run with this version: start from the last translation run in the update log.
        $last = 0;
        foreach ((array) get_site_option('openstream_auto_update_log', []) as $e) {
            if (is_array($e) && ($e['type'] ?? '') === 'translation' && ($e['result'] ?? '') === 'updated') {
                $last = max($last, (int) strtotime((string) ($e['time'] ?? '')));
            }
        }
        update_site_option('openstream_auto_update_translations_last', $last);
    }
    $last = (int) $last;
    if (time() - $last >= $days * DAY_IN_SECONDS) {
        return true;
    }
    if (empty($GLOBALS['openstream_auto_update_translations_deferred'])) {
        $GLOBALS['openstream_auto_update_translations_deferred'] = true;
        error_log('[openstream-auto-updates] translations deferred until ' . gmdate('Y-m-d H:i', $last + $days * DAY_IN_SECONDS) . ' UTC or the next code update');
    }
    return false;
}

/** @param array $results */
function openstream_auto_update_translations_done($results): void
{
    if (!empty($results['translation'])) {
        update_site_option('openstream_auto_update_translations_last', time());
    }
}

// Plugins that switch off their own auto-updates (WP Rocket returns false for itself at
// priority 10): with OPENSTREAM_AUTO_UPDATE_UNBLOCK the WordPress toggle decides again, and
// the rules below apply as for any other plugin (major version, risk, site check).
add_filter('auto_update_plugin', static function ($update) {
    $GLOBALS['openstream_auto_update_toggle'] = $update;
    return $update;
}, PHP_INT_MIN);
add_filter('auto_update_plugin', static function ($update, $item) {
    $slug = isset($item->slug) ? (string) $item->slug : '';
    $dir = isset($item->plugin) ? dirname((string) $item->plugin) : '';
    $unblock = openstream_auto_update_unblocked();
    if (array_key_exists('openstream_auto_update_toggle', $GLOBALS) && (in_array($slug, $unblock, true) || in_array($dir, $unblock, true))) {
        return $GLOBALS['openstream_auto_update_toggle'];
    }
    return $update;
}, 19, 2);

/** @return string[] plugin slugs whose own "no auto-updates" filter is overruled */
function openstream_auto_update_unblocked(): array
{
    return defined('OPENSTREAM_AUTO_UPDATE_UNBLOCK')
        ? array_values(array_filter(array_map('trim', explode(',', (string) OPENSTREAM_AUTO_UPDATE_UNBLOCK)), 'strlen'))
        : [];
}

add_filter('auto_update_plugin', function ($update, $item) {
    $slug = isset($item->slug) ? (string) $item->slug : '';
    if (openstream_auto_update_excluded($slug)) {
        return false;
    }
    $file = isset($item->plugin) ? (string) $item->plugin : '';
    if (openstream_auto_update_rolled_back('plugin', dirname($file), (string) ($item->new_version ?? ''))) {
        return false; // this version broke the site before and was rolled back
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if ($file !== '' && !is_plugin_active($file)) {
        return true; // inactive = not loaded, cannot break the site
    }
    if ($update !== true) {
        return $update; // WordPress auto-update toggle is off
    }
    $installed = get_plugins()[$file]['Version'] ?? '';
    $new = (string) ($item->new_version ?? '');
    $decision = openstream_auto_update_decide($update, $installed, $new);
    if ($decision !== true || !openstream_auto_update_risk_ok('plugin', $slug, $installed, $new)) {
        return $decision === true ? false : $decision;
    }
    $theme = get_template();
    if (in_array($file, openstream_auto_update_theme_addons()[$theme] ?? [], true)
        && ($blocker = openstream_auto_update_family_blocker($theme, $file)) !== '') {
        error_log(sprintf('[openstream-auto-updates] plugin %s %s -> %s held back: %s', $slug, $installed, $new, $blocker));
        return false;
    }
    return true;
}, 20, 2);

add_filter('auto_update_theme', function ($update, $item) {
    $slug = isset($item->theme) ? (string) $item->theme : '';
    if (openstream_auto_update_excluded($slug)) {
        return false;
    }
    if (openstream_auto_update_rolled_back('theme', $slug, (string) ($item->new_version ?? ''))) {
        return false; // this version broke the site before and was rolled back
    }
    if ($slug !== '' && !in_array($slug, [get_stylesheet(), get_template()], true)) {
        return true; // inactive theme (neither active nor parent of the active one)
    }
    if ($update !== true) {
        return $update; // WordPress auto-update toggle is off
    }
    $installed = (string) wp_get_theme($slug)->get('Version');
    $new = (string) ($item->new_version ?? '');
    $decision = openstream_auto_update_decide($update, $installed, $new);
    if ($decision === true && ($addon = openstream_auto_update_family_blocker($slug, '')) !== '') {
        error_log(sprintf('[openstream-auto-updates] theme %s %s -> %s held back: %s', $slug, $installed, $new, $addon));
        return false;
    }
    return $decision === true ? openstream_auto_update_risk_ok('theme', $slug, $installed, $new) : $decision;
}, 20, 2);

/**
 * Paid add-on plugins that must keep pace with their theme. Updating the theme alone
 * breaks things (seen with Astra 4.14 + Astra Pro 4.5: empty settings page; Avada 7.17
 * went in with Avada Core while Avada Builder stayed on 3.16), so theme and add-ons
 * are one family: a member is updated only if every pending member can go in the same run.
 * Extend with the filter openstream_auto_update_theme_addons.
 *
 * @return array<string, string[]> theme slug (template) => plugin files
 */
function openstream_auto_update_theme_addons(): array
{
    $map = [
        'Avada' => ['fusion-core/fusion-core.php', 'fusion-builder/fusion-builder.php'],
        'astra' => ['astra-addon/astra-addon.php'],
        'generatepress' => ['gp-premium/gp-premium.php'],
        'kadence' => ['kadence-pro/kadence-pro.php'],
    ];
    if (openstream_auto_update_goodlayers_plugins() !== []) {
        $map[get_template()] = ['goodlayers-core/goodlayers-core.php'];
    }
    // Plugins the theme bundles via TGMPA and marks as required (e.g. goya-core).
    foreach (openstream_auto_update_tgmpa_plugins() as $p) {
        if ($p['required'] && $p['file'] !== '') {
            $map[get_template()] = array_values(array_unique(array_merge($map[get_template()] ?? [], [$p['file']])));
        }
    }
    return (array) apply_filters('openstream_auto_update_theme_addons', $map);
}

// ---------------------------------------------------------------------------
// GoodLayers: plugins the theme only offers on its own "Install Plugins" page
//
// GoodLayers themes (OnePagePro, Infinite, Kingster …) download goodlayers-core,
// -portfolio, revslider etc. from goodlayers.com once the theme is registered, but only
// show them on their TGMPA page – WordPress' update system never sees them. With
// OPENSTREAM_AUTO_UPDATE_GOODLAYERS they are announced as regular plugin updates.
// The theme loads its registration code in the admin only, so the package URL is
// rebuilt here (and remembered from admin requests for Freemius-registered sites).
// ---------------------------------------------------------------------------

/**
 * Plugin slugs to fetch from GoodLayers: comma list, or true for every installed plugin
 * the vendor's version list knows.
 *
 * @return string[]|true
 */
function openstream_auto_update_goodlayers_plugins()
{
    if (!defined('OPENSTREAM_AUTO_UPDATE_GOODLAYERS') || !OPENSTREAM_AUTO_UPDATE_GOODLAYERS) {
        return [];
    }
    if (OPENSTREAM_AUTO_UPDATE_GOODLAYERS === true) {
        return true;
    }
    return array_values(array_filter(array_map('trim', explode(',', (string) OPENSTREAM_AUTO_UPDATE_GOODLAYERS))));
}

/** Download URL of a GoodLayers plugin ('' = theme not registered). */
function openstream_auto_update_goodlayers_package(string $theme, string $slug): string
{
    $cache = (array) get_site_option('openstream_auto_update_goodlayers_packages', []);

    // Admin request: the theme's own function knows both registration types (purchase code, Freemius).
    $fn = str_replace('-', '_', $theme) . '_get_download_url';
    if (function_exists($fn)) {
        $url = (string) $fn($slug);
        if (($cache[$slug] ?? '') !== $url) {
            $cache[$slug] = $url;
            update_site_option('openstream_auto_update_goodlayers_packages', $cache);
        }
        return $url;
    }

    // Cron: same URL as the theme builds it from the ThemeForest registration.
    $key = (string) get_option($theme . '_download_key', '');
    $code = '';
    $verification = get_template_directory() . '/admin/installer/verification.php';
    if (is_readable($verification) && preg_match("/_ITEM_ID'\\s*,\\s*(\\d+)/", (string) file_get_contents($verification), $m)) {
        $code = (string) get_option('envato_purchase_code_' . $m[1], '');
    }
    if ($key !== '' && $code !== '') {
        return add_query_arg([
            'purchase_code' => urlencode($code),
            'download_key' => $key,
            'file' => $slug,
        ], 'https://goodlayers.com/licenses/wp-content/plugins/goodlayers-verification/download/');
    }
    return $key !== '' ? (string) ($cache[$slug] ?? '') : '';
}

/**
 * Latest versions offered by GoodLayers (slug => version). The theme refreshes its list
 * on admin visits only; refreshed here every 12 hours.
 *
 * @return array<string, string>
 */
function openstream_auto_update_goodlayers_versions(string $theme): array
{
    $list = get_option($theme . '-plugins-version', []);
    if (get_site_transient('openstream_auto_update_goodlayers_checked') === false) {
        set_site_transient('openstream_auto_update_goodlayers_checked', 1, 12 * HOUR_IN_SECONDS);
        $res = wp_remote_get('https://goodlayers.com/licenses/wp-json/version/plugin', ['timeout' => 15]);
        $fresh = is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200
            ? null : json_decode((string) wp_remote_retrieve_body($res), true);
        if (is_array($fresh) && $fresh !== []) {
            update_option($theme . '-plugins-version', $fresh);
            $list = $fresh;
        } else {
            error_log('[openstream-auto-updates] GoodLayers version list not available – using the stored one');
        }
    }
    $out = [];
    foreach ((array) $list as $slug => $info) {
        if (!empty($info['version'])) {
            $out[(string) $slug] = (string) $info['version'];
        }
    }
    return $out;
}

add_filter('pre_set_site_transient_update_plugins', function ($transient) {
    $wanted = openstream_auto_update_goodlayers_plugins();
    if ($wanted === [] || !is_object($transient)) {
        return $transient;
    }
    $theme = get_template();
    $versions = openstream_auto_update_goodlayers_versions($theme);
    if ($versions === []) {
        return $transient; // not a GoodLayers theme
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    foreach (get_plugins() as $file => $data) {
        $slug = dirname($file);
        if (!isset($versions[$slug]) || ($wanted !== true && !in_array($slug, $wanted, true))) {
            continue;
        }
        $package = openstream_auto_update_goodlayers_package($theme, $slug);
        if ($package === '') {
            continue; // not registered: leave it to the theme's own page
        }
        $item = (object) [
            'id' => 'goodlayers.com/' . $slug,
            'slug' => $slug,
            'plugin' => $file,
            'new_version' => $versions[$slug],
            'url' => 'https://goodlayers.com',
            'package' => $package,
        ];
        // Listed in no_update as well, otherwise WordPress shows no auto-update toggle.
        if (version_compare($versions[$slug], (string) $data['Version'], '>')) {
            $transient->response[$file] = $item;
            unset($transient->no_update[$file]);
        } else {
            $transient->no_update[$file] = $item;
            unset($transient->response[$file]);
        }
    }
    return $transient;
});

// ---------------------------------------------------------------------------
// TGMPA: plugins a theme bundles in its own package
//
// ThemeForest themes (Goya …) ship their core plugin, WPBakery, Slider Revolution etc.
// in the theme package and offer them on their TGMPA page "Install Plugins" only, which
// loads in the admin. Envato Market delivers the theme itself, not these plugins (they
// are licensed through the theme), and the plugins' own updaters announce versions they
// cannot download without a separate license. With OPENSTREAM_AUTO_UPDATE_TGMPA the
// version the installed theme ships is announced as a regular plugin update, with the
// theme's download source. After a theme update the follow-up run picks up the plugins
// of the new theme version.
// ---------------------------------------------------------------------------

/**
 * Plugin slugs to take from the theme: comma list, or true for every installed plugin
 * the theme bundles.
 *
 * @return string[]|true
 */
function openstream_auto_update_tgmpa_wanted()
{
    if (!defined('OPENSTREAM_AUTO_UPDATE_TGMPA') || !OPENSTREAM_AUTO_UPDATE_TGMPA) {
        return [];
    }
    if (OPENSTREAM_AUTO_UPDATE_TGMPA === true) {
        return true;
    }
    return array_values(array_filter(array_map('trim', explode(',', (string) OPENSTREAM_AUTO_UPDATE_TGMPA))));
}

/**
 * Wanted plugins the active theme bundles (not the ones it takes from wordpress.org).
 * TGMPA registers them on init in the admin only; elsewhere the theme's registration
 * is run here.
 *
 * @return array<string, array{file: string, version: string, package: string, required: bool}> slug => data
 */
function openstream_auto_update_tgmpa_plugins(): array
{
    $wanted = openstream_auto_update_tgmpa_wanted();
    if ($wanted === [] || !class_exists('TGM_Plugin_Activation') || !did_action('init')) {
        return [];
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $tgmpa = TGM_Plugin_Activation::get_instance();
    if (empty($tgmpa->plugins) && !did_action('tgmpa_register')) {
        do_action('tgmpa_register');
    }
    $installed = get_plugins();
    $out = [];
    foreach ((array) $tgmpa->plugins as $slug => $p) {
        $slug = (string) $slug;
        if (!in_array($p['source_type'] ?? '', ['external', 'bundled'], true) || (string) ($p['version'] ?? '') === ''
            || ($wanted !== true && !in_array($slug, $wanted, true))) {
            continue;
        }
        $file = (string) ($p['file_path'] ?? '');
        $out[$slug] = [
            'file' => isset($installed[$file]) ? $file : '',
            'version' => (string) $p['version'],
            'package' => (string) $tgmpa->get_download_url($slug),
            'required' => !empty($p['required']),
        ];
    }
    return $out;
}

// After the plugins' own updaters (WPBakery 10, Envato Market 5).
add_filter('pre_set_site_transient_update_plugins', function ($transient) {
    if (!is_object($transient)) {
        return $transient;
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $installed = get_plugins();
    foreach (openstream_auto_update_tgmpa_plugins() as $slug => $p) {
        $file = $p['file'];
        if ($file === '' || $p['package'] === '') {
            continue; // not installed, or the theme names no source
        }
        $own = $transient->response[$file] ?? $transient->no_update[$file] ?? null;
        if (is_object($own) && strpos((string) ($own->id ?? ''), 'w.org/') === 0) {
            continue; // also on wordpress.org (e.g. wc-ajax-product-filter): WordPress delivers it
        }
        $item = (object) [
            'id' => 'tgmpa/' . get_template() . '/' . $slug,
            'slug' => $slug,
            'plugin' => $file,
            'new_version' => $p['version'],
            'url' => '',
            'package' => $p['package'],
        ];
        // Listed in no_update as well, otherwise WordPress shows no auto-update toggle. This
        // replaces the plugin's own announcement: whether it can download it needs a
        // license only checked at download time (WPBakery: package = true).
        if (version_compare($p['version'], (string) $installed[$file]['Version'], '>')) {
            $transient->response[$file] = $item;
            unset($transient->no_update[$file]);
        } else {
            $transient->no_update[$file] = $item;
            unset($transient->response[$file]);
        }
    }
    return $transient;
}, 20);

/**
 * Reason why another member of the theme's family cannot be updated in this run
 * ('' = nothing blocks): its pending update has no download package (missing/expired
 * license) or is vetoed (WordPress toggle off, excluded, rolled back, other major
 * version, risk). $skip = the member asking: '' for the theme, else its plugin file.
 */
function openstream_auto_update_family_blocker(string $theme, string $skip): string
{
    $files = openstream_auto_update_theme_addons()[$theme] ?? [];
    if ($files === []) {
        return '';
    }
    if ($skip !== '') {
        $pending = get_site_transient('update_themes');
        $u = is_object($pending) ? ($pending->response[$theme] ?? null) : null;
        if ($u !== null) {
            $u = (object) $u; // themes are stored as arrays
            $current = (string) wp_get_theme($theme)->get('Version');
            $target = (string) ($u->new_version ?? '');
            $name = 'theme ' . $theme . ' ' . $current;
            if (empty($u->package)) {
                return $name . ' cannot be updated to ' . $target . ' (no download package – license missing?)';
            }
            if (!in_array($theme, (array) get_site_option('auto_update_themes', []), true)
                || openstream_auto_update_excluded($theme)
                || openstream_auto_update_rolled_back('theme', $theme, $target)
                || openstream_auto_update_decide(true, $current, $target) !== true
                || !openstream_auto_update_risk_ok('theme', $theme, $current, $target)) {
                return $name . ' -> ' . $target . ' is not updated automatically';
            }
        }
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $plugins = get_plugins();
    $pending = get_site_transient('update_plugins');
    $pending = is_object($pending) ? (array) ($pending->response ?? []) : [];
    $toggles = (array) get_site_option('auto_update_plugins', []);
    foreach ($files as $file) {
        if ($file === $skip || !isset($plugins[$file]) || !is_plugin_active($file) || !isset($pending[$file])) {
            continue; // the asking member, not in use or nothing pending
        }
        $u = $pending[$file];
        $name = $plugins[$file]['Name'] . ' ' . $plugins[$file]['Version'];
        $slug = (string) ($u->slug ?? dirname($file));
        $current = (string) $plugins[$file]['Version'];
        $target = (string) ($u->new_version ?? '');
        if (empty($u->package)) {
            return $name . ' cannot be updated to ' . $target . ' (no download package – license missing?)';
        }
        if (!in_array($file, $toggles, true) || openstream_auto_update_excluded($slug)
            || openstream_auto_update_rolled_back('plugin', dirname($file), $target)
            || openstream_auto_update_decide(true, $current, $target) !== true
            || !openstream_auto_update_risk_ok('plugin', $slug, $current, $target)) {
            return $name . ' -> ' . $target . ' is not updated automatically';
        }
    }
    return openstream_auto_update_lockstep_blocker($theme, $files, $plugins, $pending);
}

/**
 * Themes whose add-ons share the version after the major number (Avada 7.17.1, Avada
 * Core 5.17.1, Avada Builder 3.17.1). There the family only moves when all members end
 * up on the same release – also if the vendor announces the theme before the plugins.
 * Extend with the filter openstream_auto_update_lockstep_themes.
 *
 * @param array<string, array> $plugins get_plugins()
 * @param array<string, object> $pending pending plugin updates
 */
function openstream_auto_update_lockstep_blocker(string $theme, array $files, array $plugins, array $pending): string
{
    if (!in_array($theme, (array) apply_filters('openstream_auto_update_lockstep_themes', ['Avada']), true)) {
        return '';
    }
    $themes = get_site_transient('update_themes');
    $u = is_object($themes) ? ($themes->response[$theme] ?? null) : null;
    $versions = [$theme => (string) (((array) $u)['new_version'] ?? wp_get_theme($theme)->get('Version'))];
    foreach ($files as $file) {
        if (isset($plugins[$file]) && is_plugin_active($file)) {
            $versions[$plugins[$file]['Name']] = (string) ($pending[$file]->new_version ?? $plugins[$file]['Version']);
        }
    }
    $releases = array_unique(array_map(static function (string $v): string {
        return (string) preg_replace('/^\d+\./', '', ltrim(trim($v), 'vV'));
    }, $versions));
    if (count($releases) <= 1) {
        return '';
    }
    return 'versions would not match (' . implode(', ', array_map(static function ($name, $v) {
        return $name . ' ' . $v;
    }, array_keys($versions), $versions)) . ')';
}

/**
 * true if the major version (first number) stays the same and the new version is newer.
 * Versions that cannot be compared: keep the WordPress default ($update).
 */
function openstream_auto_update_decide($update, string $installed, string $new)
{
    $installed = ltrim(trim($installed), 'vV');
    $new = ltrim(trim($new), 'vV');
    if (!preg_match('/^(\d+)/', $installed, $a) || !preg_match('/^(\d+)/', $new, $b)) {
        return $update;
    }
    if (version_compare($new, $installed, '<=')) {
        return $update;
    }
    return $a[1] === $b[1];
}

/**
 * May this update run automatically according to its update risk?
 */
function openstream_auto_update_risk_ok(string $type, string $slug, string $installed, string $new): bool
{
    // The risk API answers in German (niedrig|mittel|hoch); English names are accepted too.
    $ranks = ['niedrig' => 0, 'low' => 0, 'mittel' => 1, 'medium' => 1, 'hoch' => 2, 'high' => 2];
    $max = defined('OPENSTREAM_AUTO_UPDATE_MAX_RISK') ? strtolower((string) OPENSTREAM_AUTO_UPDATE_MAX_RISK) : 'medium';
    $maxRank = $ranks[$max] ?? 1;

    $risks = openstream_auto_update_dashboard_risks();
    if ($risks === null) {
        // No token / risk API unreachable: allow a jump of at most one minor version.
        preg_match_all('/\d+/', $installed, $a);
        preg_match_all('/\d+/', $new, $b);
        return ((int) ($b[0][1] ?? 0)) - ((int) ($a[0][1] ?? 0)) <= 1;
    }
    $risk = $risks[$type . ':' . $slug . ':' . $new] ?? null;
    if ($risk === null) {
        return false; // not rated by the risk API -> not automatic
    }
    $ok = ($ranks[$risk['level'] ?? 'hoch'] ?? 2) <= $maxRank;
    if (!$ok) {
        error_log(sprintf('[openstream-auto-updates] %s %s %s -> %s held back: update risk %s (%d)',
            $type, $slug, $installed, $new, $risk['level'] ?? '?', (int) ($risk['score'] ?? 0)));
    }
    return $ok;
}

/**
 * Fetch the update risk of all pending plugin/theme updates from the risk API in ONE
 * request (cached per PHP request). null = no token/URL or error.
 *
 * @return array<string, array{level:string, score:int}>|null  key "type:slug:version"
 */
function openstream_auto_update_dashboard_risks(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $cache = null;
    if (!defined('OPENSTREAM_DASHBOARD_TOKEN') || OPENSTREAM_DASHBOARD_TOKEN === '') {
        return null;
    }
    $url = (defined('OPENSTREAM_DASHBOARD_URL') ? rtrim((string) OPENSTREAM_DASHBOARD_URL, '/') : 'https://update-dashboard.openstream.ch') . '/api/risk';

    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $plugins = get_plugins();
    $items = [];
    $tp = get_site_transient('update_plugins');
    $tt = get_site_transient('update_themes');
    foreach ((array) (is_object($tp) ? ($tp->response ?? []) : []) as $file => $u) {
        if (!isset($plugins[$file], $u->slug, $u->new_version)) {
            continue;
        }
        $items[] = ['type' => 'plugin', 'slug' => (string) $u->slug, 'current' => (string) $plugins[$file]['Version'],
            'available' => (string) $u->new_version, 'status' => is_plugin_active($file) ? 'active' : 'inactive'];
    }
    $active = [get_stylesheet(), get_template()];
    foreach ((array) (is_object($tt) ? ($tt->response ?? []) : []) as $theme => $u) {
        $u = (array) $u;
        if (empty($u['new_version'])) {
            continue;
        }
        $items[] = ['type' => 'theme', 'slug' => (string) $theme, 'current' => (string) wp_get_theme($theme)->get('Version'),
            'available' => (string) $u['new_version'], 'status' => in_array($theme, $active, true) ? 'active' : 'inactive'];
    }
    if ($items === []) {
        return $cache = [];
    }

    $res = wp_remote_post($url, [
        'timeout' => 30,
        'headers' => ['Content-Type' => 'application/json', 'X-Dashboard-Token' => (string) OPENSTREAM_DASHBOARD_TOKEN],
        'body' => wp_json_encode(['core_version' => get_bloginfo('version'), 'items' => $items]),
    ]);
    $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    $data = $code === 200 ? json_decode((string) wp_remote_retrieve_body($res), true) : null;
    if (!is_array($data['items'] ?? null)) {
        error_log('[openstream-auto-updates] Update risk not available (HTTP ' . $code
            . (is_wp_error($res) ? ', ' . $res->get_error_message() : '') . ') – cautious rule active.');
        return null;
    }
    $cache = [];
    foreach ($data['items'] as $i) {
        $cache[$i['type'] . ':' . $i['slug'] . ':' . $i['available']] = ['level' => (string) $i['level'], 'score' => (int) $i['score']];
    }
    return $cache;
}

function openstream_auto_update_excluded(string $slug): bool
{
    if ($slug === '' || !defined('OPENSTREAM_AUTO_UPDATE_EXCLUDE')) {
        return false;
    }
    $list = array_map('trim', explode(',', (string) OPENSTREAM_AUTO_UPDATE_EXCLUDE));
    return in_array($slug, $list, true);
}

// ---------------------------------------------------------------------------
// Update mails: extra recipients and own contact (the admin address stays a recipient)
// ---------------------------------------------------------------------------

/** Copy recipient of the update mails and recipient of Git error mails ('' = none). */
function openstream_auto_update_email(): string
{
    return defined('OPENSTREAM_AUTO_UPDATE_EMAIL') ? trim((string) OPENSTREAM_AUTO_UPDATE_EMAIL) : '';
}

/** false = the site admin address no longer receives the update mails (only EMAIL/NOTIFY). */
function openstream_auto_update_notify_admin(): bool
{
    return !defined('OPENSTREAM_AUTO_UPDATE_NOTIFY_ADMIN') || OPENSTREAM_AUTO_UPDATE_NOTIFY_ADMIN;
}

/** Without the admin and without EMAIL/NOTIFY nobody is left: do not send at all. */
function openstream_auto_update_has_recipients(): bool
{
    return openstream_auto_update_notify_admin()
        || is_email(openstream_auto_update_email())
        || (defined('OPENSTREAM_AUTO_UPDATE_NOTIFY') && array_filter(array_map('trim', explode(',', (string) OPENSTREAM_AUTO_UPDATE_NOTIFY)), 'is_email') !== []);
}

foreach (['auto_core_update_send_email', 'auto_plugin_update_send_email', 'auto_theme_update_send_email'] as $openstream_hook) {
    add_filter($openstream_hook, static function ($send) {
        return $send && openstream_auto_update_has_recipients();
    }, 99);
}

foreach (['auto_core_update_email', 'auto_plugin_theme_update_email', 'automatic_updates_debug_email'] as $openstream_hook) {
    add_filter($openstream_hook, function ($email) {
        $to = is_array($email['to'] ?? null) ? $email['to'] : array_filter(array_map('trim', explode(',', (string) ($email['to'] ?? ''))));
        if (!openstream_auto_update_notify_admin()) {
            $to = [];
        }
        if (is_email(openstream_auto_update_email())) {
            $to[] = openstream_auto_update_email();
        }
        if (defined('OPENSTREAM_AUTO_UPDATE_NOTIFY')) {
            $to = array_merge($to, array_filter(array_map('trim', explode(',', (string) OPENSTREAM_AUTO_UPDATE_NOTIFY)), 'is_email'));
        }
        $email['to'] = array_values(array_unique($to));
        $email['body'] = openstream_auto_update_mail_footer(openstream_auto_update_mail_greeting((string) ($email['body'] ?? '')));
        return $email;
    }, 99);
}
unset($openstream_hook);

/**
 * Replace the WordPress.org support forum hint and "The WordPress Team" with your own
 * contact (only if OPENSTREAM_AUTO_UPDATE_CONTACT is set). Paragraph-based rather than
 * by wording, because the text differs per language, formality and mail type.
 */
function openstream_auto_update_mail_footer(string $body): string
{
    $contact = defined('OPENSTREAM_AUTO_UPDATE_CONTACT') ? trim((string) OPENSTREAM_AUTO_UPDATE_CONTACT) : '';
    if ($contact === '') {
        return $body;
    }
    $team = defined('OPENSTREAM_AUTO_UPDATE_TEAM') ? trim((string) OPENSTREAM_AUTO_UPDATE_TEAM) : '';
    $paragraphs = preg_split('/\R{2,}/', trim($body)) ?: [];
    $keep = array_filter($paragraphs, static function (string $p): bool {
        $t = trim($p);
        return !preg_match('~https?://([a-z-]+\.)?wordpress\.org/support~i', $t)
            && !preg_match('/^(Das WordPress-Team|The WordPress Team|L.équipe WordPress|Il team di WordPress)\.?$/iu', $t);
    });
    $locale = (string) get_locale();
    $german = strpos($locale, 'de') === 0;
    if (!$german) {
        $keep[] = 'If you have any questions or notice anything after the update, please contact us: ' . $contact;
    } elseif (openstream_auto_update_formal() ?? openstream_auto_update_locale_is_formal($locale)) {
        $keep[] = 'Bei Fragen oder falls Ihnen nach dem Update etwas auffällt, melden Sie sich bitte bei uns: ' . $contact;
    } else {
        $keep[] = 'Bei Fragen oder falls dir nach dem Update etwas auffällt, melde dich bitte bei uns: ' . $contact;
    }
    if ($team !== '') {
        $keep[] = $german ? 'Das Team von ' . $team : 'The ' . $team . ' team';
    }
    return implode("\n\n", $keep) . "\n";
}

/**
 * Replace the leading "Howdy!" (translated: "Hallo!", "Bonjour !" …) with
 * OPENSTREAM_AUTO_UPDATE_GREETING, followed by an empty line.
 */
function openstream_auto_update_mail_greeting(string $body): string
{
    $greeting = defined('OPENSTREAM_AUTO_UPDATE_GREETING') ? trim((string) OPENSTREAM_AUTO_UPDATE_GREETING) : '';
    if ($greeting === '') {
        return $body;
    }
    return (string) preg_replace('/^\s*\p{L}+(?: \p{L}+)?\s?!\s*/u', $greeting . "\n\n", $body, 1);
}

// ---------------------------------------------------------------------------
// Du/Sie: German update mails in the wanted form of address
// ---------------------------------------------------------------------------
//
// WordPress translates the mails with the locale of the admin user (or the site). The form
// of address comes from that translation: de_DE and de_CH_informal say "du", de_DE_formal
// and (current) de_CH say "Sie". With OPENSTREAM_AUTO_UPDATE_FORMAL the run checks the
// translation actually loaded and, if it uses the other form, switches to the next variant
// that does (installed on demand) – and back afterwards. Without the constant nothing changes.

add_action('wp_maybe_auto_update', 'openstream_auto_update_switch_locale', -1);
add_action('wp_maybe_auto_update', 'openstream_auto_update_restore_locale', 100);

/** true = "Sie", false = "du", null = as translated. */
function openstream_auto_update_formal(): ?bool
{
    return defined('OPENSTREAM_AUTO_UPDATE_FORMAL') ? (bool) OPENSTREAM_AUTO_UPDATE_FORMAL : null;
}

function openstream_auto_update_locale_is_formal(string $locale): bool
{
    if (substr($locale, -9) === '_informal') {
        return false;
    }
    return substr($locale, -7) === '_formal' || $locale === 'de_CH';
}

/**
 * Locales to try for the wanted form of address, in order. The current locale comes
 * first: its translation may already be right (or wrong – older de_CH translations
 * say "du" in the update mails although de_CH is formal today).
 *
 * @return string[]
 */
function openstream_auto_update_candidates(string $locale, bool $formal): array
{
    $base = (string) preg_replace('/_(in)?formal$/', '', $locale);
    if ($base === 'de_CH') {
        $list = $formal ? ['de_CH', 'de_DE_formal'] : ['de_CH_informal', 'de_DE'];
    } else {
        $list = [$formal ? $base . '_formal' : $base];
    }
    return array_values(array_unique(array_merge([$locale], $list)));
}

/** Does the currently loaded translation of the update mail use the wanted form of address? */
function openstream_auto_update_translation_matches(bool $formal): bool
{
    $text = __('Howdy! Some plugins have automatically updated to their latest versions on your site at %s. No further action is needed on your part.');
    return (bool) ($formal
        ? preg_match('/\b(Ihre|Ihrer|Ihrerseits|Ihnen)\b/u', $text)
        : preg_match('/\b(deine|deiner|deinerseits|dir|du)\b/u', $text));
}

/** Make sure the core translation of $locale is installed (downloads it if needed). */
function openstream_auto_update_ensure_language(string $locale): bool
{
    if (in_array($locale, get_available_languages(), true)) {
        return true;
    }
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/translation-install.php';
    $allow = static function ($allowed, $context) {
        return $context === 'download_language_pack' ? true : $allowed;
    };
    add_filter('file_mod_allowed', $allow, 20, 2);
    $ok = (bool) wp_download_language_pack($locale);
    remove_filter('file_mod_allowed', $allow, 20);
    if (!$ok) {
        error_log('[openstream-auto-updates] translation ' . $locale . ' not available – form of address unchanged');
        return false;
    }
    // The locale switcher only knows the languages installed at startup – renew it so it
    // can switch to the one just downloaded.
    if (class_exists('WP_Locale_Switcher') && !is_locale_switched()) {
        $GLOBALS['wp_locale_switcher'] = new WP_Locale_Switcher();
        $GLOBALS['wp_locale_switcher']->init();
    }
    return true;
}

/** The admin's user locale (used by WordPress for the mails) replaced by the chosen locale. */
function openstream_auto_update_user_locale_filter($value, $object_id, $meta_key, $single)
{
    $chosen = (string) ($GLOBALS['openstream_auto_update_locale'] ?? '');
    if ($meta_key !== 'locale' || $chosen === '') {
        return $value;
    }
    return $single ? $chosen : [$chosen];
}

function openstream_auto_update_switch_locale(): void
{
    $formal = openstream_auto_update_formal();
    $locale = (string) get_locale();
    if ($formal === null || strpos($locale, 'de') !== 0) {
        return;
    }
    foreach (openstream_auto_update_candidates($locale, $formal) as $candidate) {
        $switched = false;
        if ($candidate !== $locale) {
            if (!openstream_auto_update_ensure_language($candidate) || !switch_to_locale($candidate)) {
                continue;
            }
            $switched = true;
        }
        // WordPress < 6.8 does not load the admin translations (which hold the update mail
        // texts) during the update run after a locale switch.
        if (is_readable(WP_LANG_DIR . '/admin-' . $candidate . '.mo')) {
            load_textdomain('default', WP_LANG_DIR . '/admin-' . $candidate . '.mo', $candidate);
        }
        if (openstream_auto_update_translation_matches($formal)) {
            $GLOBALS['openstream_auto_update_locale'] = $candidate;
            $GLOBALS['openstream_auto_update_switched'] = $switched;
            add_filter('get_user_metadata', 'openstream_auto_update_user_locale_filter', 10, 4);
            return;
        }
        if ($switched) {
            restore_previous_locale();
        }
    }
    error_log('[openstream-auto-updates] no translation with the wanted form of address found – mails as translated');
}

function openstream_auto_update_restore_locale(): void
{
    remove_filter('get_user_metadata', 'openstream_auto_update_user_locale_filter', 10);
    if (!empty($GLOBALS['openstream_auto_update_switched'])) {
        restore_previous_locale();
    }
    unset($GLOBALS['openstream_auto_update_switched'], $GLOBALS['openstream_auto_update_locale']);
}

// Update mails at the very end of the run.
//
// WordPress sends its mails in the middle of the run, through whatever mail plugin is
// active – right after that plugin may have updated itself. Its classes from before the
// update are still loaded next to the new files, and a fatal error there ended the whole
// run (seen in practice: FluentSMTP 2.4.5 → 2.5.0, "Class ServerReplies not found"): no
// site check, no commit, no log. So the mails are held back during the run and sent once
// site check, commit and log are done, each in its own try/catch.
// This also sends the plugin/theme mail when core was updated in the same run (WordPress
// skips it then: WP_Automatic_Updater::run calls after_core_update OR after_plugin_theme_update).

foreach (['auto_plugin_update_send_email', 'auto_theme_update_send_email'] as $openstream_hook) {
    add_filter($openstream_hook, static function ($send) {
        return empty($GLOBALS['openstream_auto_update_mail_now']) ? false : $send;
    }, 100);
}
unset($openstream_hook);

/** Core mail: remember WordPress' arguments and send it later (send_email is protected). */
add_filter('auto_core_update_send_email', static function ($send, $type = '', $core_update = null, $result = null) {
    if (!empty($GLOBALS['openstream_auto_update_mail_now'])) {
        return $send;
    }
    if ($send) {
        $GLOBALS['openstream_auto_update_core_mail'] = [$type, $core_update, $result];
    }
    return false;
}, 100, 4);

add_action('automatic_updates_complete', 'openstream_auto_update_send_mails', 40);

/** wp_mail() that cannot end the run: a mail plugin may be half-updated in this request. */
function openstream_auto_update_safe_mail(...$args): bool
{
    try {
        return (bool) wp_mail(...$args);
    } catch (Throwable $e) {
        error_log('[openstream-auto-updates] mail failed: ' . $e->getMessage());
        return false;
    }
}

/** Name kept from 1.25.0 and earlier (only the core case was handled then). */
function openstream_auto_update_plugin_mail_after_core($results): void
{
    openstream_auto_update_send_mails($results);
}

function openstream_auto_update_send_mails($results): void
{
    if (!class_exists('WP_Automatic_Updater')) {
        return;
    }
    $GLOBALS['openstream_auto_update_mail_now'] = true;
    $core = $GLOBALS['openstream_auto_update_core_mail'] ?? null;
    unset($GLOBALS['openstream_auto_update_core_mail']);
    if (is_array($core) && method_exists('WP_Automatic_Updater', 'send_email')) {
        try {
            $method = new ReflectionMethod('WP_Automatic_Updater', 'send_email');
            $method->setAccessible(true);
            $method->invoke(new WP_Automatic_Updater(), ...$core);
        } catch (Throwable $e) {
            error_log('[openstream-auto-updates] core update mail failed: ' . $e->getMessage());
        }
    }
    if (is_array($results) && (!empty($results['plugin']) || !empty($results['theme']))
        && method_exists('WP_Automatic_Updater', 'after_plugin_theme_update')) {
        try {
            $method = new ReflectionMethod('WP_Automatic_Updater', 'after_plugin_theme_update');
            $method->setAccessible(true);
            $method->invoke(new WP_Automatic_Updater(), $results);
        } catch (Throwable $e) {
            error_log('[openstream-auto-updates] plugin/theme update mail failed: ' . $e->getMessage());
        }
    }
    $GLOBALS['openstream_auto_update_mail_now'] = false;
}

// ---------------------------------------------------------------------------
// Version dependencies between plugins
//
// WPML add-ons (String Translation, WooCommerce Multilingual, ACFML, Media …) declare in
// wpml-dependencies.json which WPML core version they need. If an add-on is updated while
// the core is held back (e.g. by its update risk), the add-on does not boot and WPML throws
// a fatal error on every AJAX request – seen in practice: checkout broken for days while
// the home page, and with it WordPress' own fatal error check, kept working.
// Same idea for WooCommerce extensions with "WC requires at least".
// Checked after the download, before the installed version is removed: if a requirement
// is not met, the update is aborted and the installed version stays. A later run (e.g. the
// follow-up run after the core update) installs it.
// ---------------------------------------------------------------------------

add_filter('upgrader_source_selection', 'openstream_auto_update_check_dependencies', 20, 4);

function openstream_auto_update_check_dependencies($source, $remote_source = '', $upgrader = null, $hook_extra = [])
{
    if (is_wp_error($source) || empty($hook_extra['plugin'])
        || !class_exists('Automatic_Upgrader_Skin') || !(($upgrader->skin ?? null) instanceof Automatic_Upgrader_Skin)) {
        return $source; // manual updates stay the admin's decision
    }
    $unmet = openstream_auto_update_unmet_dependencies(trailingslashit((string) $source), (string) $hook_extra['plugin']);
    if ($unmet === []) {
        return $source;
    }
    $message = sprintf('%s needs %s', dirname((string) $hook_extra['plugin']), implode(', ', $unmet));
    error_log('[openstream-auto-updates] plugin ' . $message . ' – update held back, installed version stays');
    return new WP_Error('openstream_dependency_unmet', $message);
}

/**
 * Requirements of the new package that the installed plugins do not meet.
 *
 * @return string[] e.g. "sitepress-multilingual-cms >= 5.4.0 (installed 5.3.0)"
 */
function openstream_auto_update_unmet_dependencies(string $package, string $file): array
{
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $installed = [];
    foreach (get_plugins() as $f => $data) {
        $installed[dirname($f)] = (string) ($data['Version'] ?? '');
    }

    $required = [];
    if (is_file($package . 'wpml-dependencies.json')) {
        $json = json_decode((string) file_get_contents($package . 'wpml-dependencies.json'), true);
        foreach (is_array($json) ? $json : [] as $slug => $version) {
            $required[(string) $slug] = (string) $version;
        }
    }
    $main = $package . basename($file);
    if (dirname($file) !== 'woocommerce' && is_file($main)) {
        $wc = (string) (get_file_data($main, ['wc' => 'WC requires at least'])['wc'] ?? '');
        if ($wc !== '') {
            $required['woocommerce'] = $wc;
        }
    }

    $unmet = [];
    foreach ($required as $slug => $version) {
        // Only installed dependencies count: a missing one is reported by WordPress itself.
        if (isset($installed[$slug]) && $version !== '' && version_compare($installed[$slug], $version, '<')) {
            $unmet[] = sprintf('%s >= %s (installed %s)', $slug, $version, $installed[$slug]);
        }
    }
    return $unmet;
}

// ---------------------------------------------------------------------------
// Check the site after the run and roll back
//
// WordPress' own fatal error check after a plugin update only loads the home page. An
// update that breaks admin-ajax.php or the WooCommerce AJAX endpoints (cart, checkout)
// slips through. After every run that changed something, this requests the home page,
// admin-ajax.php and – with WooCommerce – wc-ajax. If one of them answers with HTTP 5xx,
// the plugins and themes of this run are restored from the updater's backups (they exist
// until the end of the request), the rolled-back versions are not installed automatically
// again, and a mail goes to OPENSTREAM_AUTO_UPDATE_EMAIL (or the admin address).
// Core updates cannot be rolled back – the mail says so.
// ---------------------------------------------------------------------------

add_action('automatic_updates_complete', 'openstream_auto_update_check_site', 15);

/**
 * @param array $results ['core' => [...], 'plugin' => [...], 'theme' => [...], 'translation' => [...]]
 */
function openstream_auto_update_check_site($results): void
{
    if (!is_array($results)) {
        return;
    }
    $items = [];
    $core = false;
    foreach (['core', 'plugin', 'theme'] as $type) {
        foreach ((array) ($results[$type] ?? []) as $r) {
            $res = is_object($r) ? ($r->result ?? null) : null;
            if (!$res || is_wp_error($res) || !isset($r->item)) {
                continue;
            }
            if ($type === 'core') {
                $core = true;
                continue;
            }
            $slug = $type === 'plugin' ? dirname((string) ($r->item->plugin ?? '')) : (string) ($r->item->theme ?? '');
            if ($slug !== '' && $slug !== '.') {
                $items[] = ['type' => $type, 'slug' => $slug, 'version' => (string) ($r->item->new_version ?? ''),
                    'name' => wp_strip_all_tags((string) ($r->name ?? $slug))];
            }
        }
    }
    if ($items === [] && !$core) {
        return;
    }

    sleep(2); // same as WordPress: give the loopback a moment to load the new code
    $failed = openstream_auto_update_probe();
    if ($failed !== []) {
        sleep(10); // a single 5xx under load is no reason to roll back – ask again
        $failed = openstream_auto_update_probe();
    }
    if ($failed === []) {
        return;
    }
    error_log('[openstream-auto-updates] site check after the run failed: ' . implode('; ', $failed));

    $restored = $items !== [] ? openstream_auto_update_restore($items) : [];
    $after = [];
    if ($restored !== []) {
        $remember = (array) get_site_option('openstream_auto_update_rolled_back', []);
        foreach ($restored as $i) {
            $remember[$i['type'] . ':' . $i['slug']] = $i['version'];
            $GLOBALS['openstream_auto_update_rolled_back_now'][$i['type'] . ':' . $i['slug']] = true;
        }
        update_site_option('openstream_auto_update_rolled_back', $remember);
        openstream_auto_update_flush_caches($results);
        sleep(2);
        $after = openstream_auto_update_probe();
    }

    $site = home_url();
    $lines = ['The site check after the automatic updates failed:', '- ' . implode("\n- ", $failed), ''];
    $lines[] = $restored !== []
        ? "Rolled back (these versions are not installed automatically again):\n- "
            . implode("\n- ", array_map(static function ($i) { return $i['name'] . ' ' . $i['version']; }, $restored))
        : 'Nothing could be rolled back.';
    if (count($restored) < count($items)) {
        $lines[] = "Not rolled back (no backup):\n- " . implode("\n- ", array_map(static function ($i) {
            return $i['name'] . ' ' . $i['version'];
        }, array_udiff($items, $restored, static function ($a, $b) {
            return strcmp($a['type'] . $a['slug'], $b['type'] . $b['slug']);
        })));
    }
    if ($core) {
        $lines[] = 'WordPress core was updated in the same run and cannot be rolled back.';
    }
    $lines[] = '';
    $lines[] = $restored === [] ? 'The site is probably still broken – please check it now.'
        : ($after === [] ? 'After the rollback the site check passes again.'
            : "After the rollback the site check STILL fails – please check the site now:\n- " . implode("\n- ", $after));
    $to = openstream_auto_update_email();
    openstream_auto_update_safe_mail(
        is_email($to) ? $to : (string) get_site_option('admin_email'),
        '[' . wp_parse_url($site, PHP_URL_HOST) . '] Auto-update ' . ($restored !== [] && $after === [] ? 'rolled back' : 'broke the site'),
        implode("\n", $lines) . "\n\nSite: " . $site
    );
}

/**
 * Loopback requests to the endpoints that must keep working. POST bypasses page caches.
 *
 * @return string[] failed checks, e.g. "admin-ajax.php: HTTP 500"; [] = all fine or not testable
 */
function openstream_auto_update_probe(): array
{
    $bust = 'openstream_check=' . time();
    $checks = [
        'home page' => ['GET', add_query_arg('openstream_check', time(), home_url('/'))],
        'admin-ajax.php' => ['POST', admin_url('admin-ajax.php') . '?' . $bust],
    ];
    if (class_exists('WooCommerce')) {
        $checks['wc-ajax'] = ['POST', add_query_arg(['wc-ajax' => 'get_refreshed_fragments', 'openstream_check' => time()], home_url('/'))];
    }
    $failed = [];
    foreach ($checks as $label => [$method, $url]) {
        $res = wp_remote_request($url, [
            'method' => $method,
            'timeout' => 30,
            'redirection' => 3,
            'headers' => ['Cache-Control' => 'no-cache'],
            'body' => $method === 'POST' ? ['action' => 'openstream_check'] : null,
            /** This filter is documented in wp-includes/class-wp-http-streams.php */
            'sslverify' => apply_filters('https_local_ssl_verify', false),
        ]);
        // No answer at all (loopback blocked, timeout) proves nothing – only a 5xx counts.
        $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
        if ($code >= 500) {
            $failed[] = $label . ': HTTP ' . $code;
        } elseif ($code === 0) {
            error_log('[openstream-auto-updates] site check ' . $label . ' not possible: ' . $res->get_error_message());
        }
    }
    return $failed;
}

/**
 * Restore plugins/themes from the updater's backups (wp-content/upgrade-temp-backup).
 *
 * @param array<int, array{type:string, slug:string, version:string, name:string}> $items
 * @return array<int, array{type:string, slug:string, version:string, name:string}> restored items
 */
function openstream_auto_update_restore(array $items): array
{
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    if (!method_exists('WP_Upgrader', 'restore_temp_backup') || !WP_Filesystem()) {
        return [];
    }
    $upgrader = new WP_Upgrader(new Automatic_Upgrader_Skin());
    $upgrader->init();
    $restored = [];
    foreach ($items as $i) {
        $dir = $i['type'] === 'plugin' ? 'plugins' : 'themes';
        if (!is_dir(WP_CONTENT_DIR . '/upgrade-temp-backup/' . $dir . '/' . $i['slug'])) {
            continue;
        }
        $backup = [['dir' => $dir, 'slug' => $i['slug'], 'src' => $i['type'] === 'plugin' ? WP_PLUGIN_DIR : get_theme_root($i['slug'])]];
        $result = $upgrader->restore_temp_backup($backup);
        if ($result === true) {
            $restored[] = $i;
        } else {
            error_log('[openstream-auto-updates] rollback of ' . $i['slug'] . ' failed'
                . (is_wp_error($result) ? ': ' . $result->get_error_message() : ''));
        }
    }
    if ($restored !== [] && function_exists('wp_opcache_invalidate_directory')) {
        foreach ($restored as $i) {
            wp_opcache_invalidate_directory(($i['type'] === 'plugin' ? WP_PLUGIN_DIR : get_theme_root($i['slug'])) . '/' . $i['slug']);
        }
    }
    return $restored;
}

/** Was this plugin/theme rolled back by the site check of the current run? */
function openstream_auto_update_rolled_back_now(string $type, $item): bool
{
    $slug = $type === 'plugin' ? dirname((string) ($item->plugin ?? '')) : (string) ($item->theme ?? '');
    return isset($GLOBALS['openstream_auto_update_rolled_back_now'][$type . ':' . $slug]);
}

/** Was exactly this version rolled back before? Then it is not installed automatically. */
function openstream_auto_update_rolled_back(string $type, string $slug, string $version): bool
{
    $list = (array) get_site_option('openstream_auto_update_rolled_back', []);
    return $version !== '' && ($list[$type . ':' . $slug] ?? null) === $version;
}

// WordPress mails the "your site has a technical problem" notice (recovery mode) to the
// admin address only – often the client, who does not know what to do with it.
add_filter('recovery_mode_email', function ($email) {
    $copy = openstream_auto_update_email();
    if (is_array($email) && is_email($copy) && strpos((string) ($email['to'] ?? ''), $copy) === false) {
        $email['to'] = trim((string) ($email['to'] ?? '') . ',' . $copy, ',');
    }
    return $email;
});

// ---------------------------------------------------------------------------
// Follow-up run for dependent updates
//
// If plugins/themes were updated, ONE more run follows 2 minutes later with freshly
// cleared update caches. This picks up updates that are only offered after the first
// one (e.g. bundled plugins matching a new theme version, WooCommerce extensions).
// A follow-up run never triggers another one.
// ---------------------------------------------------------------------------

add_action('automatic_updates_complete', 'openstream_auto_update_schedule_followup', 30);
add_action('wp_maybe_auto_update', 'openstream_auto_update_prepare_followup', 0);
// After the run (even if it had nothing to do) remove the follow-up marker.
add_action('wp_maybe_auto_update', static function (): void {
    if (get_site_option('openstream_auto_update_followup') === 'running') {
        delete_site_option('openstream_auto_update_followup');
    }
}, 100);

function openstream_auto_update_schedule_followup($results): void
{
    // This run was a follow-up itself -> end the chain.
    if (get_site_option('openstream_auto_update_followup') === 'running') {
        delete_site_option('openstream_auto_update_followup');
        return;
    }
    $changed = false;
    foreach (['plugin', 'theme'] as $t) {
        foreach ((array) ($results[$t] ?? []) as $r) {
            if (is_object($r) && ($r->result ?? null) && !is_wp_error($r->result)) {
                $changed = true;
            }
        }
    }
    if (!$changed) {
        return;
    }
    update_site_option('openstream_auto_update_followup', 'scheduled');
    wp_schedule_single_event(time() + 120, 'wp_maybe_auto_update');
}

/** Before the follow-up run: clear update caches so vendor updaters offer again. */
function openstream_auto_update_prepare_followup(): void
{
    if (get_site_option('openstream_auto_update_followup') !== 'scheduled') {
        return;
    }
    update_site_option('openstream_auto_update_followup', 'running');
    delete_site_transient('update_plugins');
    delete_site_transient('update_themes');
}

// ---------------------------------------------------------------------------
// Warning when a run broke off
//
// A run that gets killed (web server time limit on wp-cron.php, out of memory) never
// reaches automatic_updates_complete: the updates may be installed, but there is no site
// check, no commit, no update log, no update mail and no cache flush. Each run leaves a
// marker that it removes at its end; if the next run still finds one, a mail goes to
// OPENSTREAM_AUTO_UPDATE_EMAIL. Nothing is committed for the broken run on purpose: its
// state may be half-finished, someone should look at it first.
// ---------------------------------------------------------------------------

add_action('wp_maybe_auto_update', 'openstream_auto_update_run_start', -10);
add_action('wp_maybe_auto_update', 'openstream_auto_update_run_end', PHP_INT_MAX);

function openstream_auto_update_run_start(): void
{
    $marker = get_site_option('openstream_auto_update_running');
    // Younger than WordPress' own update lock (1 hour): another run is still going,
    // WordPress ends this one right away.
    if (is_array($marker) && (int) ($marker['time'] ?? 0) > time() - HOUR_IN_SECONDS) {
        return;
    }
    if (is_array($marker)) {
        openstream_auto_update_broken_run_mail($marker);
    }
    update_site_option('openstream_auto_update_running', ['time' => time()] + openstream_auto_update_versions());
    $GLOBALS['openstream_auto_update_run_owner'] = true;
    // Keep a fatal error for the mail of the next run. WordPress' fatal error handler is an
    // earlier shutdown function and ends with wp_die(), so later shutdown functions never
    // run: record it from its message filter, the own shutdown function covers the case
    // without that handler (WP_DISABLE_FATAL_ERROR_HANDLER).
    add_filter('wp_php_error_args', static function ($args, $error) {
        openstream_auto_update_record_fatal(is_array($error) ? $error : null);
        return $args;
    }, 10, 2);
    register_shutdown_function(static function (): void {
        openstream_auto_update_record_fatal(error_get_last());
    });
}

function openstream_auto_update_record_fatal(?array $e): void
{
    if (empty($GLOBALS['openstream_auto_update_run_owner']) || !$e
        || !in_array($e['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        return;
    }
    $marker = get_site_option('openstream_auto_update_running');
    if (is_array($marker) && empty($marker['error'])) {
        $marker['error'] = $e['message'] . ' in ' . $e['file'] . ':' . $e['line'];
        update_site_option('openstream_auto_update_running', $marker);
    }
}

function openstream_auto_update_run_end(): void
{
    if (!empty($GLOBALS['openstream_auto_update_run_owner'])) {
        delete_site_option('openstream_auto_update_running');
        unset($GLOBALS['openstream_auto_update_run_owner']);
    }
}

/** @param array $marker ['time' => int, 'core' => string, 'plugin' => [...], 'theme' => [...], 'error' => ?string] */
function openstream_auto_update_broken_run_mail(array $marker): void
{
    $site = home_url();
    $now = openstream_auto_update_versions();
    $changes = [];
    if ((string) ($marker['core'] ?? '') !== $now['core']) {
        $changes[] = 'WordPress ' . ($marker['core'] ?? '?') . ' -> ' . $now['core'];
    }
    foreach (['plugin', 'theme'] as $type) {
        foreach ($now[$type] as $key => $version) {
            $old = (string) (($marker[$type] ?? [])[$key] ?? '');
            if ($old !== $version) {
                $changes[] = ($type === 'plugin' ? dirname((string) $key) : $key) . ' ' . ($old !== '' ? $old : 'new') . ' -> ' . $version;
            }
        }
    }

    $root = untrailingslashit(ABSPATH);
    $git = '';
    if (is_dir($root . '/.git') && function_exists('exec')) {
        $out = openstream_auto_update_run('cd ' . escapeshellarg($root) . ' && ' . openstream_auto_update_git_env() . ' git status --porcelain 2>&1', $code);
        $count = $code === 0 ? count(array_filter(explode("\n", $out), 'strlen')) : null;
        $git = "\n\nGit: " . ($count === null ? 'status not available' : $count . ' uncommitted change(s)')
            . ". The next run that updates something commits them along with its own changes;"
            . " to commit now: cd " . $root . ' && git add -A && git commit && git push';
    }

    $started = wp_date('d.m.Y H:i', (int) $marker['time']);
    error_log('[openstream-auto-updates] the run started ' . $started . ' broke off'
        . (!empty($marker['error']) ? ': ' . $marker['error'] : ''));
    $to = openstream_auto_update_email();
    openstream_auto_update_safe_mail(
        is_email($to) ? $to : (string) get_site_option('admin_email'),
        '[' . wp_parse_url($site, PHP_URL_HOST) . '] Auto-update run broke off',
        'The auto-update run started ' . $started . ' never reached its end: no site check or rollback,'
            . ' no commit, no update log, no update mail and no cache flush for it.'
            . "\n\nSite: " . $site
            . "\n\nChanged since the run started:\n" . ($changes !== [] ? '- ' . implode("\n- ", $changes) : '- no plugin, theme or core version (translations may have changed)')
            . (!empty($marker['error']) ? "\n\nFatal error:\n" . $marker['error'] : '')
            . $git
            . "\n\nPlease check the site. A frequent cause is a web server time limit on wp-cron.php:"
            . ' use a real cron job (DISABLE_WP_CRON plus wp cron event run --due-now).'
    );
}

/** Installed core, plugin (by file) and theme versions. */
function openstream_auto_update_versions(): array
{
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $plugins = [];
    foreach (get_plugins() as $file => $data) {
        $plugins[$file] = (string) ($data['Version'] ?? '');
    }
    $themes = [];
    foreach (wp_get_themes() as $slug => $theme) {
        $themes[$slug] = (string) $theme->get('Version');
    }
    return [
        'core' => (string) get_bloginfo('version'),
        'plugin' => $plugins,
        'theme' => $themes,
    ];
}

// ---------------------------------------------------------------------------
// Flush caches after the run
//
// Otherwise a page cache keeps serving HTML that references files of the old version
// (seen in practice: a cookie banner script returned 404 until the page cache was flushed).
// Runs with translations only keep the page caches: no file references change, and on most
// sites such runs come almost daily – each flush left the page cache cold, so every visitor
// (and every scraper) hit PHP until it filled up again. LiteSpeed Cache purges on its own
// after every upgrade ("Purge All On Upgrade"), so its hooks are skipped for these runs too.
// ---------------------------------------------------------------------------

add_action('automatic_updates_complete', 'openstream_auto_update_flush_caches', 5);
add_action('upgrader_process_complete', 'openstream_auto_update_keep_litespeed_translations', 5, 2);

/** True if the run changed translations only (failed updates changed nothing). */
function openstream_auto_update_only_translations($results): bool
{
    foreach (['core', 'plugin', 'theme'] as $t) {
        foreach ((array) ($results[$t] ?? []) as $r) {
            if (is_object($r) && !empty($r->result) && !is_wp_error($r->result)) {
                return false;
            }
        }
    }
    return !empty($results['translation']);
}

/**
 * LiteSpeed purges on upgrader_process_complete for language packs too. Translations come
 * last in an automatic run, so the hook stays removed for the rest of the request.
 */
function openstream_auto_update_keep_litespeed_translations($upgrader, $hook_extra = []): void
{
    if (($hook_extra['type'] ?? '') === 'translation'
        && is_object($upgrader) && isset($upgrader->skin) && $upgrader->skin instanceof Automatic_Upgrader_Skin) {
        remove_action('upgrader_process_complete', 'LiteSpeed\Purge::purge_all');
    }
}

function openstream_auto_update_flush_caches($results): void
{
    $any = false;
    foreach (['plugin', 'theme', 'core', 'translation'] as $t) {
        if (!empty($results[$t])) { $any = true; }
    }
    if (!$any) {
        return;
    }
    $done = [];
    $try = static function (string $label, callable $fn) use (&$done): void {
        try { $fn(); $done[] = $label; } catch (Throwable $e) { error_log('[openstream-auto-updates] Cache ' . $label . ': ' . $e->getMessage()); }
    };
    $try('object cache', static function () { wp_cache_flush(); });
    if (openstream_auto_update_only_translations($results)) {
        remove_action('automatic_updates_complete', 'LiteSpeed\Purge::purge_all');
        error_log('[openstream-auto-updates] translations only, page caches kept: ' . implode(', ', $done));
        return;
    }
    if (!is_multisite()) {
        openstream_auto_update_flush_page_caches($try);
        error_log('[openstream-auto-updates] caches flushed: ' . implode(', ', $done));
        return;
    }

    // Multisite: the updater runs on the main site only, but page caches such as Hummingbird
    // and WP Rocket purge the current site only. So flush on every site of the network.
    // Hummingbird takes the host from HTTP_HOST (the main site in cron), not from the site.
    $host = static function () { return (string) wp_parse_url(home_url(), PHP_URL_HOST); };
    add_filter('wphb_page_cache_http_host', $host, 99);
    $sites = get_sites([
        'fields' => 'ids', 'number' => 0, 'network_id' => get_current_network_id(),
        'archived' => 0, 'deleted' => 0, 'spam' => 0,
    ]);
    foreach ($sites as $id) {
        switch_to_blog((int) $id);
        openstream_auto_update_flush_page_caches($try);
        restore_current_blog();
    }
    remove_filter('wphb_page_cache_http_host', $host, 99);
    error_log('[openstream-auto-updates] caches flushed on ' . count($sites) . ' sites: ' . implode(', ', array_unique($done)));
}

/** Page caches of the current site. */
function openstream_auto_update_flush_page_caches(callable $try): void
{
    if (function_exists('w3tc_flush_all')) { $try('W3 Total Cache', static function () { w3tc_flush_all(); }); }
    if (function_exists('rocket_clean_domain')) { $try('WP Rocket', static function () { rocket_clean_domain(); }); }
    if (has_action('litespeed_purge_all') || defined('LSCWP_V')) { $try('LiteSpeed', static function () { do_action('litespeed_purge_all'); }); }
    if (function_exists('wp_cache_clear_cache')) { $try('WP Super Cache', static function () { wp_cache_clear_cache(); }); }
    if (isset($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) { $try('WP Fastest Cache', static function () { $GLOBALS['wp_fastest_cache']->deleteCache(true); }); }
    if (class_exists('autoptimizeCache')) { $try('Autoptimize', static function () { autoptimizeCache::clearall(); }); }
    if (function_exists('sg_cachepress_purge_cache')) { $try('SiteGround', static function () { sg_cachepress_purge_cache(); }); }
    if (has_action('breeze_clear_all_cache')) { $try('Breeze', static function () { do_action('breeze_clear_all_cache'); }); }
    if (has_action('wphb_clear_page_cache')) { $try('Hummingbird', static function () { do_action('wphb_clear_page_cache'); }); }
}

// ---------------------------------------------------------------------------
// Git: commit and push the auto-updates on production
//
// Only if OPENSTREAM_AUTO_UPDATE_TICKET is set and ABSPATH is a Git repository.
// Never pulls. If commit/push fails, a mail goes to OPENSTREAM_AUTO_UPDATE_EMAIL
// (or the admin address).
// ---------------------------------------------------------------------------

add_action('automatic_updates_complete', 'openstream_auto_update_git_commit', 20);

/**
 * @param array $results ['core' => [...], 'plugin' => [...], 'theme' => [...], 'translation' => [...]]
 */
function openstream_auto_update_git_commit($results): void
{
    $ticket = defined('OPENSTREAM_AUTO_UPDATE_TICKET') ? trim((string) OPENSTREAM_AUTO_UPDATE_TICKET) : '';
    $root = untrailingslashit(ABSPATH);
    if ($ticket === '' || !is_dir($root . '/.git')) {
        return;
    }
    if (!function_exists('exec')) {
        openstream_auto_update_git_fail('exec() is disabled on this server', '');
        return;
    }

    $updated = openstream_auto_update_summary(is_array($results) ? $results : []);
    if ($updated === []) {
        return;
    }

    $git = 'cd ' . escapeshellarg($root) . ' && ' . openstream_auto_update_git_env() . ' git';

    // Everything .gitignore does not exclude (uploads/caches belong there) – except the
    // updater's work/backup folders: they still exist during automatic_updates_complete
    // and would otherwise add thousands of files. They go into .git/info/exclude (local,
    // does not change the repo). Do NOT pass them as :(exclude) pathspecs: if they are in
    // .gitignore as well, git add aborts with exit 1 after having staged files already.
    openstream_auto_update_local_excludes($root);

    // Only the folders of what was updated: changes someone made by hand on production
    // (e.g. a developer editing a plugin) must not end up under "Automatic updates" with
    // a misleading message. They are reported instead (see below).
    $paths = openstream_auto_update_git_paths(is_array($results) ? $results : [], $root, $git);
    if ($paths === []) {
        openstream_auto_update_git_foreign($root, $git);
        return;
    }
    $spec = implode(' ', array_map('escapeshellarg', $paths));
    $out = openstream_auto_update_run($git . ' add -A -- ' . $spec . ' 2>&1', $code);
    if ($code !== 0) {
        openstream_auto_update_git_fail('git add failed', $out);
        return;
    }
    openstream_auto_update_run($git . ' diff --cached --quiet -- ' . $spec, $code);
    if ($code === 0) {
        openstream_auto_update_git_foreign($root, $git);
        return; // nothing new in the repo (e.g. only ignored files changed)
    }

    $subject = $ticket . ': Automatic updates: ' . implode(', ', array_slice($updated, 0, 3))
        . (count($updated) > 3 ? ' (+' . (count($updated) - 3) . ' more)' : '');
    $message = $subject . "\n\nUpdated by the WordPress auto-updater on production:\n- " . implode("\n- ", $updated) . "\n";
    $msgFile = wp_tempnam('openstream-auto-update-commit');
    file_put_contents($msgFile, $message);
    // With pathspec, so that anything staged by hand stays out of the commit as well.
    $out = openstream_auto_update_run($git . ' commit -q -F ' . escapeshellarg($msgFile) . ' -- ' . $spec . ' 2>&1', $code);
    @unlink($msgFile);
    if ($code !== 0) {
        openstream_auto_update_git_fail('git commit failed', $out);
        return;
    }

    $GLOBALS['openstream_auto_update_commit'] = trim(openstream_auto_update_run($git . ' rev-parse --short HEAD', $code));

    $out = openstream_auto_update_run($git . ' push -q origin HEAD 2>&1', $code);
    if ($code !== 0) {
        openstream_auto_update_git_fail('git push failed (the commit exists locally on production)', $out);
    }
    openstream_auto_update_git_foreign($root, $git);
}

/**
 * Repo-relative paths touched by the successful updates of this run: the plugin or theme
 * folder (or single plugin file), for core the core files and folders, plus the language
 * folder for core and translation updates. Only existing paths that .gitignore does not
 * exclude (git add aborts on an ignored pathspec).
 *
 * @return string[]
 */
function openstream_auto_update_git_paths(array $results, string $root, string $git): array
{
    $abs = [];
    foreach ($results as $type => $items) {
        foreach ((array) $items as $r) {
            $res = is_object($r) ? ($r->result ?? null) : null;
            if (!$res || is_wp_error($res) || !isset($r->item) || openstream_auto_update_rolled_back_now((string) $type, $r->item)) {
                continue;
            }
            $item = $r->item;
            if ($type === 'plugin' && !empty($item->plugin)) {
                $dir = dirname((string) $item->plugin);
                $abs[] = WP_PLUGIN_DIR . '/' . ($dir === '.' ? (string) $item->plugin : $dir);
            } elseif ($type === 'theme' && !empty($item->theme)) {
                $abs[] = get_theme_root((string) $item->theme) . '/' . $item->theme;
            } elseif ($type === 'translation') {
                $abs[] = WP_LANG_DIR;
            } elseif ($type === 'core') {
                $abs[] = WP_LANG_DIR;
                foreach (['wp-admin', 'wp-includes', 'index.php', 'license.txt', 'readme.html', 'xmlrpc.php'] as $f) {
                    $abs[] = $root . '/' . $f;
                }
                foreach ((array) glob($root . '/wp-*.php') as $f) {
                    if (basename((string) $f) !== 'wp-config.php') {
                        $abs[] = (string) $f;
                    }
                }
            }
        }
    }
    $paths = [];
    $prefix = rtrim(wp_normalize_path($root), '/') . '/';
    foreach (array_unique($abs) as $path) {
        $path = wp_normalize_path((string) $path);
        if (strpos($path, $prefix) !== 0 || !file_exists($path)) {
            continue; // outside the repository (e.g. Bedrock layouts) or gone
        }
        $rel = substr($path, strlen($prefix));
        openstream_auto_update_run($git . ' check-ignore -q -- ' . escapeshellarg($rel), $code);
        if ($code !== 0) {
            $paths[] = $rel;
        }
    }
    return $paths;
}

/**
 * Changes outside the automatic commit (made by hand on production): one mail per new set
 * of changes, so they get committed with a proper message instead of vanishing into the
 * next "Automatic updates" commit. Their count goes into the update log.
 */
function openstream_auto_update_git_foreign(string $root, string $git): void
{
    $status = trim(openstream_auto_update_run($git . ' status --porcelain 2>/dev/null', $code));
    if ($code !== 0) {
        return;
    }
    $lines = $status === '' ? [] : explode("\n", $status);
    $GLOBALS['openstream_auto_update_git_uncommitted'] = count($lines);
    $hash = $lines === [] ? '' : md5($status);
    if ($hash === (string) get_site_option('openstream_auto_update_git_foreign', '')) {
        return;
    }
    update_site_option('openstream_auto_update_git_foreign', $hash);
    if ($hash === '') {
        return;
    }
    $site = home_url();
    $to = openstream_auto_update_email();
    openstream_auto_update_safe_mail(
        is_email($to) ? $to : (string) get_site_option('admin_email'),
        '[' . wp_parse_url($site, PHP_URL_HOST) . '] Auto-update: ' . count($lines) . ' uncommitted change(s) not made by the updater',
        "These changes on production were not made by the auto-updater and were left out of its commit:\n\n"
            . implode("\n", array_slice($lines, 0, 30)) . (count($lines) > 30 ? "\n… (+" . (count($lines) - 30) . ' more)' : '')
            . "\n\nSite: " . $site . "\nDirectory: " . ABSPATH
            . "\n\nPlease commit them by hand with a fitting message (or revert them). This mail comes again only when the changes differ."
    );
}

/** Exclude the updater folders from Git locally (.git/info/exclude). */
function openstream_auto_update_local_excludes(string $root): void
{
    $file = $root . '/.git/info/exclude';
    $current = is_file($file) ? (string) file_get_contents($file) : '';
    $add = '';
    foreach (['/wp-content/upgrade/', '/wp-content/upgrade-temp-backup/'] as $pattern) {
        if (strpos($current, $pattern) === false) {
            $add .= $pattern . "\n";
        }
    }
    if ($add !== '') {
        @file_put_contents($file, rtrim($current) . "\n# openstream-auto-updates\n" . $add);
    }
}

/**
 * Readable list of the successfully updated components, e.g. "WordPress 6.9.10",
 * "contact-form-7 6.2.1", "translations (de_DE)".
 *
 * @return string[]
 */
function openstream_auto_update_summary(array $results): array
{
    $out = [];
    $translations = [];
    foreach ($results as $type => $items) {
        foreach ((array) $items as $r) {
            // Success = neither error nor empty (core returns the version number, not true).
            $res = is_object($r) ? ($r->result ?? null) : null;
            if (!$res || is_wp_error($res) || !isset($r->item) || openstream_auto_update_rolled_back_now((string) $type, $r->item)) {
                continue;
            }
            $item = $r->item;
            if ($type === 'core') {
                $out[] = 'WordPress ' . ($item->current ?? $item->version ?? '');
            } elseif ($type === 'translation') {
                $translations[(string) ($item->language ?? '')] = true;
            } else {
                $slug = (string) ($item->slug ?? $item->theme ?? $r->name ?? '');
                $out[] = trim($slug . ' ' . ($item->new_version ?? ''));
            }
        }
    }
    if ($translations !== []) {
        $out[] = 'translations (' . implode(', ', array_keys(array_filter($translations, 'strlen', ARRAY_FILTER_USE_KEY))) . ')';
    }
    return $out;
}

/**
 * Environment for git/ssh in web/cron context: HOME is often missing there, so ssh
 * finds neither key nor known_hosts. BatchMode prevents hanging password prompts.
 */
function openstream_auto_update_git_env(): string
{
    $home = getenv('HOME') ?: '';
    if (($home === '' || $home === '/') && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $pw = posix_getpwuid(posix_geteuid());
        $home = is_array($pw) ? (string) ($pw['dir'] ?? '') : '';
    }
    $env = 'GIT_SSH_COMMAND=' . escapeshellarg('ssh -o BatchMode=yes -o ConnectTimeout=20') . ' GIT_TERMINAL_PROMPT=0';
    if ($home !== '') {
        $env = 'HOME=' . escapeshellarg($home) . ' ' . $env;
    }
    return $env;
}

function openstream_auto_update_run(string $cmd, &$code): string
{
    $lines = [];
    $code = 1;
    exec($cmd, $lines, $code);
    return implode("\n", $lines);
}

function openstream_auto_update_git_fail(string $what, string $output): void
{
    $site = home_url();
    $output = openstream_auto_update_git_output($output);
    error_log('[openstream-auto-updates] ' . $what . ': ' . $output);
    $GLOBALS['openstream_auto_update_git_error'] = $what;
    $to = openstream_auto_update_email();
    openstream_auto_update_safe_mail(
        is_email($to) ? $to : (string) get_site_option('admin_email'),
        '[' . wp_parse_url($site, PHP_URL_HOST) . '] Auto-update: ' . $what,
        $what . "\n\nSite: " . $site . "\nDirectory: " . ABSPATH . "\n\nOutput:\n" . $output
            . "\n\nPlease commit/push manually on the server or resolve the conflict."
    );
}

/**
 * When the Git host answers with an HTML error page (e.g. Bitbucket's 500 page during an
 * outage), Git relays it line by line as "remote: …" – several KB of CSS and SVG in a
 * plain-text mail. Collapse it to title + visible text; any other output stays as it is.
 */
function openstream_auto_update_git_output(string $output): string
{
    if (stripos($output, '<html') === false) {
        return $output;
    }
    $html = [];
    $other = [];
    foreach (explode("\n", $output) as $line) {
        if (preg_match('/^remote:\s?(.*)$/', $line, $m)) {
            $html[] = $m[1];
        } else {
            $other[] = $line;
        }
    }
    $doc = implode("\n", $html);
    $title = preg_match('~<title[^>]*>(.*?)</title>~is', $doc, $m) ? $m[1] : '';
    $body = preg_replace('~<(head|svg|style|script)\b.*?</\1>~is', ' ', $doc) ?? $doc;
    $clean = static function (string $s): string {
        $s = html_entity_decode(wp_strip_all_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    };
    $text = $clean($body);
    if (function_exists('mb_strimwidth')) {
        $text = mb_strimwidth($text, 0, 500, '…');
    }
    $title = $clean($title);
    $summary = 'remote: [HTML error page from the Git host, shortened] '
        . ($title !== '' && stripos($text, $title) === false ? $title . ' – ' : '') . $text
        . "\n(An HTML error page usually means an outage at the Git host: check its status page"
        . ' and retry later. The next run with updates pushes this commit as well.)';
    return $summary . "\n" . implode("\n", $other);
}

// ---------------------------------------------------------------------------
// Update log
//
// Every auto-update run that changed something appends one entry per component to the
// site option openstream_auto_update_log (not autoloaded, entries older than 400 days are
// dropped) – the basis for a monthly report without sending mails to the client.
// Read it with: wp option get openstream_auto_update_log --format=json
// (multisite: wp site option get openstream_auto_update_log --format=json)
// ---------------------------------------------------------------------------

add_action('wp_maybe_auto_update', 'openstream_auto_update_log_snapshot', 1);
add_action('automatic_updates_complete', 'openstream_auto_update_log_write', 25);

/** Installed versions before the run, so the log can show "from → to". */
function openstream_auto_update_log_snapshot(): void
{
    $GLOBALS['openstream_auto_update_before'] = openstream_auto_update_versions();
    unset($GLOBALS['openstream_auto_update_commit'], $GLOBALS['openstream_auto_update_git_error'],
        $GLOBALS['openstream_auto_update_git_uncommitted'], $GLOBALS['openstream_auto_update_rolled_back_now']);
}

/**
 * Why an automatic update failed, for the log.
 *
 * WordPress does not always hand back a WP_Error: Plugin_Upgrader::upgrade() and
 * Theme_Upgrader::upgrade() return null when the download or unpacking fails (the
 * error only goes to the upgrader skin), and false when there is no update to install.
 * The reason is then in the skin messages ($r->messages), so they are used instead.
 * Progress lines ("Downloading update from …", "Unpacking the update…") are dropped,
 * query strings are cut from URLs (license keys of premium update servers).
 *
 * @param mixed  $res result of the upgrader
 * @param object $r   update result from WP_Automatic_Updater
 */
function openstream_auto_update_failure_reason($res, $r): string
{
    if (is_wp_error($res)) {
        return openstream_auto_update_redact_urls($res->get_error_code() . ': ' . $res->get_error_message());
    }
    $progress = [];
    foreach ([
        __('Enabling Maintenance mode&#8230;'),
        __('Disabling Maintenance mode&#8230;'),
        __('Downloading update from %s&#8230;'),
        __('Unpacking the update&#8230;'),
        __('Installing the latest version&#8230;'),
        __('Removing the old version of the plugin&#8230;'),
        __('Removing the old version of the theme&#8230;'),
        __('Plugin updated successfully.'),
        __('Theme updated successfully.'),
        __('Moving the old version to a temporary location&#8230;'),
    ] as $string) {
        $string = trim(wp_strip_all_tags(html_entity_decode($string, ENT_QUOTES, 'UTF-8')));
        $progress[] = '/^' . str_replace('%s', '.*', preg_quote($string, '/')) . '$/su';
    }
    $lines = [];
    foreach ((array) ($r->messages ?? []) as $message) {
        $message = trim(wp_strip_all_tags(html_entity_decode((string) $message, ENT_QUOTES, 'UTF-8')));
        if ($message === '') {
            continue;
        }
        foreach ($progress as $pattern) {
            if (preg_match($pattern, $message)) {
                continue 2;
            }
        }
        $lines[] = $message;
    }
    $lines = array_values(array_unique($lines));
    if ($lines !== []) {
        $text = openstream_auto_update_redact_urls(implode(' / ', $lines));
        return 'messages: ' . (strlen($text) > 500 ? substr($text, 0, 497) . '...' : $text);
    }
    return $res === false
        ? 'unknown: WordPress reported no reason (result false: no update package offered at install time)'
        : 'unknown: WordPress reported no reason (result null)';
}

/** Cuts query strings from URLs: premium update servers put license keys there. */
function openstream_auto_update_redact_urls(string $text): string
{
    return (string) preg_replace('~(https?://[^\s?#"\'<>]+)\?[^\s"\'<>]*~i', '$1?…', $text);
}

/**
 * @param array $results ['core' => [...], 'plugin' => [...], 'theme' => [...], 'translation' => [...]]
 */
function openstream_auto_update_log_write($results): void
{
    if (!is_array($results)) {
        return;
    }
    $before = $GLOBALS['openstream_auto_update_before'] ?? ['core' => '', 'plugin' => [], 'theme' => []];
    $time = gmdate('c');
    $run = [
        'time' => $time,
        'followup' => get_site_option('openstream_auto_update_followup') === 'running',
        'commit' => $GLOBALS['openstream_auto_update_commit'] ?? null,
        'git_error' => $GLOBALS['openstream_auto_update_git_error'] ?? null,
        'git_uncommitted' => $GLOBALS['openstream_auto_update_git_uncommitted'] ?? null,
    ];
    $entries = [];
    $languages = [];
    $translationErrors = 0;
    foreach ($results as $type => $items) {
        foreach ((array) $items as $r) {
            if (!is_object($r) || !isset($r->item)) {
                continue;
            }
            $res = $r->result ?? null;
            $item = $r->item;
            if ($res && !is_wp_error($res) && openstream_auto_update_rolled_back_now((string) $type, $item)) {
                $res = new WP_Error('openstream_rolled_back', 'Site check failed after the update, previous version restored');
            }
            $ok = $res && !is_wp_error($res);
            if ($type === 'translation') {
                if ($ok) {
                    $languages[(string) ($item->language ?? '')] = true;
                } else {
                    $translationErrors++;
                }
                continue;
            }
            if ($type === 'core') {
                $slug = 'wordpress';
                $from = (string) $before['core'];
                $to = (string) ($item->current ?? $item->version ?? '');
            } elseif ($type === 'plugin') {
                $file = (string) ($item->plugin ?? '');
                $slug = (string) ($item->slug ?? dirname($file));
                $from = (string) ($before['plugin'][$file] ?? '');
                $to = (string) ($item->new_version ?? '');
            } else {
                $slug = (string) ($item->theme ?? $item->slug ?? '');
                $from = (string) ($before['theme'][$slug] ?? '');
                $to = (string) ($item->new_version ?? '');
            }
            $entry = [
                'type' => (string) $type,
                'slug' => $slug,
                'name' => wp_strip_all_tags((string) ($r->name ?? $slug)),
                'from' => $from,
                'to' => $to,
                'result' => $ok ? 'updated' : 'failed',
            ];
            if (!$ok) {
                $entry['error'] = openstream_auto_update_failure_reason($res, $r);
            }
            $entries[] = $run + $entry;
        }
    }
    $languages = array_filter(array_keys($languages), 'strlen');
    if ($languages !== [] || $translationErrors > 0) {
        $entries[] = $run + [
            'type' => 'translation',
            'slug' => implode(',', $languages),
            'name' => 'Translations',
            'from' => '',
            'to' => '',
            'result' => $translationErrors > 0 ? 'failed' : 'updated',
        ];
    }
    if ($entries === []) {
        return;
    }
    $log = get_site_option('openstream_auto_update_log', []);
    $log = is_array($log) ? $log : [];
    $cutoff = gmdate('c', time() - 400 * DAY_IN_SECONDS);
    $log = array_values(array_filter($log, static function ($e) use ($cutoff): bool {
        return is_array($e) && (string) ($e['time'] ?? '') >= $cutoff;
    }));
    $log = array_merge($log, $entries);
    // Not autoloaded: the log is only read for reports.
    if (is_multisite()) {
        update_site_option('openstream_auto_update_log', $log);
    } elseif (!update_option('openstream_auto_update_log', $log, false)) {
        add_option('openstream_auto_update_log', $log, '', false);
    }
}
