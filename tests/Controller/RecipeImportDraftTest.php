<?php

namespace App\Tests\Controller;

use App\Entity\Recipe;
use App\Entity\Utensil;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RecipeImportDraftTest extends WebTestCase
{
	private const TITLE = 'Brouillon importé (test)';
	private const UTENSILS = ['Maryse du test', 'Louche du test'];

	private KernelBrowser $client;

	protected function setUp(): void
	{
		$this->client = static::createClient();
		$this->clean();
	}

	protected function tearDown(): void
	{
		$this->clean();
		parent::tearDown();
	}

	public function testNothingIsSavedBeforeTheFormIsValidated(): void
	{
		$crawler = $this->openDraft();

		self::assertResponseIsSuccessful();
		self::assertSelectorTextContains('h1', 'Compléter la recette importée');
		self::assertSelectorTextContains('dialog', 'Êtes-vous sûr de vouloir perdre tout votre travail');
		self::assertInputValueSame('recipe[title]', self::TITLE);
		self::assertSelectorTextContains('textarea[name="recipe[description]"]', 'Source : https://example.org/recette');
		self::assertInputValueSame('recipe[ingredients][0][name]', 'Sel (pincée)');
		self::assertCount(2, $crawler->filter('input[name="recipe[utensils][]"][checked]'));
		self::assertNull($this->savedRecipe());
		self::assertSame(0, $this->utensilCount());
	}

	public function testValidatingSavesRecipeWithOnlyTheCheckedUtensils(): void
	{
		$form = $this->openDraft()->selectButton('Enregistrer la recette')->first()->form();
		$form['recipe[utensils]'][1]->untick();
		$this->client->submit($form);

		$recipe = $this->savedRecipe();
		self::assertNotNull($recipe);
		self::assertResponseRedirects('/recipe/' . $recipe->getId() . '/preview');
		self::assertSame('https://images.example/recette.jpg', $recipe->getImagePath());
		self::assertSame(90, $recipe->getPrepTimeMinutes());
		self::assertSame('0.25', $recipe->getIngredients()->last()->getAmount());
		self::assertCount(1, $recipe->getSteps());
		self::assertSame([self::UTENSILS[0]], $recipe->getUtensils()->map(static fn (Utensil $u): string => $u->getName())->getValues());
		self::assertSame(1, $this->utensilCount());
	}

	public function testInvalidSubmissionKeepsTheDraft(): void
	{
		$form = $this->openDraft()->selectButton('Enregistrer la recette')->first()->form();
		$form['recipe[title]'] = '';
		$form['recipe[ingredients][0][amount]'] = '';
		$crawler = $this->client->submit($form);

		self::assertCount(1, $crawler->filter('input[name="import_payload"]'));
		self::assertCount(2, $crawler->filter('input[name="recipe[utensils][]"][checked]'));
		self::assertSame(0, $this->utensilCount());
	}

	public function testIncompletePayloadGoesBackToImportPage(): void
	{
		$this->client->request('POST', '/recipe/new', ['import_payload' => '{"title":"Sans contenu"}']);

		self::assertResponseRedirects('/recipe/import');
	}

	private function openDraft(): \Symfony\Component\DomCrawler\Crawler
	{
		return $this->client->request('POST', '/recipe/new', ['import_payload' => json_encode([
			'title' => self::TITLE,
			'description' => 'Source : https://example.org/recette',
			'image' => ['url' => 'https://images.example/recette.jpg'],
			'times' => ['details' => [['label' => 'Préparation', 'value' => '1 h 30']]],
			// Quantité vide : cas des mesures sans nombre (« une pincée »)
			'ingredients' => [['name' => 'Sel (pincée)', 'quantity' => ''], ['name' => 'Huile', 'quantity' => '0,25', 'unit' => 'tasse']],
			'steps' => [['text' => 'Mélanger.']],
			'utensils' => array_map(static fn (string $name): array => ['name' => $name], self::UTENSILS),
		])]);
	}

	private function entityManager(): EntityManagerInterface
	{
		return static::getContainer()->get(EntityManagerInterface::class);
	}

	private function savedRecipe(): ?Recipe
	{
		return $this->entityManager()->getRepository(Recipe::class)->findOneBy(['title' => self::TITLE]);
	}

	private function utensilCount(): int
	{
		return $this->entityManager()->getRepository(Utensil::class)->count(['name' => self::UTENSILS]);
	}

	private function clean(): void
	{
		$entityManager = $this->entityManager();
		foreach ($entityManager->getRepository(Recipe::class)->findBy(['title' => self::TITLE]) as $recipe) {
			$entityManager->remove($recipe);
		}
		$entityManager->flush();
		foreach ($entityManager->getRepository(Utensil::class)->findBy(['name' => self::UTENSILS]) as $utensil) {
			$entityManager->remove($utensil);
		}
		$entityManager->flush();
	}
}
