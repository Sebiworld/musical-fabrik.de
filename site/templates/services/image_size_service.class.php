<?php
namespace ProcessWire;

/**
 * Image sizes that a client can request from the file endpoint (`file/{id}`).
 *
 * AppApiFile creates every requested size of an image and keeps it as a file.
 * This service leaves a fixed number of sizes per image: the widths of WIDTHS
 * and the height HEIGHT, each in the format of the original and as WebP, plus
 * the WebP copy of the original. Images are never scaled up (AppApiFile), so
 * small images have fewer sizes.
 *
 * Only for requests: sizes that templates and services create themselves
 * (page cards, SEO image) are not affected.
 */
class ImageSizeService extends TwackComponent {
	/**
	 * Possible widths in pixels, ascending. A width in between gets the next
	 * larger one, so the image is never narrower than requested.
	 */
	const WIDTHS = [120, 200, 300, 400, 500, 600, 800, 1000, 1200, 1600, 1920, 2400, 3200, 3840];

	/**
	 * Possible height in pixels (preview images of galleries).
	 */
	const HEIGHT = 300;

	/**
	 * Size parameters of AppApiFile. It reads them in the same way.
	 */
	const PARAMETERS = ['width', 'height', 'maxwidth', 'maxheight', 'cropx', 'cropy'];

	/**
	 * Replaces the requested width of an image by a possible one. For
	 * AppApiFile::isFileAccessible(), so before a file is created. Requests
	 * without a size and requests for other files stay as they are.
	 * @param Page $page page that holds the requested file
	 * @return void
	 * @throws BadRequestException if the size is not possible
	 */
	public function limitRequestedSize(Page $page) {
		$input = $this->wire('input');
		$sizes = [];
		foreach (self::PARAMETERS as $name) {
			$sizes[$name] = (int) $input->get($name, 'intUnsigned', 0);
		}
		$sizes = array_filter($sizes);
		if (empty($sizes)) {
			return;
		}

		$filename = $input->get('file', 'filename');
		if (!is_string($filename) || $filename === '' || !($page->filesManager->getFile($filename) instanceof Pageimage)) {
			return;
		}

		$width = isset($sizes['width']) ? $this->getPossibleWidth($sizes['width']) : 0;
		$isWidth = array_keys($sizes) === ['width'] && $width > 0;
		if (!$isWidth && $sizes !== ['height' => self::HEIGHT]) {
			throw new BadRequestException('Image size not available.');
		}
		if ($isWidth) {
			$input->get->set('width', $width);
		}
	}

	/**
	 * The smallest possible width that is not below the given one.
	 * @param int $width
	 * @return int 0 if the width is above the largest one
	 */
	public function getPossibleWidth(int $width) {
		foreach (self::WIDTHS as $possibleWidth) {
			if ($width <= $possibleWidth) {
				return $possibleWidth;
			}
		}

		return 0;
	}
}
