<?php

namespace App\Service;

use App\Entity\Recipe;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * PDF cache of recipes. Two locks: one per recipe (a double click waits for the first PDF)
 * and one for all of Chromium (one browser at a time, so many recipes cannot exhaust memory).
 */
final class RecipePdfCache
{
	private const GENERATION_TIMEOUT_SECONDS = 120;
	private const LOCK_WAIT_SECONDS = 25;

	public function __construct(
		private readonly PdfGenerator $generator,
		private readonly LoggerInterface $logger,
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
	) {}

	/**
	 * @return string|null path of an up-to-date PDF, or null when another PDF is being generated (retry later)
	 */
	public function path(Recipe $recipe, string $html): ?string
	{
		@set_time_limit(self::GENERATION_TIMEOUT_SECONDS);

		$cachePath = $this->projectDir . '/public/cache/pdf/' . $recipe->getId() . '.pdf';
		// The template file is part of the hash so that layout-only changes invalidate cached PDFs
		$hash = sha1($html . '|' . (sha1_file($this->projectDir . '/templates/recipe/pdf.html.twig') ?: ''));
		$context = ['recipe_id' => $recipe->getId()];

		if ($this->isFresh($cachePath, $hash, $recipe)) {
			$this->logger->info('recipe.pdf.cache_hit', $context);

			return $cachePath;
		}

		$lockDir = $this->projectDir . '/var/lock/pdf';
		if (!is_dir($lockDir) && !mkdir($lockDir, 0775, true) && !is_dir($lockDir)) {
			throw new \RuntimeException('Impossible de créer le dossier des verrous PDF.');
		}

		// Same recipe already being generated: wait for its result instead of starting a second Chromium
		$recipeLock = $this->lock($lockDir . '/' . $recipe->getId() . '.lock');
		$waitStart = microtime(true);
		while ($recipeLock === null) {
			if (microtime(true) - $waitStart >= self::LOCK_WAIT_SECONDS) {
				$this->logger->warning('recipe.pdf.lock_busy', $context);

				return null;
			}
			usleep(250000);
			if ($this->isFresh($cachePath, $hash, $recipe)) {
				return $cachePath;
			}
			$recipeLock = $this->lock($lockDir . '/' . $recipe->getId() . '.lock');
		}

		try {
			if ($this->isFresh($cachePath, $hash, $recipe)) {
				return $cachePath;
			}

			// Another recipe is being generated: do not queue, the caller answers "retry later"
			$chromiumLock = $this->lock($lockDir . '/chromium.lock');
			if ($chromiumLock === null) {
				$this->logger->warning('recipe.pdf.chromium_busy', $context);

				return null;
			}

			try {
				$start = microtime(true);
				$pdf = $this->generator->generateFromHtml($html, $this->projectDir . '/public', self::GENERATION_TIMEOUT_SECONDS);
				$this->write($cachePath, $pdf, $hash);
				$this->logger->info('recipe.pdf.generated', $context + [
					'duration_ms' => round((microtime(true) - $start) * 1000, 1),
					'pdf_bytes' => strlen($pdf),
				]);
			} finally {
				fclose($chromiumLock);
			}

			return $cachePath;
		} finally {
			fclose($recipeLock);
		}
	}

	private function isFresh(string $cachePath, string $hash, Recipe $recipe): bool
	{
		if (!is_readable($cachePath)) {
			return false;
		}

		$cacheMTime = filemtime($cachePath);
		$updatedAt = $recipe->getUpdatedAt();
		$storedHash = is_readable($cachePath . '.sha1') ? trim((string) @file_get_contents($cachePath . '.sha1')) : '';

		$mtimeFresh = $cacheMTime !== false && (!$updatedAt instanceof \DateTimeInterface || $cacheMTime > $updatedAt->getTimestamp());

		return $mtimeFresh && $storedHash !== '' && hash_equals($storedHash, $hash);
	}

	private function write(string $cachePath, string $pdf, string $hash): void
	{
		$dir = dirname($cachePath);
		if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
			throw new \RuntimeException('Impossible de créer le dossier du cache PDF.');
		}

		// Write then rename: a reader never sees a half-written PDF
		$tmp = $cachePath . '.' . bin2hex(random_bytes(6)) . '.tmp';
		if (@file_put_contents($tmp, $pdf, LOCK_EX) === false || !@rename($tmp, $cachePath)) {
			@unlink($tmp);
			throw new \RuntimeException("Impossible d'écrire le cache PDF.");
		}
		@file_put_contents($cachePath . '.sha1', $hash, LOCK_EX);
	}

	/**
	 * @return resource|null the locked file, or null when someone else holds the lock; closing it releases the lock
	 */
	private function lock(string $path)
	{
		$handle = @fopen($path, 'c');
		if ($handle === false) {
			throw new \RuntimeException('Impossible de créer le verrou de génération PDF.');
		}
		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);

			return null;
		}

		return $handle;
	}
}
