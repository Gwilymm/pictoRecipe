<?php

namespace App\Service;

use App\Entity\Ingredient;
use App\Entity\Recipe;
use App\Entity\Step;
use App\Entity\Utensil;
use App\Repository\UtensilRepository;

/**
 * Construit une recette à partir des données d'un site importé, sans rien enregistrer :
 * la base n'est écrite que lorsque l'utilisateur valide le formulaire.
 */
final class ImportedRecipeFactory
{
	public function __construct(
		private readonly UtensilRepository $utensilRepository,
	) {}

	/**
	 * Les ustensiles inconnus sont attachés à la recette sans identifiant : à persister à l'enregistrement.
	 *
	 * @throws \InvalidArgumentException si les données ne décrivent pas une recette
	 */
	public function create(mixed $data): Recipe
	{
		$this->assertValid($data);

		$recipe = new Recipe();
		$recipe->setTitle((string) $data['title']);
		$description = $data['description'] ?? null;
		$recipe->setDescription(\is_string($description) && trim($description) !== '' ? trim($description) : null);

		// Seule une adresse web est acceptée : la valeur vient du navigateur.
		$image = $this->normalizeImageValue($data['image'] ?? $data['picture'] ?? null);
		$recipe->setImagePath($image !== null && preg_match('#^https?://#i', $image) ? $image : null);

		$servings = $this->parseServings($data['servings'] ?? null);
		if ($servings !== null) {
			$recipe->setServings($servings);
		}

		$details = $data['times']['details'] ?? [];
		foreach (\is_array($details) ? $details : [] as $detail) {
			$label = mb_strtolower((string) ($detail['label'] ?? ''));
			$value = (string) ($detail['value'] ?? '');
			if ($label === '' || $value === '') {
				continue;
			}
			if (str_contains($label, 'prépar')) {
				$recipe->setPrepTimeMinutes($this->parseDurationToMinutes($value));
			} elseif (str_contains($label, 'cuisson')) {
				$recipe->setCookTimeMinutes($this->parseDurationToMinutes($value));
			}
		}

		$position = 0;
		foreach ($data['ingredients'] as $item) {
			$ingredient = new Ingredient();
			$ingredient->setName((string) $item['name']);
			$ingredient->setAmount($this->normalizeAmount((string) ($item['quantity'] ?? '0')));
			$unit = (string) ($item['unit'] ?? '');
			$ingredient->setUnit($unit !== '' ? $unit : null);
			// Section facultative (Marmiton : titres de groupes d'ingrédients)
			$section = trim((string) ($item['group'] ?? $item['section'] ?? ''));
			$ingredient->setSection($section !== '' ? $section : null);
			$ingredient->setPosition($position++);
			$recipe->addIngredient($ingredient);
		}

		$position = 0;
		foreach ($data['steps'] as $item) {
			$step = new Step();
			$step->setPosition($position++);
			$step->setContent((string) ($item['text'] ?? $item['content'] ?? ''));
			$recipe->addStep($step);
		}

		$this->addUtensils($recipe, \is_array($data['utensils'] ?? null) ? $data['utensils'] : []);

		return $recipe;
	}

	/** @param array<mixed> $items */
	private function addUtensils(Recipe $recipe, array $items): void
	{
		$names = [];
		foreach ($items as $item) {
			$name = mb_substr(trim((string) ($item['name'] ?? '')), 0, 255);
			if ($name !== '') {
				$names[mb_strtolower($name)] ??= $name;
			}
		}

		foreach ($names as $name) {
			// Recherche sans tenir compte de la casse, pour ne pas doubler « Four » et « four »
			$existing = $this->utensilRepository->createQueryBuilder('u')
				->where('LOWER(u.name) = LOWER(:name)')
				->setParameter('name', $name)
				->setMaxResults(1)
				->getQuery()
				->getOneOrNullResult();

			$recipe->addUtensil($existing ?? (new Utensil())->setName($name));
		}
	}

	private function assertValid(mixed $data): void
	{
		$valid = \is_array($data)
			&& !empty($data['title'])
			&& !empty($data['ingredients']) && \is_array($data['ingredients'])
			&& !empty($data['steps']) && \is_array($data['steps']);

		foreach ($valid ? $data['ingredients'] : [] as $item) {
			$valid = $valid && !empty($item['name']);
		}
		foreach ($valid ? $data['steps'] : [] as $item) {
			$valid = $valid && trim((string) ($item['text'] ?? $item['content'] ?? '')) !== '';
		}

		if (!$valid) {
			throw new \InvalidArgumentException('Recette importée incomplète : titre, ingrédients et étapes sont nécessaires.');
		}
	}

	private function parseServings(mixed $value): ?int
	{
		if (\is_int($value)) {
			return $value > 0 ? $value : null;
		}
		if (\is_string($value) && preg_match('/(\d+)/u', $value, $match)) {
			return (int) $match[1] > 0 ? (int) $match[1] : null;
		}

		return null;
	}

	private function normalizeImageValue(mixed $value): ?string
	{
		if (\is_string($value)) {
			$value = trim($value);

			return $value !== '' ? $value : null;
		}

		if (!\is_array($value)) {
			return null;
		}

		foreach (['url', 'contentUrl', 'thumbnailUrl'] as $key) {
			if (\array_key_exists($key, $value)) {
				$image = $this->normalizeImageValue($value[$key]);
				if ($image !== null) return $image;
			}
		}

		foreach ($value as $item) {
			$image = $this->normalizeImageValue($item);
			if ($image !== null) return $image;
		}

		return null;
	}

	private function parseDurationToMinutes(string $value): int
	{
		$value = trim(mb_strtolower($value));
		$minutes = 0;

		// Extract hours and minutes separately so stray text (like "Préparation : 20 min")
		// doesn't prevent matching. We prefer explicit "X h" and "Y min" groups,
		// falling back to any first integer found.
		$h = 0;
		$min = 0;

		// "1 h 30" → 90: minutes may follow the hour without the word "min"
		if (preg_match('/(\d+)\s*h(?:eures?)?(?:\s*(\d+))?/u', $value, $mh)) {
			$h = (int) $mh[1];
			$min = isset($mh[2]) ? (int) $mh[2] : 0;
		}
		if ($min === 0 && preg_match('/(\d+)\s*min(?:utes?)?/u', $value, $mm)) {
			$min = (int) $mm[1];
		}

		if ($h === 0 && $min === 0) {
			// fallback: any integer in the string
			if (preg_match('/(\d{1,3})/u', $value, $m2)) {
				$min = (int) $m2[1];
			}
		}

		$minutes = $h * 60 + $min;

		return max(0, $minutes);
	}

	private function normalizeAmount(string $raw): string
	{
		$raw = str_replace(',', '.', trim($raw));
		// "1 1/2" → 1.5 and "1/2" → 0.5; plain numbers like "2.5" use the second branch
		if (preg_match('/(?:(\d+)\s+)?(\d+)\/(\d+)/', $raw, $m)) {
			$value = (int) ($m[1] ?? 0) + ((int) $m[3] > 0 ? (int) $m[2] / (int) $m[3] : 0);
		} elseif (preg_match('/\d+(?:\.\d+)?/', $raw, $m)) {
			$value = (float) $m[0];
		} else {
			return '0.00';
		}

		return number_format($value, 2, '.', '');
	}
}
