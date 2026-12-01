<?php

namespace App\Controller;

use App\Service\TheMealDbService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/themealdb', name: 'api_themealdb_')]
class TheMealDbApiController extends AbstractController
{
    public function __construct(
        private readonly TheMealDbService $theMealDb,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/search', name: 'search', methods: ['POST'])]
    public function search(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $query = $data['q'] ?? '';
        $category = match (true) {
            !empty($data['vegan']) => 'Vegan',
            !empty($data['vegetarian']) => 'Vegetarian',
            default => null,
        };

        if (!is_string($query) || mb_strlen($query) > 100 || (trim($query) === '' && $category === null)) {
            return new JsonResponse(['success' => false, 'error' => 'Critère de recherche invalide.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $results = $this->theMealDb->search($query, $category);
        } catch (\Throwable $e) {
            $this->logger->error('Error searching TheMealDB', ['query' => $query, 'exception' => $e]);

            return new JsonResponse(['success' => false, 'error' => 'Recherche TheMealDB indisponible.'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse(['success' => true, 'results' => $results, 'count' => count($results)]);
    }

    #[Route('/recipe', name: 'recipe', methods: ['POST'])]
    public function recipe(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $link = $data['link'] ?? null;
        if (!is_string($link)) {
            return $this->failure('Adresse manquante.', Response::HTTP_BAD_REQUEST);
        }

        try {
            $recipe = $this->theMealDb->fetchRecipe($link);
        } catch (\InvalidArgumentException $e) {
            return $this->failure($e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Error fetching TheMealDB recipe', ['url' => $link, 'exception' => $e]);

            return $this->failure('Récupération ou traduction impossible. Réessayez plus tard.', Response::HTTP_BAD_GATEWAY);
        }

        if ($recipe === null) {
            return $this->failure('Recette introuvable.', Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['ok' => true, 'recipe' => $recipe, 'source' => $link]);
    }

    private function failure(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $message], $status);
    }
}
