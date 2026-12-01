<?php

namespace App\Tests\Service;

use App\Service\PdfGenerator;
use PHPUnit\Framework\TestCase;

final class PdfGeneratorTest extends TestCase
{
	private string $root;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir() . '/pdfgen-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/public/uploads', 0777, true);
	}

	protected function tearDown(): void
	{
		foreach (['public/uploads/a.png', 'secret.txt'] as $file) {
			@unlink($this->root . '/' . $file);
		}
		@rmdir($this->root . '/public/uploads');
		@rmdir($this->root . '/public');
		@rmdir($this->root);
	}

	public function testInlinesImageInsidePublicDir(): void
	{
		file_put_contents($this->root . '/public/uploads/a.png', 'PNGDATA');

		$html = (new PdfGenerator())->inlineLocalImages('<img src="/uploads/a.png">', $this->root . '/public');

		self::assertStringContainsString('src="data:', $html);
	}

	public function testDoesNotReadFilesOutsidePublicDir(): void
	{
		file_put_contents($this->root . '/secret.txt', 'SECRET');
		$html = '<img src="/../secret.txt">';

		self::assertSame($html, (new PdfGenerator())->inlineLocalImages($html, $this->root . '/public'));
	}

	public function testKeepsOnlyKnownExternalImageHosts(): void
	{
		$html = (new PdfGenerator())->inlineLocalImages(
			'<img src="https://evil.example/x.png"><img src="https://static.arasaac.org/a.png">',
			$this->root . '/public'
		);

		self::assertSame('<img src=""><img src="https://static.arasaac.org/a.png">', $html);
	}
}
