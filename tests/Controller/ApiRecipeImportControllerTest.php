<?php

namespace App\Tests\Controller;

use App\Entity\Recipe;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ApiRecipeImportControllerTest extends WebTestCase
{
	public function testImportPersistsRecipeThumbnail(): void
	{
		$client = static::createClient();
		$client->jsonRequest('POST', '/api/recipes/import', [
			'recipe' => [
				'title' => 'Recette avec image',
				'image' => ['url' => 'https://images.example/recette.jpg'],
				'ingredients' => [[
					'name' => 'Farine',
					'quantity' => '100',
					'unit' => 'g',
				]],
				'steps' => [[
					'text' => 'Mélanger.',
				]],
			],
		]);

		self::assertResponseStatusCodeSame(201);
		$data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$recipe = $entityManager->getRepository(Recipe::class)->find($data['id']);
		self::assertInstanceOf(Recipe::class, $recipe);
		self::assertSame('https://images.example/recette.jpg', $recipe->getImagePath());
		self::assertSame(50, $recipe->getImagePositionX());
		self::assertSame(50, $recipe->getImagePositionY());
		self::assertSame(1.0, $recipe->getImageZoom());

		$entityManager->remove($recipe);
		$entityManager->flush();
	}

	public function testImportParsesHourAndMinuteDuration(): void
	{
		$client = static::createClient();
		$client->jsonRequest('POST', '/api/recipes/import', [
			'recipe' => [
				'title' => 'Recette avec durée',
				'ingredients' => [['name' => 'Farine', 'quantity' => '100', 'unit' => 'g']],
				'steps' => [['text' => 'Mélanger.']],
				'times' => ['details' => [['label' => 'Préparation', 'value' => '1 h 30']]],
			],
		]);

		self::assertResponseStatusCodeSame(201);
		$data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$recipe = $entityManager->getRepository(Recipe::class)->find($data['id']);
		self::assertSame(90, $recipe->getPrepTimeMinutes());

		$entityManager->remove($recipe);
		$entityManager->flush();
	}

	public function testImportReadsFractionalAmount(): void
	{
		$client = static::createClient();
		$client->jsonRequest('POST', '/api/recipes/import', [
			'recipe' => [
				'title' => 'Recette avec fraction',
				'ingredients' => [['name' => 'Beurre', 'quantity' => '1 1/2', 'unit' => 'cuillère']],
				'steps' => [['text' => 'Fondre.']],
			],
		]);

		self::assertResponseStatusCodeSame(201);
		$data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$recipe = $entityManager->getRepository(Recipe::class)->find($data['id']);
		self::assertSame('1.50', $recipe->getIngredients()->first()->getAmount());

		$entityManager->remove($recipe);
		$entityManager->flush();
	}

	public function testImportReusesUtensilListedTwice(): void
	{
		$client = static::createClient();
		$client->jsonRequest('POST', '/api/recipes/import', [
			'recipe' => [
				'title' => 'Recette avec doublon',
				'ingredients' => [['name' => 'Farine', 'quantity' => '100', 'unit' => 'g']],
				'steps' => [['text' => 'Cuire.']],
				'utensils' => [['name' => 'Four'], ['name' => 'four']],
			],
		]);

		self::assertResponseStatusCodeSame(201);
		$data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$recipe = $entityManager->getRepository(Recipe::class)->find($data['id']);
		self::assertCount(1, $recipe->getUtensils());

		$entityManager->remove($recipe);
		$entityManager->flush();
	}
}
