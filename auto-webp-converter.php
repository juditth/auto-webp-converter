<?php
/**
 * Plugin Name: Atlas WebP Converter
 * Description: Automatically converts uploaded images to WebP, resizes them, and optionally deletes originals.
 * Version: 2.0.1
 * Author: Jitka Klingenbergová
 * Author URI: https://vyladeny-web.cz/atlas-plugins/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: auto-webp-converter
 * Domain Path: /languages
 * Requires at least: 7.0
 * Requires PHP: 8.2
 * Update URI: https://vyladeny-web.cz/plugins/auto-webp-converter/
 */

if (!defined('ABSPATH')) {
	exit;
}

add_action('init', static function (): void {
	load_plugin_textdomain('auto-webp-converter', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);

class Auto_WebP_Converter
{

	public function __construct()
	{
		add_action('admin_menu', array($this, 'add_settings_page'));
		add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_style'));
		add_action('admin_init', array($this, 'register_settings'));
		add_action('admin_init', array($this, 'maybe_cleanup_legacy_log'));
		add_action('admin_notices', array($this, 'render_dependency_notice'));
		add_filter('wp_handle_upload', array($this, 'handle_upload'));
		add_filter('wp_image_editors', array($this, 'protect_gd_colors'));

		// Bulk re-compression (existing media library) AJAX endpoints
		add_action('wp_ajax_awc_bulk_scan', array($this, 'ajax_bulk_scan'));
		add_action('wp_ajax_awc_bulk_process', array($this, 'ajax_bulk_process'));

		// Settings link on plugins page
		add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_settings_link'));

		// Initialize Plugin Update Checker (only if library exists)
		$puc_path = plugin_dir_path(__FILE__) . 'plugin-update-checker/plugin-update-checker.php';
		if (file_exists($puc_path)) {
			require_once $puc_path;
			$myUpdateChecker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
				'https://vyladeny-web.cz/plugins/auto-webp-converter/info.json',
				__FILE__,
				'auto-webp-converter'
			);
		}
	}

	private function log($message)
	{
		if (!defined('WP_DEBUG') || !WP_DEBUG) {
			return;
		}

		$log_dir = WP_CONTENT_DIR . '/uploads/auto-webp-converter';
		if (!$this->ensure_log_dir_protected($log_dir)) {
			return;
		}

		$log_file = $log_dir . '/awc_debug.log';
		$timestamp = current_time('mysql');
		$formatted_message = "[{$timestamp}] {$message}" . PHP_EOL;
		@file_put_contents($log_file, $formatted_message, FILE_APPEND);
	}

	private function ensure_log_dir_protected($log_dir)
	{
		if (!is_dir($log_dir) && !wp_mkdir_p($log_dir)) {
			return false;
		}

		$htaccess = $log_dir . '/.htaccess';
		if (!file_exists($htaccess)) {
			$rules = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
			@file_put_contents($htaccess, $rules);
		}

		$index = $log_dir . '/index.php';
		if (!file_exists($index)) {
			@file_put_contents($index, "<?php\n// Silence is golden.\n");
		}

		$webconfig = $log_dir . '/web.config';
		if (!file_exists($webconfig)) {
			$iis = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
				. "<configuration>\n\t<system.webServer>\n\t\t<authorization>\n"
				. "\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n"
				. "\t</system.webServer>\n</configuration>\n";
			@file_put_contents($webconfig, $iis);
		}

		return true;
	}

	public function add_settings_page()
	{
		add_options_page(
			'Atlas WebP Converter',
			'Atlas WebP Converter',
			'manage_options',
			'auto-webp-converter',
			array($this, 'render_settings_page'),
			58
		);

	}

	public function register_settings()
	{
		register_setting('awc_settings_group', 'awc_max_width', array('sanitize_callback' => array($this, 'sanitize_dimension')));
		register_setting('awc_settings_group', 'awc_max_height', array('sanitize_callback' => array($this, 'sanitize_dimension')));
		register_setting('awc_settings_group', 'awc_quality', array('sanitize_callback' => array($this, 'sanitize_quality')));
		register_setting('awc_settings_group', 'awc_delete_originals', array('sanitize_callback' => 'absint'));
	}

	public function sanitize_quality($input)
	{
		$quality = absint($input);
		return max(0, min(100, $quality));
	}

	public function sanitize_dimension($input)
	{
		$value = absint($input);
		return $value > 0 ? min(10000, $value) : 2300;
	}

	private function report_processing_failure($file, $reason)
	{
		$this->log('Image processing failed for ' . basename($file['file']) . ': ' . $reason);
		// wp_handle_upload runs after the uploaded file has been moved to uploads.
		// Reject attachment creation and remove this failed upload from disk.
		wp_delete_file($file['file']);
		return array('error' => 'Atlas WebP Converter: ' . basename($file['file']) . ' — ' . $reason
			. __(' Upload rejected. Check the image dimensions and server limits, then try again.', 'auto-webp-converter'));
	}

	public function maybe_cleanup_legacy_log()
	{
		if (get_option('awc_legacy_log_cleaned')) {
			return;
		}

		$legacy_log = WP_CONTENT_DIR . '/uploads/awc_debug.log';
		if (file_exists($legacy_log)) {
			@unlink($legacy_log);
		}

		update_option('awc_legacy_log_cleaned', 1, false);
	}

	private function get_webp_support_status()
	{
		$gd_loaded = extension_loaded('gd');
		$gd_webp = function_exists('imagewebp');
		$imagick_loaded = class_exists('Imagick');
		$imagick_webp = false;
		$heic_webp = false;

		if ($imagick_loaded) {
			try {
				$imagick_webp = !empty(Imagick::queryFormats('WEBP'));
				$heic_webp = $imagick_webp && !empty(Imagick::queryFormats('HEIC'));
			} catch (Exception $e) {
				$imagick_webp = false;
			}
		}

		$wp_supports_webp = function_exists('wp_image_editor_supports')
			? wp_image_editor_supports(array('mime_type' => 'image/webp'))
			: ($gd_webp || $imagick_webp);

		return array(
			'supported' => (bool) ($wp_supports_webp && ($gd_webp || $imagick_webp)),
			'gd_loaded' => $gd_loaded,
			'gd_webp' => $gd_webp,
			'imagick_loaded' => $imagick_loaded,
			'imagick_webp' => $imagick_webp,
			'heic_webp' => $heic_webp,
			'wp_supports_webp' => (bool) $wp_supports_webp,
		);
	}

	private function get_webp_support_message($status)
	{
		if ($status['supported']) {
			if ($status['imagick_webp'] && $status['gd_webp']) {
				return __('WebP conversion is available through ImageMagick and GD.', 'auto-webp-converter');
			}

			if ($status['imagick_webp']) {
				return __('WebP conversion is available through ImageMagick.', 'auto-webp-converter');
			}

			return __('WebP conversion is available through GD.', 'auto-webp-converter');
		}

		if (!$status['imagick_loaded'] && !$status['gd_loaded']) {
			return __('WebP conversion is not available because neither the Imagick nor GD PHP extension is loaded.', 'auto-webp-converter');
		}

		if ($status['imagick_loaded'] && !$status['imagick_webp'] && $status['gd_loaded'] && !$status['gd_webp']) {
			return __('WebP conversion is not available because ImageMagick and GD are loaded without WebP support.', 'auto-webp-converter');
		}

		if ($status['imagick_loaded'] && !$status['imagick_webp']) {
			return __('WebP conversion is not available because ImageMagick is loaded without WebP support.', 'auto-webp-converter');
		}

		if ($status['gd_loaded'] && !$status['gd_webp']) {
			return __('WebP conversion is not available because GD is loaded without WebP support.', 'auto-webp-converter');
		}

		return __('WebP conversion is not available. Ask your hosting provider to enable the Imagick extension with WebP support or GD with WebP support.', 'auto-webp-converter');
	}

	public function render_dependency_notice()
	{
		if (!current_user_can('manage_options')) {
			return;
		}

		$status = $this->get_webp_support_status();
		if ($status['supported']) {
			return;
		}

		echo '<div class="notice notice-error"><p><strong>Atlas WebP Converter:</strong> '
			. esc_html($this->get_webp_support_message($status))
			. ' ' . esc_html__('JPG/PNG uploads are rejected until server WebP support is enabled.', 'auto-webp-converter') . '</p></div>';
	}

	public function enqueue_admin_style($hook)
	{
		if ($hook === 'settings_page_auto-webp-converter') {
			wp_enqueue_style('atlas-webp-ui', plugins_url('atlas-admin.css', __FILE__), array('dashicons'), (string) filemtime(__DIR__ . '/atlas-admin.css'));
		}
	}

	public function render_settings_page()
	{
		$webp_status = $this->get_webp_support_status();
		$version = get_file_data(__FILE__, array('version' => 'Version'))['version'];
		?>
		<div class="wrap atlas-admin">
			<header class="aa-head"><div>
				<h1>Atlas WebP Converter <small>v<?php echo esc_html($version); ?></small></h1>
				<p><?php esc_html_e('Convert new uploads to WebP and manage existing JPEG files.', 'auto-webp-converter'); ?></p>
			</div></header>
			<form method="post" action="options.php">
				<?php settings_fields('awc_settings_group'); ?>
				<?php do_settings_sections('awc_settings_group'); ?>
				<details class="aa-section" open>
					<summary><span class="dashicons dashicons-format-image" aria-hidden="true"></span><?php esc_html_e('Image conversion', 'auto-webp-converter'); ?></summary>
					<div class="aa-body">
						<label class="aa-row"><strong><?php esc_html_e('Maximum width (px)', 'auto-webp-converter'); ?></strong>
							<span class="description"><?php esc_html_e('Wider images are scaled down proportionally.', 'auto-webp-converter'); ?></span>
							<input type="number" name="awc_max_width" min="1" max="10000" value="<?php echo esc_attr(get_option('awc_max_width', 2300)); ?>">
						</label>
						<label class="aa-row"><strong><?php esc_html_e('Maximum height (px)', 'auto-webp-converter'); ?></strong>
							<span class="description"><?php esc_html_e('Smaller images keep their original dimensions.', 'auto-webp-converter'); ?></span>
							<input type="number" name="awc_max_height" min="1" max="10000" value="<?php echo esc_attr(get_option('awc_max_height', 2300)); ?>">
						</label>
						<label class="aa-row"><strong><?php esc_html_e('WebP quality (%)', 'auto-webp-converter'); ?></strong>
							<span class="description"><?php esc_html_e('Lower values produce smaller files with less detail.', 'auto-webp-converter'); ?></span>
							<input type="number" name="awc_quality" min="0" max="100" value="<?php echo esc_attr(get_option('awc_quality', 95)); ?>">
						</label>
						<label class="aa-row"><strong><?php esc_html_e('Delete original files', 'auto-webp-converter'); ?></strong>
							<span class="description"><?php esc_html_e('Permanently remove the source after conversion. Turn off to keep a copy with the _original suffix.', 'auto-webp-converter'); ?></span>
							<input type="checkbox" name="awc_delete_originals" value="1" <?php checked(1, get_option('awc_delete_originals', 1)); ?>>
						</label>
					</div>
				</details>
				<details class="aa-section" <?php if (!$webp_status['supported']) echo 'open'; ?>>
					<summary><span class="dashicons dashicons-database" aria-hidden="true"></span><?php esc_html_e('Server support', 'auto-webp-converter'); ?>
						<span class="aa-status <?php echo $webp_status['supported'] ? 'aa-ready' : ''; ?>"><?php echo $webp_status['supported'] ? esc_html__('WebP available', 'auto-webp-converter') : esc_html__('WebP unavailable', 'auto-webp-converter'); ?></span>
					</summary>
					<div class="aa-body">
						<p><?php echo esc_html($this->get_webp_support_message($webp_status)); ?></p>
						<ul>
							<li><?php esc_html_e('HEIC to WebP', 'auto-webp-converter'); ?>: <?php echo $webp_status['heic_webp'] ? esc_html__('available', 'auto-webp-converter') : esc_html__('unavailable', 'auto-webp-converter'); ?></li>
							<li>Imagick: <?php echo $webp_status['imagick_webp'] ? esc_html__('available with WebP', 'auto-webp-converter') : ($webp_status['imagick_loaded'] ? esc_html__('loaded without WebP', 'auto-webp-converter') : esc_html__('not loaded', 'auto-webp-converter')); ?></li>
							<li>GD: <?php echo $webp_status['gd_webp'] ? esc_html__('available with WebP', 'auto-webp-converter') : ($webp_status['gd_loaded'] ? esc_html__('loaded without WebP', 'auto-webp-converter') : esc_html__('not loaded', 'auto-webp-converter')); ?></li>
						</ul>
					</div>
				</details>
				<?php submit_button(); ?>
			</form>
			<details class="aa-section">
				<summary><span class="dashicons dashicons-images-alt2" aria-hidden="true"></span><?php esc_html_e('Compress existing JPEGs', 'auto-webp-converter'); ?></summary>
				<div class="aa-body"><?php $this->render_bulk_section(); ?></div>
			</details>
		</div>
		<?php
	}

	public function protect_gd_colors($editors)
	{
		require_once __DIR__ . '/class-awc-safe-gd-editor.php';
		return array_map(static function ($editor) {
			return $editor === 'WP_Image_Editor_GD' ? 'AWC_Safe_GD_Editor' : $editor;
		}, $editors);
	}

	// GD can safely drop a known sRGB profile. A profile name alone is not reliable.
	private static function is_srgb_png_chunk($stream, $length)
	{
		if ($length < 4 || $length > 8192 || !function_exists('gzuncompress')) {
			return false;
		}
		$data = fread($stream, $length);
		$separator = strpos($data, "\0");
		if (strlen($data) !== $length || !$separator || $separator > 79
			|| ($data[$separator + 1] ?? null) !== "\0") {
			return false;
		}
		$profile = @gzuncompress(substr($data, $separator + 2), 4096);
		if (!$profile) {
			return false;
		}
		// Windows sRGB IEC61966-2.1 (including Zoner exports) and our own sRGB profile.
		return hash('sha256', $profile) === '2b3aa1645779a9e634744faf9b01e9102b0c9b88fd6deced7934df86b949af7e'
			|| $profile === @file_get_contents(__DIR__ . '/srgb.icc');
	}

	public static function has_color_profile($path, $mime)
	{
		$stream = @fopen($path, 'rb');
		if (!$stream) {
			return true;
		}
		try {
			if ($mime === 'image/png') {
				fseek($stream, 8);
				while (strlen($header = fread($stream, 8)) === 8) {
					$chunk = unpack('Nlength/a4type', $header);
					if ($chunk['type'] === 'iCCP') {
						return !self::is_srgb_png_chunk($stream, $chunk['length']);
					}
					if ($chunk['type'] === 'IDAT' || $chunk['type'] === 'IEND') {
						break;
					}
					if (fseek($stream, $chunk['length'] + 4, SEEK_CUR) !== 0) {
						break;
					}
				}
			} elseif (fread($stream, 2) === "\xff\xd8") {
				while (fread($stream, 1) === "\xff") {
					do {
						$marker = fread($stream, 1);
					} while ($marker === "\xff");
					if ($marker === "\xda" || $marker === "\xd9" || strlen($len = fread($stream, 2)) !== 2) {
						break;
					}
					$length = unpack('n', $len)[1] - 2;
					if ($length < 0) {
						break;
					}
					if ($marker === "\xe2" && $length >= 12) {
						if (fread($stream, 12) === "ICC_PROFILE\0") {
							return true;
						}
						$length -= 12;
					}
					if (fseek($stream, $length, SEEK_CUR) !== 0) {
						break;
					}
				}
			}
			return false;
		} finally {
			fclose($stream);
		}
	}

	private function exceeds_memory_budget($size)
	{
		$limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
		// Estimate space for decoded pixels, working buffers and encoder overhead.
		return $limit > 0 && $size[0] * $size[1] * 12 + 8388608 > $limit - memory_get_usage(true);
	}

	public function handle_upload($file)
	{
		// Only check valid uploads; let WordPress handle its own upload errors.
		if (!empty($file['error'])) {
			return $file;
		}

		// Check mime type
		$type = $file['type'];
		$heic = in_array($type, array('image/heic', 'image/heif'), true);
		if (!$heic && !in_array($type, array('image/jpeg', 'image/jpg', 'image/png'), true)) {
			return $file;
		}

		$webp_status = $this->get_webp_support_status();
		$profiled = !$heic && $this->has_color_profile($file['file'], $type);
		if (($heic && !$webp_status['heic_webp']) || ($profiled && !$webp_status['imagick_webp'])) {
			return $file;
		}
		if (!$webp_status['supported']) {
			return $this->report_processing_failure($file, $this->get_webp_support_message($webp_status));
		}

		$file_path = $file['file'];
		$this->log("Starting processing for image: " . basename($file_path));

		// Load image editor
		$input_size = @getimagesize($file_path);
		if ($heic && !$input_size) {
			try {
				$probe = new Imagick();
				$probe->pingImage($file_path);
				$input_size = array($probe->getImageWidth(), $probe->getImageHeight());
				$probe->clear();
			} catch (Throwable $e) {
				return $file;
			}
		}
		if ($input_size && $this->exceeds_memory_budget($input_size)) {
			return $this->report_processing_failure($file, __('Estimated memory for decoding this image exceeds the available PHP memory.', 'auto-webp-converter'));
		}
		if ($heic || $profiled) {
			require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
			require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
			require_once __DIR__ . '/class-awc-color-editor.php';
			try {
				$editor = new AWC_Color_Editor($file_path);
				if (is_wp_error($editor->load()) || !$editor->prepare_colors($profiled)) {
					return $file;
				}
			} catch (Throwable $e) {
				$this->log('Keeping original: ' . $e->getMessage());
				return $file;
			}
		} else {
			$editor = wp_get_image_editor($file_path);
		}
		if (is_wp_error($editor)) {
			return $this->report_processing_failure($file, __('Cannot load image editor: ', 'auto-webp-converter') . $editor->get_error_message());
		}

		$this->apply_exif_orientation($editor, $file_path, $type);

		// Get desired dimensions
		$max_w = $this->sanitize_dimension(get_option('awc_max_width', 2300));
		$max_h = $this->sanitize_dimension(get_option('awc_max_height', 2300));
		$quality = (int) get_option('awc_quality', 95);

		// Resize if needed
		$size = $editor->get_size();
		if (empty($size['width']) || empty($size['height'])) {
			return $this->report_processing_failure($file, __('Cannot read image dimensions.', 'auto-webp-converter'));
		}
		if ($size['width'] > $max_w || $size['height'] > $max_h) {
			$this->log("Resizing image. Original: {$size['width']}x{$size['height']}. Max: {$max_w}x{$max_h}.");
			$resized = $editor->resize($max_w, $max_h, false);
			if (is_wp_error($resized)) {
				return $this->report_processing_failure($file, __('Resizing failed: ', 'auto-webp-converter') . $resized->get_error_message());
			}
			$size = $editor->get_size();
			if (empty($size['width']) || empty($size['height']) || $size['width'] > $max_w || $size['height'] > $max_h) {
				return $this->report_processing_failure($file, __('Resizing did not produce the requested dimensions.', 'auto-webp-converter'));
			}
		} else {
			$this->log("No resizing needed. Dimensions: {$size['width']}x{$size['height']} are within limits.");
		}

		// Make sure we set quality
		$quality_result = $editor->set_quality($quality);
		if (is_wp_error($quality_result)) {
			return $this->report_processing_failure($file, __('Cannot set image quality: ', 'auto-webp-converter') . $quality_result->get_error_message());
		}

		// Save as WebP
		$path_info = pathinfo($file_path);
		$new_filename = wp_unique_filename($path_info['dirname'], $path_info['filename'] . '.webp');
		$new_path = trailingslashit($path_info['dirname']) . $new_filename;

		$saved = $editor->save($new_path, 'image/webp');

		if (is_wp_error($saved)) {
			wp_delete_file($new_path);
			return $this->report_processing_failure($file, __('Cannot save WebP: ', 'auto-webp-converter') . $saved->get_error_message());
		}

		// Verify the actual output before accepting the upload or removing its source.
		$output_size = @getimagesize($new_path);
		if (!$output_size || $output_size['mime'] !== 'image/webp' || $output_size[0] > $max_w || $output_size[1] > $max_h) {
			wp_delete_file($new_path);
			return $this->report_processing_failure($file, __('The saved WebP is invalid or exceeds the configured dimensions.', 'auto-webp-converter'));
		}

		if ($output_size[0] !== (int) $size['width'] || $output_size[1] !== (int) $size['height']) {
			// A valid but differently sized image must never replace its source.
			wp_delete_file($new_path);
			$this->log('Keeping original: WebP dimensions differ from the editor output.');
			return $file;
		}

		$this->log("Successfully converted to WebP: " . basename($new_path));

		// Handle original files
		$delete_original = get_option('awc_delete_originals', 1);
		if ($delete_original) {
			wp_delete_file($file_path);
			$this->log("Deleted original file: " . basename($file_path));
		} else {
			// Rename original to _original (keep extension when present)
			$extension = isset($path_info['extension']) ? $path_info['extension'] : '';
			$original_basename = $path_info['filename'] . '_original' . ($extension !== '' ? '.' . $extension : '');
			$original_filename = wp_unique_filename($path_info['dirname'], $original_basename);
			$original_renamed = trailingslashit($path_info['dirname']) . $original_filename;

			global $wp_filesystem;
			if (empty($wp_filesystem)) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}

			if ($wp_filesystem && $wp_filesystem->move($file_path, $original_renamed)) {
				$this->log("Renamed original file to: " . basename($original_renamed));
			} else {
				$this->log("Failed to rename original file: " . basename($original_renamed));
			}
		}

		// Update return array to point to WebP. Rebuild URL from dirname to avoid
		// accidental substring matches if the old basename appears elsewhere in the URL.
		$file['file'] = $new_path;
		$file['url'] = trailingslashit(dirname($file['url'])) . $new_filename;
		$file['type'] = 'image/webp';

		return $file;
	}

	private function apply_exif_orientation($editor, $file_path, $mime_type)
	{
		if ($mime_type !== 'image/jpeg' && $mime_type !== 'image/jpg') {
			return;
		}

		$result = $editor->maybe_exif_rotate();
		if (is_wp_error($result)) {
			$this->log('EXIF orientation failed: ' . $result->get_error_message());
		}
	}

	/* -------------------------------------------------------------------------
	 * Bulk re-compression of the existing media library.
	 *
	 * Re-encodes existing JPEG/PNG files in-place: same path, same filename,
	 * same format and same pixel dimensions. Only the physical file size is
	 * reduced. The database, attachment metadata and generated sizes are never
	 * touched, so no links break.
	 * ---------------------------------------------------------------------- */

	private function bulk_compression_available()
	{
		if (class_exists('Imagick')) {
			return true;
		}
		return function_exists('imagecreatefromjpeg') && function_exists('imagejpeg');
	}

	public function render_bulk_section()
	{
		if (!current_user_can('manage_options')) {
			return;
		}

		$available = $this->bulk_compression_available();
		$imagick = class_exists('Imagick');
		$nonce = wp_create_nonce('awc_bulk');
		?>
		<p><?php esc_html_e('Recompress JPEG files in uploads without changing their format, dimensions or URLs. PNG and WebP files are skipped.', 'auto-webp-converter'); ?></p>
		<p><strong><?php esc_html_e('Only smaller results replace originals. Compression is lossy and irreversible. Back up the entire uploads folder first.', 'auto-webp-converter'); ?></strong></p>
		<?php if (!$available): ?>
				<div class="notice notice-error inline">
					<p><?php esc_html_e('Neither Imagick nor GD (with JPEG support) is available. Compression is disabled.', 'auto-webp-converter'); ?></p>
				</div>
			<?php else: ?>
				<div class="notice notice-<?php echo $imagick ? 'success' : 'warning'; ?> inline">
					<p>
						<?php if ($imagick): ?>
							<?php esc_html_e('ImageMagick preserves EXIF data, colour profiles and orientation.', 'auto-webp-converter'); ?>
						<?php else: ?>
							<?php esc_html_e('GD discards EXIF data. Photos that depend on EXIF orientation may appear rotated.', 'auto-webp-converter'); ?>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>

			<table class="form-table">
				<tr valign="top">
					<th scope="row"><label for="awc-bulk-quality"><?php esc_html_e('JPEG quality (1–100)', 'auto-webp-converter'); ?></label></th>
					<td>
						<input type="number" id="awc-bulk-quality" value="82" min="1" max="100" />
						<p class="description"><?php esc_html_e('Lower = smaller files. 80–82 is a good balance.', 'auto-webp-converter'); ?></p>
					</td>
				</tr>
				<tr valign="top">
					<th scope="row"><label for="awc-bulk-min-gain"><?php esc_html_e('Only overwrite if smaller by at least (%)', 'auto-webp-converter'); ?></label></th>
					<td><input type="number" id="awc-bulk-min-gain" value="5" min="0" max="90" /></td>
				</tr>
				<tr valign="top">
					<th scope="row"><label for="awc-bulk-min-kb"><?php esc_html_e('Skip files smaller than (KB)', 'auto-webp-converter'); ?></label></th>
					<td>
						<input type="number" id="awc-bulk-min-kb" value="50" min="0" max="100000" />
						<p class="description"><?php esc_html_e('Small thumbnails rarely shrink further.', 'auto-webp-converter'); ?></p>
					</td>
				</tr>
				<tr valign="top">
					<th scope="row"><label for="awc-bulk-subfolder"><?php esc_html_e('Limit to subfolder (optional)', 'auto-webp-converter'); ?></label></th>
					<td>
						<input type="text" id="awc-bulk-subfolder" value="" placeholder="<?php esc_attr_e('e.g. 2025 or 2025/06', 'auto-webp-converter'); ?>" class="regular-text" />
						<p class="description"><?php esc_html_e('Relative to the uploads folder. Leave empty to process the whole library.', 'auto-webp-converter'); ?></p>
					</td>
				</tr>
			</table>

			<p>
				<label><input type="checkbox" id="awc-bulk-confirm" /> <?php esc_html_e('I have a backup and understand this overwrites originals.', 'auto-webp-converter'); ?></label>
			</p>

			<p>
				<button type="button" class="button button-primary" id="awc-bulk-start" disabled><?php esc_html_e('Start compression', 'auto-webp-converter'); ?></button>
				<button type="button" class="button" id="awc-bulk-stop" disabled><?php esc_html_e('Stop', 'auto-webp-converter'); ?></button>
				<button type="button" class="button" id="awc-bulk-resume" style="display:none"><?php esc_html_e('Resume', 'auto-webp-converter'); ?></button>
			</p>

			<p role="status" id="awc-bulk-progress" style="font-weight:600;"></p>
			<pre role="log" id="awc-bulk-log" style="background:#1e1e1e;color:#d4d4d4;padding:12px;max-height:480px;overflow:auto;border-radius:4px;display:none;"></pre>

		<script>
		(function () {
			var ajaxurl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
			var nonce = <?php echo wp_json_encode($nonce); ?>;
			var available = <?php echo $available ? 'true' : 'false'; ?>;

			var startBtn = document.getElementById('awc-bulk-start');
			var stopBtn = document.getElementById('awc-bulk-stop');
			var confirmBox = document.getElementById('awc-bulk-confirm');
			var logEl = document.getElementById('awc-bulk-log');
			var progressEl = document.getElementById('awc-bulk-progress');

			var stopRequested = false;
			var resumeBtn = document.getElementById('awc-bulk-resume');
			var paused = null;
			resumeBtn.addEventListener('click', function () {
				if (!paused || !confirmBox.checked) return;
				var batch = paused;
				paused = null;
				resumeBtn.style.display = "none";
				stopRequested = false;
				setRunning(true);
				processBatch(batch.token, batch.offset, batch.opts);
			});
			var totals = { done: 0, compressed: 0, skipped: 0, errors: 0, savedBytes: 0, total: 0 };

			function fmtBytes(b) {
				if (b < 1024) return b + ' B';
				if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
				if (b < 1073741824) return (b / 1048576).toFixed(1) + ' MB';
				return (b / 1073741824).toFixed(2) + ' GB';
			}

			function log(line, color) {
				var span = document.createElement('span');
				if (color) span.style.color = color;
				span.textContent = line + '\n';
				logEl.appendChild(span);
				logEl.scrollTop = logEl.scrollHeight;
			}

			function logResult(symbol, file, url, detail, color) {
				var span = document.createElement('span');
				if (color) span.style.color = color;
				span.appendChild(document.createTextNode(symbol + ' '));
				if (url) {
					var a = document.createElement('a');
					a.href = url;
					a.target = '_blank';
					a.rel = 'noopener';
					a.textContent = file;
					a.style.color = 'inherit';
					a.style.textDecoration = 'underline';
					span.appendChild(a);
				} else {
					span.appendChild(document.createTextNode(file));
				}
				span.appendChild(document.createTextNode(detail + '\n'));
				logEl.appendChild(span);
				logEl.scrollTop = logEl.scrollHeight;
			}

			function updateProgress() {
				progressEl.textContent = totals.done + ' / ' + totals.total + <?php echo wp_json_encode(__(' processed – ', 'auto-webp-converter'), JSON_HEX_TAG); ?>
					+ totals.compressed + <?php echo wp_json_encode(__(' compressed, ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + totals.skipped + <?php echo wp_json_encode(__(' skipped, ', 'auto-webp-converter'), JSON_HEX_TAG); ?>
					+ totals.errors + <?php echo wp_json_encode(__(' errors – saved ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + fmtBytes(totals.savedBytes);
			}

			function setRunning(running) {
				startBtn.disabled = running || !confirmBox.checked || !available;
				stopBtn.disabled = !running;
				confirmBox.disabled = running;
			}

			confirmBox.addEventListener('change', function () {
				startBtn.disabled = !confirmBox.checked || !available;
				resumeBtn.disabled = !confirmBox.checked;
			});

			stopBtn.addEventListener('click', function () {
				stopRequested = true;
				stopBtn.disabled = true;
				log(<?php echo wp_json_encode(__('Stop requested – finishing current batch…', 'auto-webp-converter'), JSON_HEX_TAG); ?>, '#dcdcaa');
			});

			function post(action, params) {
				var body = new URLSearchParams();
				body.append('action', action);
				body.append('nonce', nonce);
				Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
				return fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
					.then(function (r) { return r.json(); });
			}

			function processBatch(token, offset, opts) {
				if (stopRequested) {
					paused = { token: token, offset: offset, opts: opts };
					resumeBtn.style.display = "inline-block";
					log(<?php echo wp_json_encode(__('Stopped at ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + totals.done + ' / ' + totals.total + '.', '#dcdcaa');
					setRunning(false);
					return;
				}
				post('awc_bulk_process', {
					token: token, offset: offset, batch: 4,
					quality: opts.quality, min_gain: opts.minGain
				}).then(function (res) {
					if (!res || !res.success) {
						log(<?php echo wp_json_encode(__('Error: ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + (res && res.data ? res.data : <?php echo wp_json_encode(__('unknown', 'auto-webp-converter'), JSON_HEX_TAG); ?>), '#f48771');
						setRunning(false);
						return;
					}
					res.data.results.forEach(function (r) {
						totals.done++;
						if (r.status === 'compressed') {
							totals.compressed++;
							totals.savedBytes += (r.old - r.new);
							var pct = r.old ? Math.round((1 - r.new / r.old) * 100) : 0;
							logResult('✓', r.file, r.url, '  ' + fmtBytes(r.old) + ' → ' + fmtBytes(r.new) + '  (−' + pct + '%)', '#9cdcfe');
						} else if (r.status === 'skipped') {
							totals.skipped++;
							logResult(<?php echo wp_json_encode(__('– skipped', 'auto-webp-converter'), JSON_HEX_TAG); ?>, r.file, r.url, '  (' + r.reason + ')', '#808080');
						} else {
							totals.errors++;
							logResult(<?php echo wp_json_encode(__('✗ error', 'auto-webp-converter'), JSON_HEX_TAG); ?>, r.file, r.url, '  (' + (r.reason || '') + ')', '#f48771');
						}
					});
					updateProgress();

					if (res.data.next >= totals.total) {
						log(<?php echo wp_json_encode(__('Done. Saved a total of ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + fmtBytes(totals.savedBytes) + '.', '#6a9955');
						setRunning(false);
						return;
					}
					processBatch(token, res.data.next, opts);
				}).catch(function (e) {
					log(<?php echo wp_json_encode(__('Network error: ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + e, '#f48771');
					setRunning(false);
				});
			}

			startBtn.addEventListener('click', function () {
				if (!confirmBox.checked) return;
				paused = null;
				resumeBtn.style.display = "none";
				stopRequested = false;
				totals = { done: 0, compressed: 0, skipped: 0, errors: 0, savedBytes: 0, total: 0 };
				logEl.style.display = 'block';
				logEl.textContent = '';
				progressEl.textContent = <?php echo wp_json_encode(__('Scanning files…', 'auto-webp-converter'), JSON_HEX_TAG); ?>;
				setRunning(true);

				var opts = {
					quality: document.getElementById('awc-bulk-quality').value,
					minGain: document.getElementById('awc-bulk-min-gain').value
				};

				post('awc_bulk_scan', {
					subfolder: document.getElementById('awc-bulk-subfolder').value,
					min_kb: document.getElementById('awc-bulk-min-kb').value
				}).then(function (res) {
					if (!res || !res.success) {
						log(<?php echo wp_json_encode(__('Scan failed: ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + (res && res.data ? res.data : <?php echo wp_json_encode(__('unknown', 'auto-webp-converter'), JSON_HEX_TAG); ?>), '#f48771');
						setRunning(false);
						return;
					}
					totals.total = res.data.total;
					if (totals.total === 0) {
						log(<?php echo wp_json_encode(__('No matching files found.', 'auto-webp-converter'), JSON_HEX_TAG); ?>, '#dcdcaa');
						setRunning(false);
						return;
					}
					log(<?php echo wp_json_encode(__('Found ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + totals.total + <?php echo wp_json_encode(__(' candidate files.', 'auto-webp-converter'), JSON_HEX_TAG); ?>, '#6a9955');
					updateProgress();
					processBatch(res.data.token, 0, opts);
				}).catch(function (e) {
					log(<?php echo wp_json_encode(__('Network error: ', 'auto-webp-converter'), JSON_HEX_TAG); ?> + e, '#f48771');
					setRunning(false);
				});
			});
		})();
		</script>
		<?php
	}

	public function ajax_bulk_scan()
	{
		check_ajax_referer('awc_bulk', 'nonce');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(__('forbidden', 'auto-webp-converter'), 403);
		}
		if (!$this->bulk_compression_available()) {
			wp_send_json_error(__('no image library available', 'auto-webp-converter'));
		}

		$uploads = wp_upload_dir();
		$base = wp_normalize_path(realpath($uploads['basedir']));
		if (!$base) {
			wp_send_json_error(__('uploads directory not found', 'auto-webp-converter'));
		}

		$root = $base;
		if (isset($_POST['subfolder']) && !is_string($_POST['subfolder'])) {
			wp_send_json_error(__('invalid subfolder', 'auto-webp-converter'));
		}
		$subfolder = isset($_POST['subfolder']) ? wp_unslash($_POST['subfolder']) : '';
		$subfolder = trim(str_replace('\\', '/', $subfolder), '/');
		if ($subfolder !== '') {
			if (strpos($subfolder, '..') !== false) {
				wp_send_json_error(__('invalid subfolder', 'auto-webp-converter'));
			}
			$candidate = wp_normalize_path(realpath($base . '/' . $subfolder));
			if (!$candidate || !is_dir($candidate) || ($candidate !== $base && strpos($candidate, $base . '/') !== 0)) {
				wp_send_json_error(__('subfolder not found inside uploads', 'auto-webp-converter'));
			}
			$root = $candidate;
		}

		$min_bytes = isset($_POST['min_kb']) ? max(0, (int) $_POST['min_kb']) * 1024 : 0;

		$list = array();
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
			);
			foreach ($it as $f) {
				if ($f->isLink() || !$f->isFile()) {
					continue;
				}
				$ext = strtolower($f->getExtension());
				// Only JPEG is re-compressed. PNG (lossless) and WebP are skipped
				// entirely, so they don't even appear in the list.
				if (!in_array($ext, array('jpg', 'jpeg'), true)) {
					continue;
				}
				if ($min_bytes > 0 && $f->getSize() < $min_bytes) {
					continue;
				}
				$list[] = wp_normalize_path($f->getPathname());
			}
		} catch (Exception $e) {
			$this->log('Bulk scan failed: ' . $e->getMessage());
			wp_send_json_error(__('Failed to scan the uploads directory.', 'auto-webp-converter'));
		}

		$token = wp_generate_password(12, false);
		set_transient('awc_bulk_' . get_current_user_id() . '_' . $token, $list, HOUR_IN_SECONDS);

		wp_send_json_success(array('token' => $token, 'total' => count($list)));
	}

	public function ajax_bulk_process()
	{
		check_ajax_referer('awc_bulk', 'nonce');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(__('forbidden', 'auto-webp-converter'), 403);
		}

		$token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
		$list = get_transient('awc_bulk_' . get_current_user_id() . '_' . $token);
		if (!is_array($list)) {
			wp_send_json_error(__('session expired, please start again', 'auto-webp-converter'));
		}

		$offset = isset($_POST['offset']) ? max(0, (int) $_POST['offset']) : 0;
		$batch = isset($_POST['batch']) ? min(20, max(1, (int) $_POST['batch'])) : 4;
		$quality = isset($_POST['quality']) ? max(1, min(100, (int) $_POST['quality'])) : 82;
		$min_gain = isset($_POST['min_gain']) ? max(0, min(90, (int) $_POST['min_gain'])) / 100 : 0.05;

		$uploads = wp_upload_dir();
		$base = wp_normalize_path(realpath($uploads['basedir']));
		$base_url = isset($uploads['baseurl']) ? $uploads['baseurl'] : '';

		$results = array();
		$slice = array_slice($list, $offset, $batch);
		foreach ($slice as $path) {
			$path = wp_normalize_path($path);

			// Hard guard: never touch anything outside the uploads directory,
			// regardless of what the stored list contains.
			if (!$base || strpos($path, $base . '/') !== 0 || wp_normalize_path((string) realpath($path)) !== $path) {
				$results[] = array('status' => 'error', 'reason' => __('outside uploads', 'auto-webp-converter'), 'file' => basename($path));
				continue;
			}

			$rel = ltrim(substr($path, strlen($base)), '/');
			$res = $this->compress_image_file($path, $quality, $min_gain);
			$res['file'] = $rel;
			if ($base_url !== '') {
				$res['url'] = trailingslashit($base_url) . $rel;
			}
			$results[] = $res;
		}

		wp_send_json_success(array(
			'results' => $results,
			'next' => $offset + count($slice),
		));
	}

	/**
	 * Re-encode a single JPEG/PNG in place at the given quality.
	 * Never changes format or pixel dimensions; only overwrites the original
	 * when the result is at least $min_gain smaller.
	 */
	private function compress_image_file($path, $quality, $min_gain)
	{
		$base = realpath(wp_upload_dir()['basedir']);
		$resolved = realpath($path);
		if (!$base || !$resolved || is_link($path)
			|| strpos(wp_normalize_path($resolved), trailingslashit(wp_normalize_path($base))) !== 0) {
			return array('status' => 'error', 'reason' => __('outside uploads or symbolic link', 'auto-webp-converter'));
		}
		// Keep lock files so competing processes always lock the same inode.
		$lock = @fopen(sys_get_temp_dir() . '/awc-' . hash('sha256', $resolved) . '.lock', 'c');
		if (!$lock) {
			return array('status' => 'error', 'reason' => __('cannot open lock', 'auto-webp-converter'));
		}
		try {
			if (!flock($lock, LOCK_EX | LOCK_NB)) {
				return array('status' => 'skipped', 'reason' => __('already being processed', 'auto-webp-converter'));
			}
			clearstatcache(true, $path);
			if (realpath($path) !== $resolved || is_link($path)) {
				return array('status' => 'error', 'reason' => __('source changed', 'auto-webp-converter'));
			}
			return $this->compress_locked_image($resolved, $quality, $min_gain);
		} finally {
			fclose($lock);
		}
	}

	private function compress_locked_image($path, $quality, $min_gain)
	{
		if (!is_file($path) || !is_writable($path)) {
			return array('status' => 'error', 'reason' => __('not writable', 'auto-webp-converter'));
		}

		$info = @getimagesize($path);
		if (!$info) {
			return array('status' => 'error', 'reason' => __('not an image', 'auto-webp-converter'));
		}
		$mime = $info['mime'];
		if ($mime === 'image/png') {
			// PNG is lossless; the quality setting does not apply and re-encoding
			// rarely shrinks it. Skip it outright instead of attempting a re-encode.
			return array('status' => 'skipped', 'reason' => __('png (lossless)', 'auto-webp-converter'));
		}
		if ($mime !== 'image/jpeg') {
			return array('status' => 'skipped', 'reason' => __('unsupported format', 'auto-webp-converter'));
		}

		$old_size = filesize($path);
		if ($this->exceeds_memory_budget($info)) {
			return array('status' => 'skipped', 'reason' => __('estimated memory exceeds server limit', 'auto-webp-converter'));
		}
		if (!class_exists('Imagick') && $this->has_color_profile($path, $mime)) {
			return array('status' => 'skipped', 'reason' => __('ICC profile requires ImageMagick', 'auto-webp-converter'));
		}
		if ($old_size === false || $old_size === 0) {
			return array('status' => 'error', 'reason' => __('unreadable', 'auto-webp-converter'));
		}

		$tmp = tempnam(dirname($path), '.awc-');
		if (!$tmp || realpath(dirname($tmp)) !== realpath(dirname($path))) {
			if ($tmp) { @unlink($tmp); }
			return array('status' => 'error', 'reason' => __('cannot create temporary file', 'auto-webp-converter'));
		}
		try {
			$ok = $this->reencode_image($path, $tmp, $mime, $quality);
			if (!$ok || !file_exists($tmp)) {
				@unlink($tmp);
				return array('status' => 'error', 'reason' => __('encode failed', 'auto-webp-converter'));
			}

			$new_size = filesize($tmp);

			// Guard: the re-encoded file must be a valid image of identical dimensions.
			$new_info = @getimagesize($tmp);
			if (!$new_info || $new_info[0] !== $info[0] || $new_info[1] !== $info[1]) {
				@unlink($tmp);
				return array('status' => 'error', 'reason' => __('dimension mismatch', 'auto-webp-converter'));
			}

			if ($new_size === false || $new_size <= 0 || $new_size >= $old_size * (1 - $min_gain)) {
				@unlink($tmp);
				return array('status' => 'skipped', 'reason' => __('no gain', 'auto-webp-converter'), 'old' => $old_size, 'new' => $new_size);
			}

			// Replace only a fully written and verified file on the same filesystem.
			$permissions = fileperms($path);
			if ($permissions === false || !@chmod($tmp, $permissions & 0777) || !@rename($tmp, $path)) {
				return array('status' => 'error', 'reason' => __('replacement failed', 'auto-webp-converter'));
			}
			clearstatcache(true, $path);
			return array('status' => 'compressed', 'old' => $old_size, 'new' => $new_size);
		} finally {
			if (is_file($tmp)) { @unlink($tmp); }
		}
	}

	private function reencode_image($src, $dst, $mime, $quality)
	{
		// Prefer Imagick: it preserves EXIF (dates, GPS), IPTC, XMP and the ICC
		// colour profile. When Imagick is available we use it exclusively and do
		// NOT silently fall back to GD for an individual file, because GD would
		// strip all of that metadata. A file Imagick can't handle is reported as
		// an error and left untouched instead.
		if (class_exists('Imagick')) {
			try {
				$im = new Imagick($src);
				if ($mime === 'image/jpeg') {
					$im->setImageFormat('jpeg');
					$im->setImageCompression(Imagick::COMPRESSION_JPEG);
					$im->setImageCompressionQuality($quality);
				} else {
					$im->setImageFormat('png');
					$im->setOption('png:compression-level', '9');
				}
				$result = $im->writeImage($dst);
				$im->clear();
				$im->destroy();
				return (bool) $result;
			} catch (Exception $e) {
				$this->log('Imagick re-encode failed for ' . basename($src) . ': ' . $e->getMessage());
				return false;
			}
		}

		// GD fallback. Only reached when Imagick is not installed at all. Note
		// that GD does not carry EXIF/IPTC/XMP, so metadata is not preserved here.
		if ($mime === 'image/jpeg') {
			if (!function_exists('imagecreatefromjpeg')) {
				return false;
			}
			$img = @imagecreatefromjpeg($src);
			if (!$img) {
				return false;
			}
			$result = imagejpeg($img, $dst, $quality);
			imagedestroy($img);
			return $result;
		}

		if (!function_exists('imagecreatefrompng')) {
			return false;
		}
		$img = @imagecreatefrompng($src);
		if (!$img) {
			return false;
		}
		imagealphablending($img, false);
		imagesavealpha($img, true);
		$result = imagepng($img, $dst, 9);
		imagedestroy($img);
		return $result;
	}

	/**
	 * Add settings link to plugins page
	 */
	public function add_settings_link($links)
	{
		if (!current_user_can('manage_options')) {
			return $links;
		}
		$settings_link = '<a href="' . esc_url(admin_url('options-general.php?page=auto-webp-converter')) . '">' . esc_html__('Settings') . '</a>';
		array_unshift($links, $settings_link);
		return $links;
	}

}

new Auto_WebP_Converter();
