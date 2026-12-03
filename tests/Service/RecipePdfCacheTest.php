<?php

namespace App\Tests\Service;

use App\Entity\Recipe;
use App\Service\PdfGenerator;
use App\Service\RecipePdfCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RecipePdfCacheTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/pdfcache-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/templates/recipe', 0777, true);
		file_put_contents($this->root . '/templates/recipe/pdf.html.twig', 'tpl');
	}

	protected function tearDown(): void
	{
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($this->root);
	}

	private function recipe(int $id): Recipe
	{
		$recipe = new Recipe();
		(new \ReflectionProperty(Recipe::class, 'id'))->setValue($recipe, $id);

		return $recipe;
	}

	public function testGeneratesOnceThenServesTheCache(): void
	{
		$generator = $this->createMock(PdfGenerator::class);
		$generator->expects($this->once())->method('generateFromHtml')->willReturn('%PDF');
		$cache = new RecipePdfCache($generator, new NullLogger(), $this->root);

		$first = $cache->path($this->recipe(1), '<html>a</html>');
		$second = $cache->path($this->recipe(1), '<html>a</html>');

		self::assertSame($first, $second);
		self::assertSame('%PDF', file_get_contents($first));
	}

	public function testChangedHtmlRegeneratesThePdf(): void
	{
		$generator = $this->createMock(PdfGenerator::class);
		$generator->expects($this->exactly(2))->method('generateFromHtml')->willReturn('%PDF');
		$cache = new RecipePdfCache($generator, new NullLogger(), $this->root);

		$cache->path($this->recipe(1), '<html>a</html>');
		$cache->path($this->recipe(1), '<html>b</html>');
	}

	public function testReturnsNullWhileAnotherRecipeIsBeingGenerated(): void
	{
		mkdir($this->root . '/var/lock/pdf', 0777, true);
		$busy = fopen($this->root . '/var/lock/pdf/chromium.lock', 'c');
		flock($busy, LOCK_EX);

		$generator = $this->createMock(PdfGenerator::class);
		$generator->expects($this->never())->method('generateFromHtml');

		try {
			self::assertNull((new RecipePdfCache($generator, new NullLogger(), $this->root))->path($this->recipe(2), '<html>c</html>'));
		} finally {
			fclose($busy);
		}
	}
}
