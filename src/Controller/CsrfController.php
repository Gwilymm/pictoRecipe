<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class CsrfController extends AbstractController
{
    #[Route('/_csrf/{tokenId}', name: 'app_csrf_token', methods: ['GET'])]
    public function token(string $tokenId, CsrfTokenManagerInterface $tokenManager): JsonResponse
    {
        return $this->json(['token' => $tokenManager->getToken($tokenId)->getValue()]);
    }
}
