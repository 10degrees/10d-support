<?php
/*
* REST API Endpoint for Update Status
*/

require_once __DIR__ . '/ExactPlugin.php';
require_once __DIR__ . '/ExactSafeguards.php';

// Hook to register REST API routes
add_action('rest_api_init', 'td_register_updates_endpoint');

// Background update hooks
add_action('td_support_run_plugin_updates', 'td_run_queued_plugin_updates', 10, 1);
add_action('td_support_run_core_update', 'td_run_queued_core_update', 10, 1);

function td_register_updates_endpoint()
{
    register_rest_route('10d-support/v1', '/updates/plugins/exact/(?P<run>[a-f0-9-]{36})', [
        'methods' => 'GET', 'permission_callback' => 'td_verify_exact_key',
        'callback' => function ($request) {
            $record = get_option('td_exact_run_' . $request['run']);
            return new WP_REST_Response($record ?: ['state' => 'unknown'], $record ? 200 : 404);
        },
    ]);
    register_rest_route('10d-support/v1', '/updates/plugins/exact', [
        'methods' => 'POST', 'callback' => 'td_exact_plugin', 'permission_callback' => 'td_verify_exact_key',
    ]);

    register_rest_route('10d-support/v1', '/updates', array(
        'methods' => 'GET',
        'callback' => 'td_get_updates_status',
        'permission_callback' => 'td_verify_api_key',
    ));

    register_rest_route('10d-support/v1', '/updates/plugins/queue', array(
        'methods' => 'POST',
        'callback' => 'td_queue_plugin_updates',
        'permission_callback' => 'td_verify_api_key',
    ));

    register_rest_route('10d-support/v1', '/updates/core/queue', array(
        'methods' => 'POST',
        'callback' => 'td_queue_core_update',
        'permission_callback' => 'td_verify_api_key',
    ));
}

/**
 * Verify API key from request
 */
function td_verify_api_key($request)
{
    $stored_api_key = get_option('td_rest_api_key', 'hd89723uihqdaisdg7wqe');
    
    // If no API key is configured, deny access
    if (empty($stored_api_key)) {
        return new WP_Error('no_api_key_configured', 'API key not configured', array('status' => 401));
    }
    
    // Check for API key in header first
    $provided_key = $request->get_header('X-API-Key');
    
    // If not in header, check query parameter
    if (empty($provided_key)) {
        $provided_key = $request->get_param('api_key');
    }
    
    // Verify the API key
    if ($provided_key !== $stored_api_key) {
        return new WP_Error('invalid_api_key', 'Invalid API key', array('status' => 403));
    }
    
    return true;
}

/**
 * Get update status for core, plugins, and themes
 */
function td_get_updates_status($request)
{
    // Load WordPress update functions
    require_once(ABSPATH . 'wp-admin/includes/update.php');
    require_once(ABSPATH . 'wp-admin/includes/plugin.php');
    
    // Force check for updates
    wp_update_plugins();
    wp_update_themes();
    wp_version_check();
    
    // Check core updates
    $core_updates = get_core_updates();
    $core_update_available = false;
    
    if (!empty($core_updates) && isset($core_updates[0])) {
        $latest_core = $core_updates[0];
        if ($latest_core->response === 'upgrade') {
            $core_update_available = true;
        }
    }
    
    // Check plugin updates
    $plugin_updates = get_plugin_updates();
    $plugin_update_count = count($plugin_updates);
    $plugin_update_available = $plugin_update_count > 0;
    
    // Check theme updates
    $theme_updates = get_theme_updates();
    $theme_update_count = count($theme_updates);
    $theme_update_available = $theme_update_count > 0;
    
    // Get current WordPress version
    global $wp_version;
    
    $challenge = $request->get_param('td_check');
    $response = new WP_REST_Response(array(
        'success' => true,
        'data' => array(
            'inventory' => td_inventory_items(),
            'td_check' => is_string($challenge) && wp_is_uuid($challenge, 4) ? $challenge : null,
            'core' => array(
                'current_version' => $wp_version,
                'update_available' => $core_update_available,
            ),
            'plugins' => array(
                'update_available' => $plugin_update_available,
                'count' => $plugin_update_count,
            ),
            'themes' => array(
                'update_available' => $theme_update_available,
                'count' => $theme_update_count,
            ),
        ),
        'timestamp' => current_time('mysql'),
    ), 200);
    $response->header('Cache-Control', 'private, no-store, max-age=0');
    return $response;
}

/**
 * Queue all pending plugin updates to run in the background.
 */
function td_queue_plugin_updates($request)
{
    $lock_key = 'td_support_plugin_updates_lock';
    $existing_lock = get_transient($lock_key);

    if (!empty($existing_lock)) {
        return new WP_REST_Response(array(
            'success' => false,
            'summary' => 'A plugin update run is already queued or in progress.',
            'job_id' => isset($existing_lock['job_id']) ? $existing_lock['job_id'] : null,
        ), 409);
    }

    $preflight = td_preflight_update_checks();
    if (is_wp_error($preflight)) {
        return new WP_REST_Response(array(
            'success' => false,
            'summary' => $preflight->get_error_message(),
        ), 400);
    }

    $job_id = wp_generate_uuid4();
    $payload = array(
        'job_id' => $job_id,
        'requested_at' => current_time('mysql'),
        'webhook_url' => esc_url_raw((string) $request->get_param('webhook_url')),
        'webhook_token' => sanitize_text_field((string) $request->get_param('webhook_token')),
    );

    set_transient($lock_key, array('job_id' => $job_id), 15 * MINUTE_IN_SECONDS);
    $scheduled = wp_schedule_single_event(time() + 10, 'td_support_run_plugin_updates', array($payload));

    if ($scheduled === false || is_wp_error($scheduled)) {
        delete_transient($lock_key);
        return new WP_REST_Response(array(
            'success' => false,
            'summary' => 'Unable to queue plugin updates at this time.',
        ), 500);
    }

    return new WP_REST_Response(array(
        'success' => true,
        'summary' => 'Plugin updates queued.',
        'job_id' => $job_id,
    ), 202);
}

/**
 * Queue a WordPress core update to run in the background.
 */
function td_queue_core_update($request)
{
    $lock_key = 'td_support_core_update_lock';
    $existing_lock = get_transient($lock_key);

    if (!empty($existing_lock)) {
        return new WP_REST_Response(array(
            'success' => false,
            'summary' => 'A core update run is already queued or in progress.',
            'job_id' => isset($existing_lock['job_id']) ? $existing_lock['job_id'] : null,
        ), 409);
    }

    $preflight = td_preflight_update_checks();
    if (is_wp_error($preflight)) {
        return new WP_REST_Response(array(
            'success' => false,
            'summary' => $preflight->get_error_message(),
        ), 400);
    }

    $job_id = wp_generate_uuid4();
    $allow_major = rest_sanitize_boolean($request->get_param('allow_major'));

    $payload = array(
        'job_id' => $job_id,
        'requested_at' => current_time('mysql'),
        'allow_major' => $allow_major,
        'webhook_url' => esc_url_raw((string) $request->get_param('webhook_url')),
        'webhook_token' => sanitize_text_field((string) $request->get_param('webhook_token')),
    );

    set_transient($lock_key, array('job_id' => $job_id), 15 * MINUTE_IN_SECONDS);
    $scheduled = wp_schedule_single_event(time() + 10, 'td_support_run_core_update', array($payload));

    if ($scheduled === false || is_wp_error($scheduled)) {
        delete_transient($lock_key);
        return new WP_REST_Response(array(
            'success' => false,
            'summary' => 'Unable to queue core updates at this time.',
        ), 500);
    }

    return new WP_REST_Response(array(
        'success' => true,
        'summary' => 'Core update queued.',
        'job_id' => $job_id,
        'allow_major' => $allow_major,
    ), 202);
}

/**
 * Worker: run pending plugin updates and continue after failures.
 */
function td_run_queued_plugin_updates($payload = array())
{
    if (!add_option('td_update_execution_lock', 'locked', '', false)) {
        td_send_update_webhook($payload, ['job_id' => $payload['job_id'] ?? null, 'type' => 'plugins', 'success' => false, 'updated' => 0, 'failed' => 0, 'summary' => 'Another update is in progress.']);
        return;
    }
    try {
        td_run_queued_plugin_updates_locked($payload);
    } finally {
        delete_option('td_update_execution_lock');
    }
}

function td_run_queued_plugin_updates_locked($payload)
{
    $lock_key = 'td_support_plugin_updates_lock';

    $result = array(
        'job_id' => isset($payload['job_id']) ? $payload['job_id'] : null,
        'type' => 'plugins',
        'success' => true,
        'updated' => 0,
        'failed' => 0,
        'summary' => 'Plugin updates completed.',
        'failures' => array(),
    );

    $preflight = td_preflight_update_checks();
    if (is_wp_error($preflight)) {
        $result['success'] = false;
        $result['summary'] = $preflight->get_error_message();
        td_send_update_webhook($payload, $result);
        delete_transient($lock_key);
        return;
    }

    require_once(ABSPATH . 'wp-admin/includes/update.php');
    require_once(ABSPATH . 'wp-admin/includes/plugin.php');
    require_once(ABSPATH . 'wp-admin/includes/class-wp-upgrader.php');

    wp_update_plugins();

    $plugin_transient = get_site_transient('update_plugins');
    $pending_plugins = array_keys(isset($plugin_transient->response) ? (array) $plugin_transient->response : array());
    $installed_plugins = get_plugins();

    if (empty($pending_plugins)) {
        $result['summary'] = 'No pending plugin updates found.';
        td_send_update_webhook($payload, $result);
        delete_transient($lock_key);
        return;
    }

    $held = 0;
    foreach ($pending_plugins as $plugin_file) {
        if (get_option(td_licence_key($plugin_file))) {
            $held++;
            continue;
        }
        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        $upgrade_result = $upgrader->upgrade($plugin_file);

        if ($upgrade_result !== true || $skin->get_errors()->has_errors()) {
            $result['failed']++;

            $plugin_name = isset($installed_plugins[$plugin_file]['Name'])
                ? $installed_plugins[$plugin_file]['Name']
                : null;

            $failure = array(
                'plugin' => (string) $plugin_file,
                'name' => $plugin_name,
                'code' => 'plugin_update_failed',
                'message' => 'Plugin update failed.',
            );

            $failure = array_merge($failure, td_upgrade_error($upgrade_result, $skin, $upgrader));

            if (in_array($failure['code'], ['license_expired', 'licence_expired'], true)) {
                update_option(td_licence_key($plugin_file), true, false);
            }
            $result['failures'][] = $failure;
            continue;
        }

        $result['updated']++;
    }

    if ($result['failed'] > 0) {
        $result['success'] = false;
        $result['summary'] = 'Plugin updates completed with some failures.';
    }

    if ($held) $result['summary'] .= ' Skipped plugins with existing licence holds: ' . $held . '.';
    td_send_update_webhook($payload, $result);
    delete_transient($lock_key);
}

/**
 * Worker: run a pending core update.
 */
function td_run_queued_core_update($payload = array())
{
    if (!add_option('td_update_execution_lock', 'locked', '', false)) {
        td_send_update_webhook($payload, ['job_id' => $payload['job_id'] ?? null, 'type' => 'core', 'success' => false, 'updated' => 0, 'failed' => 0, 'summary' => 'Another update is in progress.']);
        return;
    }
    try {
        td_run_queued_core_update_locked($payload);
    } finally {
        delete_option('td_update_execution_lock');
    }
}

function td_run_queued_core_update_locked($payload)
{
    $lock_key = 'td_support_core_update_lock';

    $result = array(
        'job_id' => isset($payload['job_id']) ? $payload['job_id'] : null,
        'type' => 'core',
        'success' => true,
        'updated' => 0,
        'failed' => 0,
        'summary' => 'Core update completed.',
        'failures' => array(),
    );

    $preflight = td_preflight_update_checks();
    if (is_wp_error($preflight)) {
        $result['success'] = false;
        $result['summary'] = $preflight->get_error_message();
        td_send_update_webhook($payload, $result);
        delete_transient($lock_key);
        return;
    }

    require_once(ABSPATH . 'wp-admin/includes/update.php');
    require_once(ABSPATH . 'wp-admin/includes/class-wp-upgrader.php');

    wp_version_check();
    $core_updates = get_core_updates(array('dismissed' => false));

    if (empty($core_updates) || empty($core_updates[0]) || $core_updates[0]->response !== 'upgrade') {
        $result['summary'] = 'No pending core update found.';
        td_send_update_webhook($payload, $result);
        delete_transient($lock_key);
        return;
    }

    $offer = $core_updates[0];
    $allow_major = !empty($payload['allow_major']);

    if (!$allow_major && td_is_major_update(get_bloginfo('version'), $offer->current)) {
        $result['success'] = false;
        $result['failed'] = 1;
        $result['summary'] = 'Major core update available but not permitted for this job.';
        $result['failures'][] = array(
            'plugin' => 'core',
            'name' => 'WordPress Core',
            'code' => 'major_update_not_allowed',
            'message' => 'Major core update available but not permitted for this job.',
        );
        td_send_update_webhook($payload, $result);
        delete_transient($lock_key);
        return;
    }

    $skin = new Automatic_Upgrader_Skin();
    $upgrader = new Core_Upgrader($skin);
    $upgrade_result = $upgrader->upgrade($offer);

    if (is_wp_error($upgrade_result) || $upgrade_result === false) {
        $result['success'] = false;
        $result['failed'] = 1;
        $result['summary'] = is_wp_error($upgrade_result)
            ? $upgrade_result->get_error_message()
            : 'Core update failed.';

        $failure = array(
            'plugin' => 'core',
            'name' => 'WordPress Core',
            'code' => 'core_update_failed',
            'message' => 'Core update failed.',
        );

        if (is_wp_error($upgrade_result)) {
            $failure['code'] = (string) $upgrade_result->get_error_code();
            $failure['message'] = (string) $upgrade_result->get_error_message();
        }

        $result['failures'][] = $failure;
    } else {
        $result['updated'] = 1;
    }

    td_send_update_webhook($payload, $result);
    delete_transient($lock_key);
}

/**
 * Shared update safety checks.
 */
function td_preflight_update_checks()
{
    if (file_exists(ABSPATH . '.maintenance')) {
        return new WP_Error('maintenance_mode', 'Updates are blocked because WordPress is in maintenance mode.');
    }

    require_once(ABSPATH . 'wp-admin/includes/file.php');

    $fs_method = get_filesystem_method();
    if ($fs_method !== 'direct') {
        return new WP_Error('filesystem_credentials_required', 'Updates are blocked because filesystem credentials are required.');
    }

    if (!WP_Filesystem()) {
        return new WP_Error('filesystem_unavailable', 'Updates are blocked because the WordPress filesystem API could not initialize.');
    }

    return true;
}

/**
 * Returns true when a core update changes the major/minor series.
 */
function td_is_major_update($current_version, $target_version)
{
    $current_parts = explode('.', (string) $current_version);
    $target_parts = explode('.', (string) $target_version);

    $current_major_minor = implode('.', array_slice($current_parts, 0, 2));
    $target_major_minor = implode('.', array_slice($target_parts, 0, 2));

    return version_compare($target_major_minor, $current_major_minor, '>');
}

/**
 * Sends async completion payload to external webhook.
 */
function td_send_update_webhook($payload, $result)
{
    if (empty($payload['webhook_url'])) {
        return;
    }

    $headers = array(
        'Content-Type' => 'application/json',
    );

    if (!empty($payload['webhook_token'])) {
        $headers['X-Webhook-Token'] = $payload['webhook_token'];
    }

    $body = array(
        'success' => (bool) $result['success'],
        'job_id' => $result['job_id'],
        'type' => $result['type'],
        'updated' => (int) $result['updated'],
        'failed' => (int) $result['failed'],
        'summary' => (string) $result['summary'],
        'site_url' => home_url(),
        'timestamp' => current_time('mysql'),
    );

    if (!empty($result['failures']) && is_array($result['failures'])) {
        $body['failures'] = array_values($result['failures']);
    }

    wp_remote_post($payload['webhook_url'], array(
        'timeout' => 20,
        'headers' => $headers,
        'body' => wp_json_encode($body),
    ));
}

function td_verify_exact_key($request) {
    $stored = get_option('td_rest_api_key', '');
    return is_string($stored) && $stored !== '' && hash_equals($stored, (string) $request->get_header('X-API-Key'));
}
