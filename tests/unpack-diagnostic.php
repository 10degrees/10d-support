<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../lib/ExactPlugin.php';

class FixtureUnpackError {
    public function __construct(private $code, private $entry) {}
    function get_error_codes() { return [$this->code]; }
    function get_error_data($code) { return $this->entry; }
}
function is_wp_error($result) { return $result instanceof FixtureUnpackError; }

foreach ([
    ['copy_failed_pclzip', 'neutral/fixture.php', 'PclZip', 'PHP file'],
    ['copy_failed_ziparchive', 'neutral/assets/style.css', 'ZipArchive', 'stylesheet'],
    ['copy_failed_pclzip', ['unstructured'], 'PclZip', 'package file'],
] as [$code,$entry,$engine,$role]) {
    $error = new FixtureUnpackError($code, $entry);
    $skin = new class($error) {
        public function __construct(private $error) {}
        function get_errors() { return $this->error; }
    };
    foreach ([$error,false] as $result) {
        $actual = td_upgrade_error($result,$skin);
        $expected = ['code'=>$code,'message'=>"Unpacking with $engine: WordPress could not write a $role in its upgrade working directory. Installation had not started."];
        if ($actual !== $expected) throw new RuntimeException('Unexpected diagnostic.');
    }
}
echo "Six direct/skin diagnostic cases passed.\n";
