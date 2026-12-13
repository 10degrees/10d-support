<?php

function td_inventory_items() {
    $plugins = $themes = [];
    $offers = td_recent_offers('update_plugins');
    foreach (get_plugins() as $id => $plugin) {
        $offer = $offers->response[$id] ?? null;
        $plugins[] = ['licence_blocked' => (bool) get_option(td_licence_key($id))] + td_inventory_row($id, $plugin['Name'], $plugin['Version'], is_plugin_active($id), $offer->new_version ?? null, isset($offers->no_update[$id]));
    }
    $offers = td_recent_offers('update_themes');
    foreach (wp_get_themes() as $id => $theme) {
        $offer = (array) ($offers->response[$id] ?? []);
        $themes[] = td_inventory_row((string) $id, $theme->get('Name'), $theme->get('Version'), get_stylesheet() === $id, $offer['new_version'] ?? null, isset($offers->no_update[$id]));
    }
    return ['site' => untrailingslashit(home_url()), 'plugins' => $plugins, 'themes' => $themes,
        'exact_supported' => !is_multisite() && wp_is_file_mod_allowed('plugin') && (get_option('td_exact_backup_policy') || (has_filter('td_exact_checkpoint') && has_filter('td_exact_health')))];
}

function td_licence_key($file) {
    return 'td_licence_hold_' . hash('sha256', $file);
}

function td_recent_offers($key) {
    $offers = get_site_transient($key);
    return !empty($offers->last_checked) && $offers->last_checked >= time() - DAY_IN_SECONDS ? $offers : null;
}

function td_inventory_row($id, $name, $version, $active, $available, $known) {
    return ['id' => $id, 'name' => wp_strip_all_tags($name), 'installed' => $version,
        'active' => (bool) $active, 'available' => $available,
        'state' => $available ? 'available' : ($known ? 'current' : 'unknown')];
}

// Only allow diagnostic codes and locally defined explanations across the site boundary.
function td_upgrade_error($result, $skin, $upgrader = null) {
    $errors = is_wp_error($result) ? $result : $skin->get_errors();
    foreach (['copy_failed_pclzip' => 'PclZip', 'copy_failed_ziparchive' => 'ZipArchive'] as $code => $engine) {
        if (!in_array($code, $errors->get_error_codes(), true)) continue;
        $entry = $errors->get_error_data($code);
        $role = 'package file';
        if (is_string($entry)) {
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            $roles = ['php'=>'PHP file', 'js'=>'JavaScript file', 'css'=>'stylesheet',
                'json'=>'JSON file', 'mo'=>'translation file', 'po'=>'translation file'];
            $role = $roles[$ext] ?? $role;
        }
        return ['code'=>$code, 'message'=>sprintf(
            'Unpacking with %s: WordPress could not write a %s in its upgrade working directory. Installation had not started.',
            $engine, $role
        )];
    }
    $known = ['download_failed' => 'Package download failed.', 'no_package' => 'No package was offered.',
        'incompatible_archive' => 'The archive could not be unpacked.', 'mkdir_failed' => 'Directory creation failed.',
        'copy_failed' => 'Copying files failed.', 'fs_unavailable' => 'Filesystem unavailable.',
        'license_expired' => 'Vendor reported an expired licence.', 'licence_expired' => 'Vendor reported an expired licence.'];
    // Static messages from the installed core upgrader can be returned verbatim.
    // Dynamic arguments can contain package URLs, credentials or server paths.
    $static_messages = array_filter((array) ($upgrader->strings ?? []), static function ($message) {
        return is_string($message) && strlen($message) <= 200 && !preg_match('~[%<>/:=]~', $message);
    });
    foreach ($errors->get_error_codes() as $code) {
        $message = $errors->get_error_message($code);
        if (is_string($code) && preg_match('/^[a-z][a-z_]{1,48}$/D', $code) && in_array($message, $static_messages, true))
            return ['code' => $code, 'message' => $message];
    }
    foreach ((array) $errors->get_error_codes() as $code) {
        if (isset($known[$code])) return ['code' => $code, 'message' => $known[$code]];
    }
    $code = $errors->get_error_code();
    return ['code' => is_string($code) && preg_match('/^[a-z][a-z_]{1,48}$/D', $code) ? $code : 'plugin_update_failed',
        'message' => 'Updater could not complete this item. Review site diagnostics.'];
}

function td_exact_plugin($request) {
    $p = $request->get_json_params();
    $id = $p['run'] ?? '';
    if (!is_string($id) || !wp_is_uuid($id, 4) || ($p['site'] ?? '') !== untrailingslashit(home_url()))
        return new WP_REST_Response(['state' => 'rejected'], 400);
    $key = 'td_exact_run_' . $id;
    $fingerprint = hash('sha256', wp_json_encode([$p['site'], $p['plugin'] ?? null, $p['installed'] ?? null, $p['available'] ?? null, $p['active'] ?? null, $p['reassess'] ?? false]));
    $record = ['run' => $id, 'fingerprint' => $fingerprint, 'state' => 'unknown'];
    // A constant unique claim makes concurrent duplicate inserts identical, including
    // on WordPress versions implementing add_option with an upsert.
    if (!add_option($key . '_claim', 'claimed', '', false)) {
        $prior = get_option($key);
        if (!$prior) return new WP_REST_Response(['run' => $id, 'state' => 'unknown'], 200);
        return new WP_REST_Response(($prior['fingerprint'] ?? '') === $fingerprint ? $prior : ['state' => 'rejected'], 200);
    }
    update_option($key, $record, false);
    if (!add_option('td_update_execution_lock', 'locked', '', false)) {
        $record['state'] = 'busy';
    } else {
        try {
            $outcome = td_apply_exact_plugin($p);
            $record = array_merge(get_option($key), $outcome);
        } catch (Throwable $e) {
            $record = get_option($key);
            $record['state'] = 'unknown';
        }
        update_option($key, $record);
        delete_option('td_update_execution_lock');
        return new WP_REST_Response($record, 200);
    }
    update_option($key, $record);
    return new WP_REST_Response($record, 200);
}

function td_apply_exact_plugin($p) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/update.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    if (is_multisite() || get_transient('td_support_plugin_updates_lock') || get_transient('td_support_core_update_lock'))
        return ['state' => 'busy'];
    if (!wp_is_file_mod_allowed('plugin') || is_wp_error(td_preflight_update_checks()))
        return ['state' => 'safeguard_unavailable', 'code' => 'filesystem_preflight'];
    $policy = get_option('td_exact_backup_policy');
    $evidence = [];
    if ($policy) {
        $evidence = td_backup_evidence($policy, $p['plugin'] ?? '', $p['installed'] ?? '', $p['available'] ?? '', time());
        if (!$evidence) return ['state'=>'safeguard_unavailable', 'code'=>'restore_point_not_approved'];
        $checkpoint = $evidence['checkpoint'];
    } else {
        if (!has_filter('td_exact_checkpoint') || !has_filter('td_exact_health')) return ['state'=>'safeguard_unavailable','code'=>'no_restore_policy'];
        $checkpoint = apply_filters('td_exact_checkpoint', null, $p['run']);
        if (!is_string($checkpoint) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $checkpoint)) return ['state'=>'safeguard_unavailable','code'=>'checkpoint_unavailable'];
    }
    $health = td_builtin_health();
    if ($health === true && !$policy) $health = apply_filters('td_exact_health', false, $p['run']);
    if ($health !== true) return $evidence + ['state'=>'safeguard_unavailable','code'=>is_string($health) ? $health : 'baseline_unhealthy'];
    wp_clean_plugins_cache(true);
    wp_update_plugins();
    $file = $p['plugin'] ?? '';
    $installed = get_plugins()[$file]['Version'] ?? null;
    $offer = td_recent_offers('update_plugins')->response[$file] ?? null;
    if (!$installed || !$offer || $installed !== ($p['installed'] ?? null)
        || $offer->new_version !== ($p['available'] ?? null) || !version_compare($offer->new_version, $installed, '>')
        || is_plugin_active($file) !== ($p['active'] ?? null))
        return ['state' => 'selection_changed'];
    if (get_option(td_licence_key($file)) && ($p['reassess'] ?? false) !== true)
        return ['state' => 'licence_blocked', 'code' => 'license_expired', 'message' => 'Previously confirmed licence blocker.'];
    if (empty($offer->package)) return ['state' => 'review', 'code' => 'no_package', 'message' => 'The vendor offered a version without an installable package.'];
    if ($policy) {
        if (get_option('td_exact_backup_policy') !== $policy || !td_backup_evidence($policy, $file, $installed, $offer->new_version, time()))
            return ['state'=>'safeguard_unavailable','code'=>'restore_point_changed'];
        if ($policy['mode'] === 'manual' && !add_option('td_checkpoint_used_'.$policy['approval'], 'used', '', false))
            return ['state'=>'safeguard_unavailable','code'=>'manual_approval_used'];
    }
    // Keep restore evidence available to a read-only reconciliation even on a fatal error.
    $key = 'td_exact_run_' . $p['run'];
    update_option($key, get_option($key) + $evidence + ['checkpoint'=>$checkpoint, 'baseline_healthy'=>true]);
    $skin = new WP_Ajax_Upgrader_Skin();
    $upgrader = new Plugin_Upgrader($skin);
    // Core's dashboard AJAX updater uses this API with exactly one basename.
    // Unlike upgrade(), it preserves active plugins without a reactivation redirect.
    $results = $upgrader->bulk_upgrade([$file]);
    $result = is_array($results) ? ($results[$file] ?? false) : false;
    wp_clean_plugins_cache(false);
    $version = get_plugins()[$file]['Version'] ?? null;
    $active = is_plugin_active($file);
    $details = $evidence + ['checkpoint' => $checkpoint, 'observed' => $version, 'active' => $active];
    if ((!is_array($result) && $result !== true) || $skin->get_errors()->has_errors()) {
        $error = td_upgrade_error($result, $skin, $upgrader);
        if (in_array($error['code'], ['license_expired','licence_expired'], true)) update_option(td_licence_key($file), true, false);
        return $details + $error + ['state' => $version === $installed && $active === $p['active'] && in_array($error['code'], ['license_expired','licence_expired'], true) ? 'licence_blocked' : 'review'];
    }
    $health = td_builtin_health();
    if ($health === true && !$policy) $health = apply_filters('td_exact_health', false, $p['run']);
    $healthy = $health === true;
    if ($version !== $p['available']) $details['code'] = 'installed_version_mismatch';
    if ($active !== $p['active']) $details['code'] = 'activation_changed';
    if (!$healthy) $details['code'] = is_string($health) ? $health : 'post_update_unhealthy';
    if ($version === $p['available'] && $healthy && $active === $p['active']) delete_option(td_licence_key($file));
    return $details + ['healthy' => $healthy, 'state' => $version === $p['available'] && $active === $p['active'] && $healthy ? 'verified' : 'review'];
}
