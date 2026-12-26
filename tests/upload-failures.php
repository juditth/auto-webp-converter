<?php
// Run with: php tests/upload-failures.php (requires GD with WebP).
define('ABSPATH', __DIR__ . '/');
function __($text,$domain) {return $text;}
function add_action(...$a) {} function add_filter(...$a) {}
function plugin_basename($p) {return basename($p);} function plugin_dir_path($p) {return __DIR__.'/missing/';}
function wp_upload_dir() {return ['basedir'=>$GLOBALS['dir']];}
function wp_normalize_path($p) {return str_replace(chr(92), '/', $p);}
function absint($n) {return abs((int)$n);}
function wp_convert_hr_to_bytes($n) {return ini_parse_quantity($n);}
function get_option($k,$d=false) {return $GLOBALS['options'][$k]??$d;}
function wp_image_editor_supports($a) {return $GLOBALS['mode'] !== 'unsupported';}
class WP_Error {function get_error_message() {return 'Simulated failure';}}
function is_wp_error($v) {return $v instanceof WP_Error;}
function wp_get_image_editor($p) {return $GLOBALS['mode']==='load-error'?new WP_Error():new TestEditor();}
function wp_unique_filename($d,$n) {return $n;} function trailingslashit($v) {return rtrim($v,'/').'/';}
function wp_delete_file($p) {if (is_file($p)) unlink($p);}
class TestEditor {
    function maybe_exif_rotate() {return true;}
    public $size=['width'=>8548,'height'=>5699];
    function get_size() {return $GLOBALS['mode']==='missing-size'?[]:$this->size;}
    function resize($w,$h,$c) {
        if ($GLOBALS['mode']==='resize-error') return new WP_Error();
        if ($GLOBALS['mode']!=='unchanged') $this->size=['width'=>$w,'height'=>(int)($w*2/3)];
        return true;
    }
    function set_quality($q) {return $GLOBALS['mode']==='quality-error'?new WP_Error():true;}
    function save($p,$m) {
        if ($GLOBALS['mode']==='save-error') {file_put_contents($p,'partial'); return new WP_Error();}
        if ($GLOBALS['mode']==='invalid-output') {file_put_contents($p,'invalid'); return ['path'=>$p];}
        $width = match ($GLOBALS['mode']) {
            'oversized-output' => 2400,
            'wrong-dimensions' => 23,
            default => $this->size['width'],
        };
        $image=imagecreatetruecolor($width, $this->size['height']);
        imagewebp($image,$p); imagedestroy($image);
        return ['path'=>$p];
    }
}
require dirname(__DIR__).'/auto-webp-converter.php';
$plugin=new Auto_WebP_Converter();
$dir=sys_get_temp_dir().'/awc-test-'.bin2hex(random_bytes(8));
mkdir($dir);
try {
    foreach (['unsupported','load-error','missing-size','resize-error','unchanged','quality-error','save-error','invalid-output','oversized-output','wrong-dimensions','success','invalid-settings'] as $mode) {
        $GLOBALS['mode']=$mode;
        $GLOBALS['options']=$mode==='invalid-settings'?['awc_max_width'=>0,'awc_max_height'=>0]:[];
        $path=$dir.'/test.jpg'; $output=$dir.'/test.webp';
        file_put_contents($path,'isolated test upload');
        $result=$plugin->handle_upload(['file'=>$path,'url'=>'https://example.test/uploads/test.jpg','type'=>'image/jpeg']);
        $success=in_array($mode,['success','invalid-settings'],true);
        clearstatcache();
        if ($mode === 'wrong-dimensions') {
            if (($result['file'] ?? '') !== $path || file_get_contents($path) !== 'isolated test upload' || is_file($output)) {
                throw new Exception('Unexpected dimensions must preserve the upload');
            }
            unlink($path);
        } elseif ($success) {
            if (($result['type']??'')!=='image/webp'||!is_file($output)||is_file($path)) throw new Exception($mode);
        } elseif (empty($result['error'])||isset($result['file'])||is_file($path)||is_file($output)) {
            throw new Exception($mode);
        }
        wp_delete_file($output);
        echo 'PASS '.$mode.PHP_EOL;
    }
    $prior=['error'=>'Existing upload error'];
    if ($plugin->handle_upload($prior)!==$prior) throw new Exception('Existing error changed');
    echo 'PASS existing upload error'.PHP_EOL;
    if (!class_exists('Imagick')) {
        $samples = [
            'image/jpeg' => "\xff\xd8\xff\xe2\x00\x10ICC_PROFILE\0\x01\x01",
            'image/png' => "\x89PNG\r\n\x1a\n" . pack('N', 4) . 'iCCP',
            'image/heic' => 'HEIC passthrough',
            'image/gif' => 'GIF passthrough',
        ];
        foreach ($samples as $type => $bytes) {
            file_put_contents($path, $bytes);
            $upload = ['file'=>$path, 'url'=>'https://example.test/upload', 'type'=>$type];
            if ($plugin->handle_upload($upload) !== $upload || file_get_contents($path) !== $bytes) {
                throw new Exception('Original lost: '.$type);
            }
            echo 'PASS keep '.$type.PHP_EOL;
        }
    }
    $srgb = file_get_contents(dirname(__DIR__).'/srgb.icc');
    $profiles = ['bundled' => $srgb, 'unknown' => $srgb . 'changed'];
    $windows = getenv('SystemRoot') . '/System32/spool/drivers/color/sRGB Color Space Profile.icm';
    if (is_file($windows) && hash_file('sha256', $windows) === '2b3aa1645779a9e634744faf9b01e9102b0c9b88fd6deced7934df86b949af7e') {
        $profiles['windows'] = file_get_contents($windows);
    }
    foreach ($profiles as $label => $profile) {
        $chunk = "sRGB\0\0" . gzcompress($profile);
        file_put_contents($path, "\x89PNG\r\n\x1a\n" . pack('N', strlen($chunk)) . 'iCCP' . $chunk);
        if (Auto_WebP_Converter::has_color_profile($path, 'image/png') !== ($label === 'unknown')) {
            throw new Exception('PNG profile handling: ' . $label);
        }
        echo 'PASS PNG profile ' . $label . PHP_EOL;
    }
    $limit = ini_set('memory_limit', '64M');
    $image = imagecreatetruecolor(10, 10);
    imagejpeg($image, $path);
    $jpeg = file_get_contents($path);
    $offset = strpos($jpeg, "\xff\xc0") + 5;
    $jpeg = substr_replace($jpeg, pack('nn', 8000, 8000), $offset, 4);
    file_put_contents($path, $jpeg);
    $compress = new ReflectionMethod($plugin, 'compress_image_file');
    $result = $compress->invoke($plugin, $path, 85, 0.05);
    if ($result['status'] !== 'skipped' || file_get_contents($path) !== $jpeg) {
        throw new Exception('Oversized JPEG was processed');
    }
    ini_set('memory_limit', $limit);
    echo 'PASS bulk memory check'.PHP_EOL;
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
