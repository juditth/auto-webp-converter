<?php
defined('ABSPATH') || exit;

class AWC_Color_Editor extends WP_Image_Editor_Imagick
{
	// Transform before WordPress resizes the pixels or strips metadata.
	public function prepare_colors($expect_profile)
	{
		if ($this->image->getNumberImages() !== 1) {
			return false;
		}
		if (!$this->image->getImageProfiles('icc', false)) {
			return !$expect_profile;
		}
		$srgb = file_get_contents(__DIR__ . '/srgb.icc');
		return $srgb && $this->image->profileImage('icc', $srgb);
	}
}
