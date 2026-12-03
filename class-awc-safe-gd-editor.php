<?php
defined('ABSPATH') || exit;

class AWC_Safe_GD_Editor extends WP_Image_Editor_GD
{
	public function load()
	{
		$size = @getimagesize($this->file);
		if ($size && Auto_WebP_Converter::has_color_profile($this->file, $size['mime'])) {
			return new WP_Error('awc_color_profile', 'This image contains an ICC colour profile. ImageMagick is required to resize it without losing colour information.');
		}
		return parent::load();
	}
}
