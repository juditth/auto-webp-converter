<?php
if (PHP_SAPI!=='cli' || !defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE) exit(1);
$awc=plugin_hook('admin_init',Auto_WebP_Converter::class,'register_settings');
$awc->add_settings_page();
verify_case($awc->sanitize_quality(134)===100 && $awc->sanitize_quality('0')===0,'Quality bounds');
verify_case(str_contains($awc->add_settings_link([])[0],'auto-webp-converter'),'Settings link');
add_filter('wp_die_ajax_handler',static fn()=>static function(){ throw new TestResponse(); });
$ajax=static function($action,$params=[]) {
    $_POST=$_REQUEST=$params+['nonce'=>wp_create_nonce('awc_bulk')];
    ob_start();
    try {
        do_action('wp_ajax_awc_bulk_'.$action);
        throw new RuntimeException('Missing AJAX response');
    } catch (TestResponse $done) {
        $reply=json_decode(ob_get_contents(),true,512,JSON_THROW_ON_ERROR);
        verify_case(is_bool($reply['success']??null) && isset($reply['data']),'Malformed batch response');
        return $reply;
    } finally { ob_end_clean(); $_POST=$_REQUEST=[]; }
};
wp_set_current_user(0);
ob_start(); $awc->render_dependency_notice(); $awc->render_bulk_section();
verify_case(ob_get_clean()==='' && !$awc->add_settings_link([]) && !$ajax('process')['success'],'Guest restrictions');
wp_set_current_user($manager);
ob_start(); $awc->render_dependency_notice(); $awc->render_bulk_section(); $section=ob_get_clean();
if (!extension_loaded('gd')) {
    verify_case(!extension_loaded('imagick') && str_contains($section,'notice-error') && !$ajax('scan')['success'],'No image libraries');
    echo "PASS WebP unavailable dependencies\n";
    return;
}
$legacy=WP_CONTENT_DIR.'/uploads/awc_debug.log';
file_put_contents($legacy,'old');
delete_option('awc_legacy_log_cleaned');
$awc->maybe_cleanup_legacy_log();
verify_case(!file_exists($legacy),'Legacy log cleanup');
$message=new ReflectionMethod($awc,'get_webp_support_message');
$messages=[];
foreach ([[1,1,1],[1,1,0],[1,0,1],[0,0,0],[0,1,1],[0,1,0],[0,0,1]] as [$ok,$im,$gd]) {
    $messages[]=$message->invoke($awc,['supported'=>$ok,'imagick_loaded'=>$im,'gd_loaded'=>$gd,'imagick_webp'=>$ok && $im,'gd_webp'=>$ok && $gd]);
}
verify_case(count(array_unique($messages))===7,'Library-specific diagnostics');
foreach ([[], '../invalid','missing-folder'] as $folder) verify_case(!$ajax('scan',['subfolder'=>$folder])['success'],'Invalid folder');
verify_case(!$ajax('process',['token'=>'expired'])['success'],'Expired batch');
$name=wp_generate_uuid4();
$dir=wp_upload_dir()['basedir'].'/'.$name;
mkdir($dir);
$img=imagecreatetruecolor(85,71);
imagepng($img,"$dir/test.png");
imagejpeg($img,"$dir/test.jpg");
imagegif($img,"$dir/test.gif");
file_put_contents("$dir/broken.jpg",'invalid');
verify_case(symlink("$dir/test.jpg","$dir/link.jpg"),'Create linked image');
$inputs=[ABSPATH.'index.php',"$dir/test.png","$dir/test.gif","$dir/broken.jpg","$dir/link.jpg"];
$originals=array_map('md5_file',$inputs);
verify_case($ajax('scan',['subfolder'=>$name,'min_kb'=>500])['data']['total']===0,'Minimum file size');
verify_case($ajax('scan',['subfolder'=>$name,'min_kb'=>0])['data']['total']===2,'Exclude links and non-JPEG');
$scan=$ajax('scan',['subfolder'=>$name,'min_kb'=>0]);
$files=get_transient('awc_bulk_'.$manager.'_'.$scan['data']['token']);
sort($files);
verify_case($files===["$dir/broken.jpg","$dir/test.jpg"],'Exact JPEG scan contents');
set_transient('awc_bulk_'.$manager.'_files',$inputs);
$batch=$ajax('process',['token'=>'files','batch'=>5]);
verify_case(array_column($batch['data']['results'],'status')===['error','skipped','skipped','error','error'],'Reject unsupported files');
verify_case($batch['success'] && $batch['data']['next']===5,'Batch position');
verify_case($originals===array_map('md5_file',$inputs) && is_link("$dir/link.jpg"),'Skipped input modified');
$end=$ajax('process',['token'=>'files','offset'=>5]);
verify_case($end['data']===['results'=>[],'next'=>5],'End of batch');
$encode=new ReflectionMethod($awc,'reencode_image');
foreach (['jpg'=>'image/jpeg','png'=>'image/png'] as $ext=>$mime) {
    $out="$dir/result.$ext";
    verify_case($encode->invoke($awc,"$dir/test.$ext",$out,$mime,80) && array_slice(getimagesize($out),0,2)===[85,71] && wp_get_image_mime($out)===$mime,'Encoding '.$mime);
    verify_case(!$encode->invoke($awc,"$dir/broken.jpg",$out,$mime,80),'Reject invalid image');
}
if (extension_loaded('imagick')) {
    $logs=WP_CONTENT_DIR.'/uploads/auto-webp-converter';
    foreach (['.htaccess','web.config','index.php','awc_debug.log'] as $file) verify_case(is_file("$logs/$file"),'Protected logs '.$file);
    verify_case(str_contains(file_get_contents("$logs/awc_debug.log"),'broken.jpg'),'Log failure');
}
verify_case($awc::has_color_profile("$dir/absent.png",'image/png'),'Unreadable profile must be preserved');
foreach (["a","ICC\0\0not-compressed"] as $chunk) {
    file_put_contents("$dir/profile.png","\x89PNG\r\n\x1a\n".pack('N',strlen($chunk)).'iCCP'.$chunk);
    verify_case($awc::has_color_profile("$dir/profile.png",'image/png'),'Unknown profile must be preserved');
}
file_put_contents("$dir/marker.jpg","\xff\xd8\xff\xe2\x00\x0e".str_repeat('a',12)."\xff\xe1\x00\x01");
verify_case(!$awc::has_color_profile("$dir/marker.jpg",'image/jpeg'),'Non-ICC marker');
echo 'PASS WebP bulk validation and encoding '.(extension_loaded('imagick')?'Imagick':'GD')."\n";
