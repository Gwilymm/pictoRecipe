<?php

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Récupère une recette TheMealDB et la renvoie en français,
 * au même format que les recettes importées des autres sites.
 */
final class TheMealDbService
{
    /** Clé de test publique de TheMealDB. */
    private const LOOKUP_URL = 'https://www.themealdb.com/api/json/v1/1/lookup.php';

    private const FRACTIONS = ['½' => 0.5, '¼' => 0.25, '¾' => 0.75, '⅓' => 1 / 3, '⅔' => 2 / 3];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly RecipeTranslator $translator,
    ) {}

    /**
     * @return array<string,mixed>|null null si la recette n'existe pas
     *
     * @throws \InvalidArgumentException si l'adresse n'est pas une page de recette TheMealDB
     */
    public function fetchRecipe(string $url): ?array
    {
        // Seul l'identifiant numérique sort de l'adresse saisie : l'hôte appelé est fixe.
        if (!preg_match('#^https?://(?:www\.)?themealdb\.com/(?:meal/|meal\.php\?c=)(\d+)#i', $url, $match)) {
            throw new \InvalidArgumentException('Adresse TheMealDB invalide.');
        }

        $data = $this->httpClient->request('GET', self::LOOKUP_URL, [
            'query' => ['i' => $match[1]],
            'timeout' => 10,
        ])->toArray();

        $meal = $data['meals'][0] ?? null;
        if (!is_array($meal)) {
            return null;
        }

        $names = $measures = [];
        for ($i = 1; $i <= 20; ++$i) {
            $name = trim((string) ($meal["strIngredient$i"] ?? ''));
            if ($name !== '') {
                $names[] = $name;
                $measures[] = trim((string) ($meal["strMeasure$i"] ?? ''));
            }
        }

        $steps = array_values(array_filter(
            array_map('trim', preg_split('/\R/u', (string) ($meal['strInstructions'] ?? ''))),
            // Lignes vides et intertitres du type « STEP 1 » ou « 2. »
            static fn (string $line): bool => $line !== '' && !preg_match('/^(?:step\s*\d+|\d+)[.:]?$/i', $line),
        ));

        $translatedNames = $this->translator->translateIngredientNames($names);
        $translatedMeasures = $this->translator->translateMeasures($measures);
        $translatedSteps = $this->translator->translateSteps([trim((string) ($meal['strMeal'] ?? '')), ...$steps]);
        $title = array_shift($translatedSteps);

        return [
            'title' => mb_substr($title, 0, 255),
            'image' => $meal['strMealThumb'] ?? null,
            'url' => $url,
            'ingredients' => array_map($this->ingredient(...), $translatedMeasures, $translatedNames),
            'steps' => array_map(static fn (string $text): array => ['text' => $text], $translatedSteps),
        ];
    }

    /**
     * Sépare « 1/4 tasse » en quantité décimale et unité. Une mesure sans quantité
     * exploitable suit le nom, car l'affichage masque l'unité quand la quantité est nulle.
     *
     * @return array{quantity: string, unit: string, name: string}
     */
    private function ingredient(string $measure, string $name): array
    {
        $pattern = '#^(\d+\s+\d+/\d+|\d+\s*[½¼¾⅓⅔]|\d+/\d+|\d+(?:[.,]\d+)?|[½¼¾⅓⅔])(?![\d/])\s*(.*)$#u';

        if (preg_match($pattern, $measure, $m) && !preg_match('#^[-–]#u', $m[2])) {
            $amount = $this->toNumber($m[1]);
            // Limites des colonnes `amount` (6,2) et `unit` (32)
            if ($amount > 0 && $amount < 10000 && mb_strlen($m[2]) <= 32) {
                return [
                    'quantity' => rtrim(rtrim(number_format($amount, 2, ',', ''), '0'), ','),
                    'unit' => $m[2],
                    'name' => mb_substr($name, 0, 255),
                ];
            }
        }

        return [
            'quantity' => '',
            'unit' => '',
            'name' => mb_substr($measure === '' ? $name : "$name ($measure)", 0, 255),
        ];
    }

    private function toNumber(string $quantity): float
    {
        $total = 0.0;
        preg_match_all('#(\d+)/(\d+)|\d+(?:[.,]\d+)?|[½¼¾⅓⅔]#u', $quantity, $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            if (isset($part[2])) {
                $total += (int) $part[2] === 0 ? 0 : (int) $part[1] / (int) $part[2];
            } else {
                $total += self::FRACTIONS[$part[0]] ?? (float) str_replace(',', '.', $part[0]);
            }
        }

        return $total;
    }
}
