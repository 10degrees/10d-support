<?php
/*
* REST API Endpoint for Update Status
*/

// Hook to register REST API routes
add_action('rest_api_init', 'td_register_updates_endpoint');

function td_register_updates_endpoint()
{
    register_rest_route('10d-support/v1', '/updates', array(
        'methods' => 'GET',
        'callback' => 'td_get_updates_status',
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
    
    return new WP_REST_Response(array(
        'success' => true,
        'data' => array(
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
}
