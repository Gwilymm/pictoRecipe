<?php

namespace App\Tests\Service;

use App\Service\RecipeTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RecipeTranslatorTest extends TestCase
{
    /** @var list<list<string>> Textes envoyés au moteur, un élément par appel. */
    private array $sent = [];

    public function testMeasuresAreTranslatedByGlossaryAndUnknownOnesByEngine(): void
    {
        $result = $this->translator()->translateMeasures(['1/2 teaspoon', '200g', '1 tin', '6', 'a splash', 'Pinch']);

        self::assertSame(['1/2 c. à café', '200 g', '1 boîte', '6', 'FR a splash', 'pincée'], $result);
        self::assertSame([['a splash']], $this->sent);
    }

    public function testIngredientNamesKeepTheirOrder(): void
    {
        $result = $this->translator()->translateIngredientNames(['Garlic', 'Caster Sugar', 'basil']);

        self::assertSame(['FR garlic', 'sucre en poudre', 'FR basil'], $result);
        self::assertSame([['garlic', 'basil']], $this->sent);
    }

    public function testNoCallWhenGlossaryCoversEverything(): void
    {
        self::assertSame(['1 tasse'], $this->translator()->translateMeasures(['1 cup']));
        self::assertSame([], $this->translator()->translateSteps([]));
        self::assertSame([], $this->sent);
    }

    public function testStepTermsAreRewrittenBeforeTranslation(): void
    {
        $this->translator()->translateSteps([
            'Fold in the egg whites.',
            'Heat until the oil starts to shimmer, then fold in the kosher salt.',
            'Use a whisk and a cake tin.',
        ]);

        self::assertSame([[
            'Gently incorporate the egg whites.',
            'Heat until the oil is very hot, then gently incorporate the coarse salt.',
            'Use a whisk and a cake tin.',
        ]], $this->sent);
    }

    public function testMismatchedResponseThrows(): void
    {
        $client = new MockHttpClient(new MockResponse('{"translatedText":[]}'));

        $this->expectException(\RuntimeException::class);
        (new RecipeTranslator($client, 'http://translate'))->translateSteps(['Boil.']);
    }

    private function translator(): RecipeTranslator
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('http://translate/translate', $url);
            $texts = json_decode($options['body'], true)['q'];
            $this->sent[] = $texts;

            return new MockResponse(json_encode(['translatedText' => array_map(static fn (string $t): string => "FR $t", $texts)]));
        });

        return new RecipeTranslator($client, 'http://translate/');
    }
}
