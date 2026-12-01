<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Traduit entre anglais et français avec LibreTranslate,
 * complété par un glossaire culinaire (LibreTranslate n'en propose pas).
 *
 * Les erreurs HTTP remontent à l'appelant : mieux vaut échouer que garder de l'anglais.
 */
final class RecipeTranslator
{
    /** Unités et mentions de quantité : traduites ici, jamais par le moteur. */
    private const MEASURES = [
        'g' => 'g', 'kg' => 'kg', 'ml' => 'ml', 'l' => 'l',
        'tsp' => 'c. à café', 'teaspoon' => 'c. à café', 'teaspoons' => 'c. à café',
        'tbs' => 'c. à soupe', 'tbsp' => 'c. à soupe', 'tblsp' => 'c. à soupe',
        'tablespoon' => 'c. à soupe', 'tablespoons' => 'c. à soupe',
        'cup' => 'tasse', 'cups' => 'tasses',
        'oz' => 'oz', 'ounce' => 'once', 'ounces' => 'onces',
        'lb' => 'livre', 'lbs' => 'livres', 'pound' => 'livre', 'pounds' => 'livres',
        'tin' => 'boîte', 'tins' => 'boîtes', 'can' => 'boîte', 'cans' => 'boîtes',
        'clove' => 'gousse', 'cloves' => 'gousses',
        'leaf' => 'feuille', 'leaves' => 'feuilles',
        'slice' => 'tranche', 'slices' => 'tranches',
        'sprig' => 'brin', 'sprigs' => 'brins',
        'handful' => 'poignée', 'pinch' => 'pincée', 'dash' => 'trait',
        'large' => 'gros', 'medium' => 'moyen', 'small' => 'petit',
        'chopped' => 'haché', 'sliced' => 'tranché', 'diced' => 'en dés',
        'to taste' => 'selon le goût', 'to serve' => 'pour servir',
        'sprinkling' => 'un peu', 'drizzle' => 'un filet',
    ];

    /** Noms d'ingrédients que le moteur traduit mal (correspondance exacte). */
    private const INGREDIENTS = [
        'bicarbonate of soda' => 'bicarbonate de soude',
        'black treacle' => 'mélasse noire',
        'caster sugar' => 'sucre en poudre',
        'chopped tomatoes' => 'tomates concassées',
        'cloves' => 'clous de girofle',
        'corn flour' => 'fécule de maïs',
        'custard' => 'crème anglaise',
        'dijon mustard' => 'moutarde de Dijon',
        'double cream' => 'crème entière épaisse',
        'egg whites' => 'blancs d’œufs',
        'egg yolks' => 'jaunes d’œufs',
        'ground cumin' => 'cumin moulu',
        'heavy cream' => 'crème entière',
        'kosher salt' => 'gros sel',
        'mirin' => 'mirin',
        'parma ham' => 'jambon de Parme',
        'parmigiano-reggiano' => 'parmesan',
        'pine nuts' => 'pignons de pin',
        'plain flour' => 'farine de blé',
        'self-raising flour' => 'farine à levure incorporée',
        'spring onions' => 'oignons nouveaux',
        'stilton cheese' => 'stilton',
        'stock' => 'bouillon',
        'suet' => 'graisse de rognon',
    ];

    /** Mots-clés français que le moteur traduit mal vers l'anglais (correspondance exacte). */
    private const QUERIES = [
        'avocat' => 'avocado',
        'crevettes' => 'prawns',
        'glace' => 'ice cream',
        'lentilles' => 'lentils',
        'maïs' => 'sweetcorn',
        'porc' => 'pork',
        'semoule' => 'semolina',
    ];

    /** Termes des étapes, réécrits en anglais non ambigu avant traduction. */
    private const STEP_REWRITES = [
        '/\bfold in\b/i' => 'gently incorporate',
        '/\bstarts? to shimmer\b|\bshimmers\b/i' => 'is very hot',
        '/\bwhisk together\b/i' => 'beat together',
        '/\bwhisk (?=the |in )/i' => 'beat ',
        '/\bknead the dough\b/i' => 'work the dough with your hands',
        '/\bmince the\b/i' => 'chop the',
        '/\bproof the dough\b/i' => 'let the dough rise',
        '/\bgrease the (?:cake )?tin\b/i' => 'grease the mould',
        '/\bkosher salt\b/i' => 'coarse salt',
        '/\bcaster sugar\b/i' => 'fine sugar',
        '/\bplain flour\b/i' => 'flour',
        '/\b(?:double|heavy) cream\b/i' => 'thick cream',
        '/\bspring onions\b/i' => 'green onions',
        // Abrégées, elles deviennent des « cuillères à thé » québécoises.
        '/\btsp\b/i' => 'teaspoon',
        '/\bt(?:bsp|blsp|bs)\b/i' => 'tablespoon',
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire(env: 'LIBRETRANSLATE_URL')]
        private readonly string $baseUrl,
    ) {}

    /** Mot-clé de recherche saisi en français, rendu en anglais. */
    public function translateQuery(string $query): string
    {
        return self::QUERIES[mb_strtolower(trim($query))]
            ?? $this->translate([$query], 'fr', 'en')[0];
    }

    /**
     * @param list<string> $steps
     * @return list<string>
     */
    public function translateSteps(array $steps): array
    {
        return $this->translate(array_map($this->rewriteStep(...), $steps));
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    public function translateIngredientNames(array $names): array
    {
        // En minuscules : avec une majuscule, le moteur lit « Garlic » comme « Aile ».
        $names = array_map(static fn (string $name): string => mb_strtolower(trim($name)), $names);

        return $this->withGlossary($names, static fn (string $name): ?string => self::INGREDIENTS[$name] ?? null);
    }

    /**
     * Mesures du type « 1/4 cup » ou « 200g » : la quantité est conservée telle quelle.
     *
     * @param list<string> $measures
     * @return list<string>
     */
    public function translateMeasures(array $measures): array
    {
        return $this->withGlossary($measures, static function (string $measure): ?string {
            preg_match('#^([\d\s/.,½¼¾⅓⅔-]*)(.*)$#u', trim($measure), $parts);
            [, $quantity, $unit] = $parts;
            $quantity = trim($quantity);

            if ($unit === '') {
                return $quantity;
            }

            $french = self::MEASURES[mb_strtolower(trim($unit))] ?? null;

            return $french === null ? null : trim("$quantity $french");
        });
    }

    private function rewriteStep(string $step): string
    {
        foreach (self::STEP_REWRITES as $pattern => $replacement) {
            // La majuscule de début de phrase est conservée.
            $step = preg_replace_callback(
                $pattern,
                static fn (array $m): string => ctype_upper($m[0][0]) ? ucfirst($replacement) : $replacement,
                $step,
            );
        }

        return $step;
    }

    /**
     * Seuls les textes absents du glossaire partent au moteur, en un seul appel.
     *
     * @param list<string> $texts
     * @param callable(string): ?string $lookup
     * @return list<string>
     */
    private function withGlossary(array $texts, callable $lookup): array
    {
        $result = array_map($lookup, $texts);
        $unknown = array_keys($result, null, true);

        $translated = $this->translate(array_map(static fn (int $i): string => $texts[$i], $unknown));
        foreach ($unknown as $position => $i) {
            $result[$i] = $translated[$position];
        }

        return $result;
    }

    /**
     * @param list<string> $texts
     * @return list<string>
     */
    private function translate(array $texts, string $source = 'en', string $target = 'fr'): array
    {
        if ($texts === []) {
            return [];
        }

        $data = $this->httpClient->request('POST', rtrim($this->baseUrl, '/') . '/translate', [
            'json' => ['q' => $texts, 'source' => $source, 'target' => $target, 'format' => 'text'],
            'timeout' => 120,
        ])->toArray();

        $translated = $data['translatedText'] ?? null;
        if (!is_array($translated) || count($translated) !== count($texts)) {
            throw new \RuntimeException('Réponse inattendue de LibreTranslate.');
        }

        return array_values($translated);
    }
}
