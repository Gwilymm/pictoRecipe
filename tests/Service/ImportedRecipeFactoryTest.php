<?php

namespace App\Tests\Service;

use App\Repository\UtensilRepository;
use App\Service\ImportedRecipeFactory;
use PHPUnit\Framework\TestCase;

final class ImportedRecipeFactoryTest extends TestCase
{
	public function testFractionalAmountIsReadInFull(): void
	{
		$factory = new ImportedRecipeFactory($this->createStub(UtensilRepository::class));

		$recipe = $factory->create([
			'title' => 'Crêpes',
			'ingredients' => [['name' => 'Beurre', 'quantity' => '1 1/2', 'unit' => 'cuillère']],
			'steps' => [['text' => 'Fondre.']],
		]);

		self::assertSame('1.50', $recipe->getIngredients()->first()->getAmount());
	}
}
