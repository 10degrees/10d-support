<?php
if (PHP_SAPI !== 'cli') exit;
// Standalone synthetic endpoint test. No WordPress installation or network access.
define('ABSPATH', sys_get_temp_dir() . '/td-exact-' . bin2hex(random_bytes(8)) . '/');
define('DAY_IN_SECONDS', 86400);
$inc = ABSPATH . 'wp-admin/includes/';
mkdir($inc, 0700, true);
foreach (['plugin.php','update.php','class-wp-upgrader.php'] as $name) touch($inc.$name);
register_shutdown_function(function () use ($inc) {
    foreach (glob($inc.'*') as $file) unlink($file);
    rmdir($inc); rmdir(dirname(rtrim($inc,'/'))); rmdir(ABSPATH);
});
require __DIR__.'/../lib/ExactPlugin.php';
$options = [];
$version = '1';
$calls = 0;
$mode = 'ok';
class WP_REST_Response { public function __construct(public $data, public $status) {} }
class WP_Ajax_Upgrader_Skin {
    public function get_errors() { return new class {
        function get_error_codes() { return $GLOBALS['mode'] === 'licence' ? ['license_expired'] : []; }
        function get_error_message($code) { return 'fixture detail'; }
        function has_errors() { return (bool) $this->get_error_codes(); }
        function get_error_code() { return $this->get_error_codes()[0] ?? ''; }
    }; }
}
class Plugin_Upgrader {
    function __construct($skin) {}
    function bulk_upgrade($files) {
        expect($files, ['demo/demo.php']);
        return [$files[0] => $this->upgrade($files[0])];
    }
    private function upgrade($file) {
        $GLOBALS['calls']++;
        if ($GLOBALS['mode'] === 'licence') return false;
        $GLOBALS['version'] = '2';
        return true;
    }
}
function home_url() { return 'https://fixture.invalid'; }
function untrailingslashit($v) { return rtrim($v,'/'); }
function wp_is_uuid($v,$n) { return strlen($v) === 36; }
function wp_json_encode($v) { return json_encode($v); }
function add_option($key,$value) {
    if (array_key_exists($key,$GLOBALS['options'])) return false;
    $GLOBALS['options'][$key] = $value; return true;
}
function get_option($key, $default = null) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key,$v) { $GLOBALS['options'][$key]=$v; }
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function get_transient($key) { return false; }
function td_builtin_health() { return true; }
function wp_is_file_mod_allowed($context) { return true; }
function is_multisite() { return false; }
function td_preflight_update_checks() { return true; }
function is_wp_error($value) { return false; }
function has_filter($key) { return $GLOBALS['mode'] !== 'disabled'; }
function apply_filters($key,$v,$run) { return $key === 'td_exact_checkpoint' ? 'fixture-backup' : $GLOBALS['mode'] !== 'unhealthy' || $GLOBALS['version'] === '1'; }
function wp_clean_plugins_cache($v) {}
function wp_update_plugins() {}
function get_plugins() { return ['demo/demo.php'=>['Version'=>$GLOBALS['version']]]; }
function get_site_transient($key) { return (object)['last_checked'=>time(),'response'=>['demo/demo.php'=>(object)['new_version'=>'2','package'=>'fixture']]]; }
function is_plugin_active($file) { return false; }
function request_fixture($id,$changes=[]) {
    $payload = $changes + ['run'=>sprintf('00000000-0000-4000-8000-%012d',$id),'site'=>home_url(),'plugin'=>'demo/demo.php','installed'=>'1','available'=>'2','active'=>false];
    return td_exact_plugin(new class($payload) {
        function __construct(private $payload) {}
        function get_json_params() { return $this->payload; }
    })->data;
}
function expect($actual,$expected) { if ($actual !== $expected) throw new RuntimeException(json_encode([$actual,$expected])); }
expect(request_fixture(1,['plugin'=>'other'])['state'],'selection_changed');
expect(request_fixture(2,['available'=>'3'])['state'],'selection_changed');
expect(request_fixture(3,['site'=>'https://other.invalid'])['state'],'rejected');
$mode='disabled'; expect(request_fixture(4)['state'],'safeguard_unavailable');
$options['td_update_execution_lock']='other';
expect(request_fixture(5)['state'],'busy'); unset($options['td_update_execution_lock']);
expect($calls,0);
$mode='licence'; expect(request_fixture(6)['code'],'license_expired');
$mode='ok'; expect(request_fixture(9)['state'],'licence_blocked'); expect(request_fixture(7,['reassess'=>true])['state'],'verified'); expect(request_fixture(7,['reassess'=>true])['state'],'verified');
expect(request_fixture(7,['available'=>'3'])['state'],'rejected'); expect($calls,2);
$version='1'; $mode='unhealthy'; expect(request_fixture(8)['state'],'review');
echo "Exact plugin synthetic endpoint checks passed.\n";
