<?php

namespace App\Service;

/** Hosts we fetch images from: the host itself or any subdomain of one of these. */
final class ImageHosts
{
	private const DOMAINS = [
		'afcdn.com',
		'marmiton.org',
		'papillesetpupilles.fr',
		'wikimedia.org',
		'openfoodfacts.org',
		'arasaac.org',
	];

	public static function isAllowed(?string $host): bool
	{
		if ($host === null || $host === '') {
			return false;
		}

		$host = strtolower($host);
		foreach (self::DOMAINS as $domain) {
			if ($host === $domain || str_ends_with($host, '.' . $domain)) {
				return true;
			}
		}

		return false;
	}
}
