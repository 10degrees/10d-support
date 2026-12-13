<?php
if (PHP_SAPI !== 'cli') exit;
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
function add_action(...$args) {}
function home_url($path = '') { return 'https://fixture.invalid'.$path; }
function untrailingslashit($v) { return rtrim($v, '/'); }
function wp_parse_url($v) { return parse_url($v); }
function wp_salt($kind) { return 'synthetic'; }
function add_query_arg($args, $base) { return $base.'?'.http_build_query($args); }
function is_wp_error($r) { return false; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_remote_retrieve_response_code($r) { return $r['status']; }
function wp_remote_get($url, $args) {
    check(parse_url($url, PHP_URL_HOST), 'fixture.invalid');
    check($args['redirection'], 0); check($args['timeout'], 5);
    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    $nonce = $GLOBALS['case'] === 'cached' ? str_repeat('a',32) : $q['td_probe'];
    $body = isset($q['rest_route']) ? json_encode(['proof'=>td_probe_proof('runtime',$nonce)]) :
        ($GLOBALS['case'] === 'broken_page' ? 'Error' : '<!-- td-health:'.td_probe_proof('page',$nonce).' --></html>');
    return ['status'=>$GLOBALS['case']==='redirect' ? 302 : 200,'body'=>$body];
}
function check($actual,$expected) { if ($actual !== $expected) throw new RuntimeException(json_encode([$actual,$expected])); }
require __DIR__.'/../lib/ExactSafeguards.php';
$now=time();
$p=['site'=>home_url(),'plugins'=>['fixture/main.php'],'actor'=>1,'reference'=>'backup-id','completed'=>$now-600,
    'mode'=>'wpe_nightly','attested'=>$now,'approval'=>'fixture-approval'];
$test=static fn($policy,$target='1.1')=>td_backup_evidence($policy,'fixture/main.php','1.0',$target,$now);
check($test($p)['backup_evidence'],'operator_attested');
check($test(null),null); check($test(['site'=>'https://other.invalid']+$p),null);
check($test(['completed'=>$now-86401]+$p),null); check($test(['completed'=>$now+1]+$p),null);
check($test(['plugins'=>['other/other.php']]+$p),null); check($test($p,'2.0'),null);
$m=['mode'=>'manual','target'=>'2.0']+$p;
check($test($m,'2.0')['backup_source'],'manual');
check($test($m,'2.1'),null); check($test(['completed'=>$now-3601]+$m,'2.0'),null);
foreach (['ok'=>true,'redirect'=>'runtime_unavailable','cached'=>'runtime_proof_missing','broken_page'=>'page_render_unverified'] as $case=>$expected) check(td_builtin_health(),$expected);
echo "Checkpoint policy and runtime/page health regression checks passed.\n";
