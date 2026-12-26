<?php
// Run from the disposable WP root via Atlas Standards.
if (PHP_SAPI !== 'cli') { exit(1); }
require getcwd() . '/wp-load.php';
if (!defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE) { throw new RuntimeException('Disposable site required'); }
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

function checkConversion($ok, $label) {
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}

$uploads = wp_upload_dir();
$dir = $uploads['path'] . '/awc-' . wp_generate_uuid4();
wp_mkdir_p($dir);
$url = $uploads['url'] . '/' . basename($dir);
update_option('awc_max_width', 240);
update_option('awc_max_height', 120);
function uploadFixture($name, $width, $height, $keep) {
    global $dir, $url;
    $path = "$dir/$name";
    $image = imagecreatetruecolor($width, $height);
    $png = substr($name, -4) === '.png';
    if ($png) {
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 5, 5, 15, 15, 0xff0000);
        imagepng($image, $path);
    } else {
        imagejpeg($image, $path, 90);
    }
    if (class_exists('Imagick') && $name === 'wide.jpg') {
        $im = new Imagick($path);
        $im->profileImage('icc', file_get_contents(dirname(__DIR__) . '/srgb.icc'));
        $im->writeImage($path);
        $im->clear();
        checkConversion(Auto_WebP_Converter::has_color_profile($path, 'image/jpeg'), 'Imagick ICC input');
    }
    $hash = hash_file('sha256', $path);
    update_option('awc_delete_originals', $keep ? 0 : 1);
    $file = apply_filters('wp_handle_upload', [
        'file'=>$path, 'url'=>"$url/$name", 'type'=>$png ? 'image/png' : 'image/jpeg',
    ], 'upload');
    checkConversion(($file['type'] ?? '') === 'image/webp' && getimagesize($file['file'])['mime'] === 'image/webp',
        "$name real WebP conversion " . ($file['error'] ?? ''));
    checkConversion($file['url'] === "$url/" . basename($file['file']), "$name URL matches output");
    checkConversion(!file_exists($path), "$name source moved or deleted");
    if ($keep) {
        $copies = glob($dir . '/' . pathinfo($name, PATHINFO_FILENAME) . '_original*');
        checkConversion(in_array($hash, array_map(static fn($copy) => hash_file('sha256', $copy), $copies), true), "$name original bytes retained");
    }
    return $file;
}


try {
    file_put_contents("$dir/wide.webp", 'existing output');
    file_put_contents("$dir/wide_original.jpg", 'existing source');
    $wide = uploadFixture('wide.jpg', 800, 200, true);
    checkConversion(array_slice(getimagesize($wide['file']), 0, 2) === [240, 60], 'width limited proportionally');
    checkConversion(file_get_contents("$dir/wide.webp") === 'existing output'
        && file_get_contents("$dir/wide_original.jpg") === 'existing source', 'both previous names preserved');
    $tall = uploadFixture('tall.jpg', 200, 400, false);
    checkConversion(array_slice(getimagesize($tall['file']), 0, 2) === [60, 120]
        && !glob("$dir/tall_original*"), 'height limited and delete option honoured');
    $small = uploadFixture('small.png', 32, 24, true);
    $decoded = imagecreatefromwebp($small['file']);
    checkConversion(imagesx($decoded) === 32 && imagesy($decoded) === 24, 'no upscaling');
    checkConversion((imagecolorat($decoded, 0, 0) >> 24) === 127
        && (imagecolorat($decoded, 8, 8) >> 24) === 0, 'transparency preserved');
    checkConversion(apply_filters('wp_handle_upload', $small, 'upload') === $small, 'WebP is not converted twice');
    if (class_exists('Imagick')) {
        // A synthetic solid red 80x48 frame, no external image or encoder required.
        $path = "$dir/red.heic";
        copy(__DIR__ . '/red-80x48.heic', $path);
        $result = apply_filters('wp_handle_upload', [
            'file'=>$path, 'url'=>"$url/red.heic", 'type'=>'image/heic',
        ], 'upload');
        checkConversion(($result['type'] ?? '') === 'image/webp'
            && array_slice(getimagesize($result['file']), 0, 2) === [80, 48]
            && file_get_contents("$dir/red_original.heic") === file_get_contents(__DIR__ . '/red-80x48.heic'),
            'single-frame HEIC with original retained');
    }
    update_option('awc_quality', 0);
    uploadFixture('minimum.jpg', 80, 60, true);
} finally {
    foreach (glob("$dir/*") as $path) { unlink($path); }
    rmdir($dir);
}

update_option('awc_max_width', 1600);
update_option('awc_max_height', 1600);
$upload = wp_upload_dir();
$path = $upload['path'] . '/product.jpg';
imagejpeg(imagecreatetruecolor(1200, 800), $path, 88);
$file = apply_filters('wp_handle_upload', [
    'file'=>$path, 'url'=>$upload['url'].'/product.jpg', 'type'=>'image/jpeg',
], 'upload');
checkConversion($file['type']==='image/webp', 'product WebP upload');
$id = wp_insert_attachment(['post_mime_type'=>$file['type'], 'post_title'=>'Product', 'post_excerpt'=>'Caption'], $file['file']);
update_post_meta($id, '_wp_attachment_image_alt', 'Product image');
wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file['file']));
$html = wp_get_attachment_image($id, 'full');
checkConversion(str_contains($html,'alt="Product image"') && str_contains($html,'srcset=') &&
    str_contains($html,'width="1200"') && str_contains($html,'height="800"') &&
    wp_get_attachment_caption($id)==='Caption', 'WordPress product alt, caption, dimensions and srcset');
foreach (wp_get_attachment_metadata($id)['sizes'] as $size) {
    checkConversion(is_file(dirname($file['file']).'/'.$size['file']) && $size['mime-type']==='image/webp', 'WebP thumbnail '.$size['width']);
}
wp_delete_attachment($id, true);
