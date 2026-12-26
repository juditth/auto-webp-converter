<?php
// Run from the WordPress root: php wp-content/plugins/auto-webp-converter/tests/audit-regressions.php
require getcwd() . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
function verify_awc($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
$plugin = new Auto_WebP_Converter();
$method = new ReflectionMethod($plugin, 'compress_image_file');
$dir = wp_upload_dir()['path'];
$name = 'awc-regression-' . wp_generate_uuid4();
$path = $dir . '/' . $name . '.jpg';
$image = imagecreatetruecolor(400, 200);
for ($x = 0; $x < 400; $x++) {
    imageline($image, $x, 0, $x, 199, imagecolorallocate($image, $x % 256, ($x * 7) % 256, ($x * 13) % 256));
}
imagejpeg($image, $path, 100);
$original = file_get_contents($path);
$id = 0;
try {
    $lock = fopen(sys_get_temp_dir() . '/awc-' . hash('sha256', realpath($path)) . '.lock', 'c');
    flock($lock, LOCK_EX);
    $result = $method->invoke($plugin, $path, 30, 0);
    verify_awc($result['status'] === 'skipped' && $result['reason'] === __('already being processed', 'auto-webp-converter') && file_get_contents($path) === $original, 'competing conversion preserves original');
    fclose($lock);
    $outside = wp_tempnam('awc-outside');
    file_put_contents($outside, $original);
    $result = $method->invoke($plugin, $outside, 30, 0);
    verify_awc($result['status'] === 'error' && file_get_contents($outside) === $original, 'outside uploads rejected');
    unlink($outside);
    $link = $path . '.link.jpg';
    if (@symlink($path, $link)) {
        verify_awc($method->invoke($plugin, $link, 30, 0)['status'] === 'error', 'symbolic link rejected');
        unlink($link);
    } else { echo "SKIP symbolic link creation unavailable\n"; }
    $result = $method->invoke($plugin, $path, 30, 0);
    verify_awc($result['status'] === 'compressed' && getimagesize($path)[0] === 400, 'verified replacement produces JPEG');
    $hash = hash_file('sha256', $path);
    $result = $method->invoke($plugin, $path, 100, 0.9);
    verify_awc($result['status'] === 'skipped' && hash_file('sha256', $path) === $hash, 'insufficient gain preserves original');

    // Four distinct corners make incorrect flips and quarter turns observable.
    $corners = imagecreatetruecolor(80, 40);
    foreach ([[0,0,39,19,0xff0000], [40,0,79,19,0x00ff00], [0,20,39,39,0x0000ff], [40,20,79,39,0xffff00]] as $rect) {
        imagefilledrectangle($corners, ...$rect);
    }
    imagejpeg($corners, $path, 100);
    $expected = [1=>[0,1,2,3],2=>[1,0,3,2],3=>[3,2,1,0],4=>[2,3,0,1],5=>[0,2,1,3],6=>[2,0,3,1],7=>[3,1,2,0],8=>[1,3,0,2]];
    $palette = [0xff0000,0x00ff00,0x0000ff,0xffff00];
    $orient = new ReflectionMethod($plugin, 'apply_exif_orientation');
    foreach ($expected as $orientation => $order) {
        $filter = static function () use ($orientation) { return $orientation; };
        add_filter('wp_image_maybe_exif_rotate', $filter);
        $editor = wp_get_image_editor($path);
        $orient->invoke($plugin, $editor, $path, 'image/jpeg');
        $output = $path . '.orientation.jpg';
        $editor->save($output, 'image/jpeg');
        remove_filter('wp_image_maybe_exif_rotate', $filter);
        $pixels = imagecreatefromjpeg($output);
        $w = imagesx($pixels); $h = imagesy($pixels);
        $actual = [];
        foreach ([[5,5],[$w-6,5],[5,$h-6],[$w-6,$h-6]] as [$x,$y]) {
            $color = imagecolorat($pixels,$x,$y);
            $distances = array_map(static function ($target) use ($color) {
                return abs(($target>>16)-($color>>16)) + abs((($target>>8)&255)-(($color>>8)&255)) + abs(($target&255)-($color&255));
            }, $palette);
            $actual[] = array_search(min($distances),$distances);
        }
        verify_awc($actual === $order, 'EXIF orientation ' . $orientation);
        unlink($output);
    }

    // Force GD, as on a hosting plan without ImageMagick.
    add_filter('wp_image_editors', static function () { return ['AWC_Safe_GD_Editor']; }, 100);
    $im = imagecreatetruecolor(2800, 120);
    imagejpeg($im, $path);
    $icc = file_get_contents(dirname(__DIR__) . '/srgb.icc');
    $tag = "ICC_PROFILE\0\x01\x01" . $icc;
    $jpeg = file_get_contents($path);
    file_put_contents($path, substr($jpeg, 0, 2) . "\xff\xe2" . pack('n', strlen($tag) + 2) . $tag . substr($jpeg, 2));
    verify_awc(is_wp_error(wp_get_image_editor($path)), 'GD refuses ICC before decoding');
    $id = media_handle_sideload(['name'=>$name . '-icc.jpg', 'tmp_name'=>$path, 'size'=>filesize($path), 'error'=>0], 0);
    verify_awc(!is_wp_error($id), 'profiled original accepted into media library');
    $saved = get_attached_file($id);
    verify_awc(getimagesize($saved)[0] === 2800 && str_contains(file_get_contents($saved), $icc), 'large attachment retains ICC');
    verify_awc(empty(wp_get_attachment_metadata($id)['sizes']), 'no colour-damaged GD thumbnails');
} finally {
    if (is_int($id) && $id) { wp_delete_attachment($id, true); }
    foreach (glob($dir . '/' . $name . '*') as $file) { wp_delete_file($file); }
}
