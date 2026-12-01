<?php

namespace App\Tests\Service;

use App\Service\RecipeTranslator;
use App\Service\TheMealDbService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TheMealDbServiceTest extends TestCase
{
    public function testRecipeIsNormalizedForImport(): void
    {
        $recipe = $this->service([
            'strMeal' => 'Penne',
            'strMealThumb' => 'https://www.themealdb.com/images/penne.jpg',
            'strInstructions' => "STEP 1\r\nBoil water.\r\n\r\n2.\r\nServe.",
            'strIngredient1' => 'olive oil', 'strMeasure1' => '1/4 cup',
            'strIngredient2' => 'basil', 'strMeasure2' => '1 1/2 tbs',
            'strIngredient3' => 'salt', 'strMeasure3' => 'pinch',
            'strIngredient4' => 'garlic', 'strMeasure4' => '2-3 cloves',
            'strIngredient5' => 'eggs', 'strMeasure5' => '½',
            'strIngredient6' => '', 'strMeasure6' => ' ',
        ])->fetchRecipe('https://www.themealdb.com/meal/52771-spicy-arrabiata-penne-recipe');

        self::assertSame('FR Penne', $recipe['title']);
        // Sans site d'origine exploitable, la fiche TheMealDB sert de source.
        self::assertSame('Source : https://www.themealdb.com/meal/52771', $recipe['description']);
        self::assertSame([['text' => 'FR Boil water.'], ['text' => 'FR Serve.']], $recipe['steps']);
        self::assertSame([
            ['quantity' => '0,25', 'unit' => 'tasse', 'name' => 'FR olive oil'],
            ['quantity' => '1,5', 'unit' => 'c. à soupe', 'name' => 'FR basil'],
            ['quantity' => '', 'unit' => '', 'name' => 'FR salt (pincée)'],
            ['quantity' => '', 'unit' => '', 'name' => 'FR garlic (2-3 gousses)'],
            ['quantity' => '0,5', 'unit' => '', 'name' => 'FR eggs'],
        ], $recipe['ingredients']);
    }

    public function testSearchTranslatesQueryAndMergesNameAndIngredientMatches(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requested): MockResponse {
            if ($method === 'POST') {
                $body = json_decode($options['body'], true);

                return new MockResponse(json_encode(['translatedText' => array_map(static fn (string $t): string => "{$body['target']} $t", $body['q'])]));
            }
            $requested[] = urldecode(substr($url, strrpos($url, '/') + 1));
            $ids = match (true) {
                str_contains($url, 'search.php') => [1, 2],
                str_contains($url, 'filter.php?i=') => [2, 3],
                default => [3, 1, 9],
            };

            return new MockResponse(json_encode(['meals' => array_map(static fn (int $id): array => ['idMeal' => (string) $id, 'strMeal' => "Meal $id"], $ids)]));
        });
        $service = new TheMealDbService($client, new RecipeTranslator($client, 'http://translate'));

        self::assertSame(['fr Meal 1', 'fr Meal 2', 'fr Meal 3'], array_column($service->search('poulet'), 'title'));
        self::assertSame(['search.php?s=en poulet', 'filter.php?i=en poulet'], $requested);

        $vegan = $service->search('Porc', 'Vegan');
        self::assertSame(['https://www.themealdb.com/meal/1', 'https://www.themealdb.com/meal/3'], array_column($vegan, 'url'));
        self::assertContains('search.php?s=pork', $requested);

        self::assertCount(3, $service->search('', 'Vegan'));
    }

    public function testSearchWithoutMatchReturnsEmptyList(): void
    {
        self::assertSame([], $this->service(null)->search('introuvable'));
    }

    public function testDescriptionLinksToOriginalSite(): void
    {
        $recipe = $this->service(['strMeal' => 'Penne', 'strSource' => 'https://example.org/penne'])
            ->fetchRecipe('https://www.themealdb.com/meal/52771');

        self::assertSame('Source : https://example.org/penne', $recipe['description']);
    }

    public function testUnknownRecipeReturnsNull(): void
    {
        self::assertNull($this->service(null)->fetchRecipe('https://themealdb.com/meal/1'));
    }

    #[DataProvider('invalidUrls')]
    public function testForeignUrlsAreRejected(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service(null)->fetchRecipe($url);
    }

    public static function invalidUrls(): iterable
    {
        yield ['https://evil.example/meal/52771'];
        yield ['https://themealdb.com.evil.example/meal/52771'];
        yield ['https://www.themealdb.com/meal/abc'];
    }

    private function service(?array $meal): TheMealDbService
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use ($meal): MockResponse {
            if ($method === 'GET') {
                return new MockResponse(json_encode(['meals' => $meal === null ? null : [$meal]]));
            }
            $texts = json_decode($options['body'], true)['q'];

            return new MockResponse(json_encode(['translatedText' => array_map(static fn (string $t): string => "FR $t", $texts)]));
        });

        return new TheMealDbService($client, new RecipeTranslator($client, 'http://translate'));
    }
}
