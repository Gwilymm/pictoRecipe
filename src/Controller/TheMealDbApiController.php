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
