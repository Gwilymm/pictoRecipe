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

	public function testImportLeadsToPrefilledFormThatCanBeSaved(): void
	{
		$client = static::createClient();
		$client->jsonRequest('POST', '/api/recipes/import', [
			'recipe' => [
				'title' => 'Recette à compléter',
				'description' => 'Source : https://example.org/recette',
				'image' => 'https://images.example/recette.jpg',
				// Quantité vide : cas des mesures sans nombre (« une pincée »)
				'ingredients' => [['name' => 'Sel (pincée)', 'quantity' => '', 'unit' => '']],
				'steps' => [['text' => 'Mélanger.']],
			],
		]);
		$data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame('/recipe/' . $data['id'] . '/edit?imported=1', $data['url']);

		$crawler = $client->request('GET', $data['url']);
		self::assertResponseIsSuccessful();
		self::assertSelectorTextContains('h1', 'Compléter la recette importée');
		self::assertInputValueSame('recipe[title]', 'Recette à compléter');
		self::assertSelectorTextContains('textarea[name="recipe[description]"]', 'Source : https://example.org/recette');
		self::assertInputValueSame('recipe[ingredients][0][name]', 'Sel (pincée)');

		$client->submit($crawler->selectButton('Enregistrer la recette')->first()->form());
		self::assertResponseRedirects('/recipe/' . $data['id'] . '/preview');

		$entityManager = static::getContainer()->get(EntityManagerInterface::class);
		$recipe = $entityManager->getRepository(Recipe::class)->find($data['id']);
		self::assertSame('https://images.example/recette.jpg', $recipe->getImagePath());
		self::assertCount(1, $recipe->getSteps());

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
}
