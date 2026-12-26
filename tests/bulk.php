<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
define('DOING_AJAX', true);
require getcwd() . '/wp-load.php';
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE) { exit(1); }
final class BatchResponse extends Exception {}
add_filter('wp_die_ajax_handler', static fn() => static function () { throw new BatchResponse(); });
function batchRequest(string $action, array $params): array {
    $_REQUEST = $_POST = $params + ['nonce'=>wp_create_nonce('awc_bulk')];
    ob_start();
    try {
        do_action('wp_ajax_awc_bulk_' . $action);
        throw new RuntimeException('Missing AJAX response');
    } catch (BatchResponse $done) {
        return json_decode(ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
    } finally { ob_end_clean(); }
}
$folder = 'batch-' . wp_generate_uuid4();
$dir = wp_upload_dir()['basedir'] . '/' . $folder;
mkdir($dir);
$img = imagecreatetruecolor(400,200);
for ($x=0; $x<400; $x++) {
    imageline($img,$x,0,$x,199,imagecolorallocate($img,$x%256,($x*7)%256,($x*13)%256));
}
$backup = getcwd() . '/batch-backup.jpg';
imagejpeg($img,$backup,100);
for ($i=0; $i<45; $i++) { copy($backup,"$dir/$i.jpg"); }
$input = ['subfolder'=>$folder,'min_kb'=>0];
if (batchRequest('scan',$input)['success']) { throw new RuntimeException('Administrator required'); }
wp_set_current_user((int)get_users(['role'=>'administrator','fields'=>'ID'])[0]);
$scan = batchRequest('scan',$input);
if (!$scan['success'] || $scan['data']['total']!==45) { throw new RuntimeException('Incomplete batch'); }
$opt = ['token'=>$scan['data']['token'],'quality'=>35,'batch'=>20,'min_gain'=>1];
$offset = 0;
foreach ([20,40,45] as $expected) {
    $result = batchRequest('process',['offset'=>$offset]+$opt);
    if (!$result['success'] || $result['data']['next']!==$expected ||
        count(array_filter($result['data']['results'],fn($r)=>$r['status']==='compressed'))!==$expected-$offset) {
        throw new RuntimeException('Batch processing failed');
    }
    $offset = $expected;
    if ($offset === 20) {
        $remaining = array_filter(glob("$dir/*.jpg"),fn($f)=>file_get_contents($f)===file_get_contents($backup));
        if (count($remaining)!==25) { throw new RuntimeException('Stop boundary'); }
        wp_cache_flush();
    }
}
foreach (glob("$dir/*.jpg") as $file) {
    if (getimagesize($file)[0]!==400 || !copy($backup,$file) || file_get_contents($file)!==file_get_contents($backup)) {
        throw new RuntimeException('Backup restore failed');
    }
    unlink($file);
}
unlink($backup);
rmdir($dir);
echo "PASS AJAX permission, 45 JPEGs, stop after 20, resume at offset, restore original bytes\n";
