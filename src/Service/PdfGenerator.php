<?php

namespace App\Service;

use App\Service\ImageHosts;
use Spatie\Browsershot\Browsershot;

class PdfGenerator
{
	/**
	 * Inlines local src="/..." images as base64 data URIs, only for files inside $projectPublicDir.
	 */
	public function inlineLocalImages(string $html, string $projectPublicDir): string
	{
		$html = preg_replace_callback(
			'/src=(?:"|\')(?P<url>(?:https?:\/\/127\.0\.0\.1)?\/[^"\']+)(?:"|\')/i',
			function ($m) use ($projectPublicDir) {
				$url = $m['url'];

				// strip host if present
				if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
					$parsed = parse_url($url);
					$path = $parsed['path'] ?? $url;
				} else {
					$path = $url;
				}

				$file = realpath(rtrim($projectPublicDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($path, '/'));
				// Refuse any path that leaves public/, e.g. src="/../../.env"
				if ($file === false || !str_starts_with($file, realpath($projectPublicDir) . DIRECTORY_SEPARATOR)) {
					return $m[0];
				}
				if (!file_exists($file) || !is_readable($file)) {
					return $m[0]; // leave original if file not found
				}

				$data = @file_get_contents($file);
				if ($data === false) {
					return $m[0];
				}

				$finfo = new \finfo(FILEINFO_MIME_TYPE);
				$mime = $finfo->file($file) ?: 'application/octet-stream';
				$b64 = base64_encode($data);

				return 'src="data:' . $mime . ';base64,' . $b64 . '"';
			},
			$html
		);
		// Chromium would fetch any external image URL the user typed; keep only the known image hosts
		return preg_replace_callback(
			'/src="(https?:\/\/[^"]+)"/i',
			fn ($m) => ImageHosts::isAllowed((string) parse_url($m[1], PHP_URL_HOST)) ? $m[0] : 'src=""',
			$html
		);
	}

	public function generateFromHtml(string $html, ?string $projectPublicDir = null, int $timeoutSeconds = 120): string
	{
		// If a project public dir is provided, inline local image files as base64 data URIs
		if ($projectPublicDir) {
			$html = $this->inlineLocalImages($html, $projectPublicDir);
		}

		return Browsershot::html($html)
			->setOption('landscape', false)
			->format('A4')
			->timeout($timeoutSeconds)
			->margins(5, 5, 5, 5)
			->showBackground()
			->waitUntilNetworkIdle()
			->setOption(
				'args',
				[
					'--no-sandbox',
					'--disable-setuid-sandbox',
				]
			)
			->pdf();
	}
}
