<?php

namespace App\Tests\Controller;

use App\Controller\PictogramController;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class PictogramControllerDeleteFilesTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/picto-del-' . bin2hex(random_bytes(4));
		mkdir($this->dir . '/thumbs', 0777, true);
		touch($this->dir . '/a.png');
		touch($this->dir . '/thumbs/a.png');
	}

	protected function tearDown(): void
	{
		@unlink($this->dir . '/a.png');
		@unlink($this->dir . '/thumbs/a.png');
		@rmdir($this->dir . '/thumbs');
		@rmdir($this->dir);
	}

	private function remove(mixed $stillUsed): void
	{
		$connection = $this->createMock(Connection::class);
		$connection->method('fetchOne')->willReturn($stillUsed);
		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getConnection')->willReturn($connection);

		$controller = (new \ReflectionClass(PictogramController::class))->newInstanceWithoutConstructor();
		$parameters = new ParameterBag(['pictogram_directory' => $this->dir]);
		$controller->setContainer(new ServiceLocator(['parameter_bag' => static fn () => $parameters]));
		(new \ReflectionMethod($controller, 'removePictogramFiles'))->invoke($controller, 'uploads/pictograms/a.png', $em);
	}

	public function testFilesAreRemovedWhenNoRecipeUsesThem(): void
	{
		$this->remove(false);

		self::assertFileDoesNotExist($this->dir . '/a.png');
		self::assertFileDoesNotExist($this->dir . '/thumbs/a.png');
	}

	public function testFilesAreKeptWhenARecipeStillUsesThem(): void
	{
		$this->remove('1');

		self::assertFileExists($this->dir . '/a.png');
		self::assertFileExists($this->dir . '/thumbs/a.png');
	}
}
