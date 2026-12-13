<?php

// Per-site evidence is recorded by a WordPress administrator, never by a remote update request.
function td_backup_evidence($policy, $file, $installed, $target, $now) {
    if (!is_array($policy) || empty($policy['actor']) || empty($policy['attested']) || empty($policy['completed']) || empty($policy['approval']) || empty($policy['reference']) ||
        !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $policy['reference']) ||
        ($policy['site'] ?? '') !== untrailingslashit(home_url()) ||
        !in_array($file, $policy['plugins'] ?? [], true)) return null;
    $age = $now - ($policy['completed'] ?? 0);
    $manual = ($policy['mode'] ?? '') === 'manual';
    if ($age < 0 || $age > ($manual ? HOUR_IN_SECONDS : DAY_IN_SECONDS)) return null;
    if ($manual) {
        if (($policy['target'] ?? '') !== $target || count($policy['plugins']) !== 1) return null;
    } elseif (($policy['mode'] ?? '') !== 'wpe_nightly' ||
        !preg_match('/^[0-9]+(?:\.[0-9]+)+$/D', $installed) || !preg_match('/^[0-9]+(?:\.[0-9]+)+$/D', $target) ||
        explode('.', $installed)[0] !== explode('.', $target)[0]) return null;
    return ['checkpoint' => $policy['reference'], 'backup_source' => $policy['mode'],
        'backup_evidence' => 'operator_attested', 'backup_completed' => gmdate('c', $policy['completed']),
        'backup_attested' => gmdate('c', $policy['attested']), 'backup_operator' => (int) $policy['actor']];
}

add_action('admin_menu', static function () {
    add_options_page('Exact plugin updates', 'Exact plugin updates', 'manage_options', 'td-exact-policy', 'td_exact_policy_page');
});

function td_exact_policy_page() {
    if (!current_user_can('manage_options')) return;
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $plugins = get_plugins();
    $notice = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_admin_referer('td_exact_policy');
        $mode = sanitize_key(wp_unslash($_POST['mode'] ?? ''));
        $ids = array_values(array_intersect(array_keys($plugins), (array) wp_unslash($_POST['plugins'] ?? [])));
        $ref = (string) wp_unslash($_POST['reference'] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string) wp_unslash($_POST['completed'] ?? ''), new DateTimeZone('UTC'));
        $target = sanitize_text_field(wp_unslash($_POST['target'] ?? ''));
        if ($mode === 'disabled') {
            delete_option('td_exact_backup_policy');
            $notice = 'Exact updates disabled.';
        } elseif (!empty($_POST['attest']) && $ids && $date && $date->format('Y-m-d\TH:i') === $_POST['completed'] &&
            $date->getTimestamp() <= time() && time() - $date->getTimestamp() <= ($mode === 'manual' ? HOUR_IN_SECONDS : DAY_IN_SECONDS) &&
            preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $ref) &&
            ($mode === 'wpe_nightly' || ($mode === 'manual' && count($ids) === 1 && $target !== ''))) {
            update_option('td_exact_backup_policy', ['mode'=>$mode, 'site'=>untrailingslashit(home_url()), 'plugins'=>$ids,
                'target'=>$target, 'reference'=>$ref, 'completed'=>$date->getTimestamp(), 'attested'=>time(),
                'actor'=>get_current_user_id(), 'approval'=>wp_generate_uuid4()], false);
            $notice = 'Restore point attestation saved.';
        } else {
            $notice = 'Evidence was incomplete or stale. The previous policy remains in effect.';
        }
    }
    $policy = get_option('td_exact_backup_policy', []);
    ?>
    <div class="wrap"><h1>Exact plugin updates</h1><p><?php echo esc_html($notice); ?></p>
    <p>Current evidence: <?php echo esc_html(empty($policy) ? 'Disabled' : $policy['mode'].' · '.$policy['reference'].' · '.gmdate('Y-m-d H:i', $policy['completed']).' UTC'); ?></p>
    <?php if ($policy) { ?><p>Approved plugins: <?php echo esc_html(implode(', ', $policy['plugins'])); ?>.
    <?php if ($policy['mode'] === 'manual') echo esc_html('Target: '.$policy['target'].'.'); ?>
    Attested by WordPress user <?php echo (int) $policy['actor']; ?> at <?php echo esc_html(gmdate('Y-m-d H:i', $policy['attested'])); ?> UTC.</p><?php } ?>
    <form method="post"><?php wp_nonce_field('td_exact_policy'); ?>
    <p><label>Restore point policy <select name="mode"><option value="disabled">Disable exact updates</option><option value="wpe_nightly">WP Engine nightly · routine updates only · 24 hours</option><option value="manual">Fresh manual checkpoint · one exact target · 1 hour</option></select></label></p>
    <p><label>Approved plugins <select name="plugins[]" multiple><?php foreach ($plugins as $id=>$plugin) {
        echo '<option value="'.esc_attr($id).'">'.esc_html($plugin['Name'].' ('.$id.')').'</option>';
    } ?></select></label></p>
    <p><label>Manual target version <input name="target"></label></p>
    <p><label>Restore point reference <input name="reference" maxlength="100"></label></p>
    <p><label>Backup completed (UTC) <input type="datetime-local" name="completed"></label></p>
    <p><label><input type="checkbox" name="attest"> I checked this site's restorable files and database checkpoint. For nightly coverage, I confirmed WP Engine is the host and the selected plugins are routine for this site.</label></p>
    <?php submit_button('Save policy'); ?></form></div><?php
}

function td_probe_proof($kind, $nonce) {
    return hash_hmac('sha256', $kind.'|'.$nonce, wp_salt('auth'));
}

add_action('rest_api_init', static function () {
    register_rest_route('10d-support/v1', '/runtime', ['methods'=>'GET','permission_callback'=>'__return_true',
        'callback'=>static function ($request) {
            $nonce = $request->get_param('td_probe');
            if (!is_string($nonce) || !preg_match('/^[a-f0-9]{32}$/D', $nonce)) return new WP_REST_Response(null, 400);
            $response = new WP_REST_Response(['proof'=>td_probe_proof('runtime', $nonce)]);
            $response->header('Cache-Control','private, no-store');
            return $response;
        }]);
});

add_action('wp_footer', static function () {
    $nonce = $_GET['td_probe'] ?? '';
    if (is_front_page() && is_string($nonce) && preg_match('/^[a-f0-9]{32}$/D', $nonce))
        echo '<!-- td-health:'.esc_html(td_probe_proof('page', $nonce)).' -->';
});

function td_builtin_health() {
    $base = home_url('/');
    $parts = wp_parse_url($base);
    if (!in_array($parts['scheme'] ?? '', ['http','https'], true) || empty($parts['host']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return 'invalid_site_origin';
    foreach (['runtime','page'] as $kind) {
        $nonce = bin2hex(random_bytes(16));
        $args = ['td_probe'=>$nonce];
        if ($kind === 'runtime') $args['rest_route'] = '/10d-support/v1/runtime';
        $response = wp_remote_get(add_query_arg($args, $base), ['timeout'=>5,'redirection'=>0,
            'limit_response_size'=>1048576,'headers'=>['Cache-Control'=>'no-cache, no-store']]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return $kind.'_unavailable';
        $body = wp_remote_retrieve_body($response);
        $proof = td_probe_proof($kind, $nonce);
        if ($kind === 'runtime') {
            $data = json_decode($body, true);
            if (($data['proof'] ?? null) !== $proof) return 'runtime_proof_missing';
        } elseif (stripos($body, '</html>') === false || strpos($body, '<!-- td-health:'.$proof.' -->') === false)
            return 'page_render_unverified';
    }
    return true;
}
