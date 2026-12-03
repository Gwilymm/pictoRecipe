<?php

namespace App\Controller;

use Psr\Log\LoggerInterface;
use App\Entity\Recipe;
use App\Entity\Utensil;
use App\Form\RecipeType;
use App\Repository\RecipeRepository;
use App\Service\ImportedRecipeFactory;
use App\Service\RecipePdfCache;
use App\Service\RemoteImageDownloader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/recipe')]
final class RecipeController extends AbstractController
{
    public function __construct(
        private readonly RemoteImageDownloader $remoteImageDownloader,
    ) {}

    #[Route(name: 'app_recipe_index', methods: ['GET'])]
    public function index(Request $request, RecipeRepository $recipeRepository): Response
    {
        // Pagination & search
        $q = trim((string)$request->query->get('q', ''));
        $page = max(1, (int)$request->query->get('page', 1));
        $perPage = 8;

        $qb = $recipeRepository->createQueryBuilder('r')
            ->orderBy('r.createdAt', 'DESC');

        if ($q !== '') {
            $qb->andWhere('r.title LIKE :q ESCAPE \'\\\' OR r.description LIKE :q ESCAPE \'\\\'')
                ->setParameter('q', '%' . addcslashes($q, '%_\\') . '%');
        }

        $firstResult = ($page - 1) * $perPage;
        $qb->setFirstResult($firstResult)->setMaxResults($perPage);

        $paginator = new \Doctrine\ORM\Tools\Pagination\Paginator($qb->getQuery());
        $total = count($paginator);
        $totalPages = (int)ceil($total / $perPage);

        return $this->render('recipe/index.html.twig', [
            'recipes' => iterator_to_array($paginator),
            'q' => $q,
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'totalPages' => $totalPages,
        ]);
    }

    #[Route('/search', name: 'app_recipe_search', methods: ['GET'])]
    public function search(): Response
    {
        return $this->render('recipe/search.html.twig');
    }

    #[Route('/import', name: 'app_recipe_import', methods: ['GET'])]
    public function importUrl(): Response
    {
        return $this->render('recipe/import.html.twig');
    }

    #[Route('/new', name: 'app_recipe_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        \App\Repository\PictogramRepository $pictogramRepository,
        ImportedRecipeFactory $importedRecipeFactory,
        #[Autowire(service: 'monolog.logger')]
        LoggerInterface $logger
    ): Response
    {
        // Recette importée : ses données voyagent avec le formulaire, rien n'est écrit avant la validation.
        $importPayload = $request->request->get('import_payload');
        try {
            $recipe = $importPayload === null
                ? new Recipe()
                : $importedRecipeFactory->create(json_decode((string) $importPayload, true));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_recipe_import', [], Response::HTTP_SEE_OTHER);
        }

        $newUtensils = $recipe->getUtensils()->filter(static fn (Utensil $utensil): bool => $utensil->getId() === null)->getValues();
        $form = $this->createForm(RecipeType::class, $recipe, ['new_utensils' => $newUtensils]);

        if (!$request->isMethod('POST')) {
            $logger->info('recipe.new.opened', $this->requestLogContext($request));
        } else {
            $logger->info('recipe.new.submitted', array_merge(
                $this->requestLogContext($request),
                $this->submittedRecipeLogContext($request)
            ));
        }

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->storeRecipeImage($form, $recipe)) {
            $logger->info('recipe.new.valid', array_merge(
                $this->requestLogContext($request),
                $this->recipeLogContext($recipe)
            ));

            // Assigner les positions aux ingrédients et étapes
            $this->normalizeIngredientPositions($recipe);

            $position = 0;
            foreach ($recipe->getSteps() as $step) {
                $step->setPosition($position++);
            }

            // Map submitted pictogramUrl fields to local Pictogram relations when applicable
            $this->mapPictogramsOnRecipe($recipe, $pictogramRepository);

            // mark updatedAt so cache invalidation works correctly
            $recipe->setUpdatedAt(new \DateTime());

            // Les ustensiles importés encore inconnus ne sont créés que s'ils sont restés cochés
            foreach ($recipe->getUtensils() as $utensil) {
                $entityManager->persist($utensil);
            }
            $entityManager->persist($recipe);

            foreach ($this->recipeStepsLogContext($recipe) as $stepContext) {
                $logger->info('recipe.step.before_save', array_merge(
                    $this->requestLogContext($request),
                    ['recipe_id' => $recipe->getId()],
                    $stepContext
                ));
            }

            $entityManager->flush();

            $logger->info('recipe.new.saved', array_merge(
                $this->requestLogContext($request),
                $this->recipeLogContext($recipe)
            ));

            $logger->info('recipe.new.redirect', array_merge(
                $this->requestLogContext($request),
                [
                    'recipe_id' => $recipe->getId(),
                    'route_to' => 'app_recipe_preview',
                    'status' => Response::HTTP_SEE_OTHER,
                ]
            ));

            // Après création, afficher la prévisualisation avec les informations à jour
            return $this->redirectToRoute('app_recipe_preview', ['id' => $recipe->getId()], Response::HTTP_SEE_OTHER);
        }

        if ($form->isSubmitted()) {
            $logger->warning('recipe.new.invalid', array_merge(
                $this->requestLogContext($request),
                $this->formErrorsLogContext($form),
                $this->submittedRecipeLogContext($request)
            ));
        }

        return $this->render('recipe/new.html.twig', [
            'recipe' => $recipe,
            'form' => $form,
            'import_payload' => $importPayload,
        ]);
    }

    /**
     * Affiche la prévisualisation complète de la recette avec mise en page pictogramme.
     */
    #[Route('/{id}/preview', name: 'app_recipe_preview', methods: ['GET'])]
    public function preview(Recipe $recipe): Response
    {
        // build a form populated with the current recipe so the preview can submit it (save/update)
        $form = $this->createForm(RecipeType::class, $recipe);

        return $this->render('recipe/preview.html.twig', [
            'recipe' => $recipe,
            'form' => $form->createView(),
        ]);
    }

    /**
     * Télécharge la recette en PDF (généré par Chromium, mis en cache par RecipePdfCache).
     */
    #[Route('/{id}/pdf', name: 'app_recipe_pdf', methods: ['GET'])]
    public function pdf(Recipe $recipe, RecipePdfCache $pdfCache, Request $request): Response
    {
        // Pas de PDF sans ?download=1, ni sur un prefetch du navigateur (survol, anticipation)
        $purpose = (string) ($request->headers->get('Purpose') ?: $request->headers->get('Sec-Purpose'));
        if ($request->query->get('download') !== '1' || stripos($purpose, 'prefetch') !== false) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        $html = $this->renderView('recipe/pdf.html.twig', [
            'recipe' => $recipe,
            // dossier public absolu pour les références file:// du gabarit
            'project_public_dir' => rtrim($this->getParameter('kernel.project_dir'), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'public',
        ]);

        $path = $pdfCache->path($recipe, $html);
        if ($path === null) {
            return new Response('PDF en cours de génération. Réessayez dans quelques secondes.', Response::HTTP_ACCEPTED, [
                'Retry-After' => '5',
                'Cache-Control' => 'no-store',
            ]);
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            preg_replace('/[^A-Za-z0-9_\-]/', '_', trim((string) $recipe->getTitle())) . '.pdf'
        );
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }

    #[Route('/{id<\d+>}/show', name: 'app_recipe_show', methods: ['GET'])]
    public function show(Recipe $recipe): Response
    {
        return $this->redirectToRoute('app_recipe_preview', ['id' => $recipe->getId()]);
    }

    #[Route('/{id}/edit', name: 'app_recipe_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        Recipe $recipe,
        EntityManagerInterface $entityManager,
        \App\Repository\PictogramRepository $pictogramRepository,
        #[Autowire(service: 'monolog.logger')]
        LoggerInterface $logger
    ): Response
    {
        $form = $this->createForm(RecipeType::class, $recipe);

        if (!$request->isMethod('POST')) {
            $logger->info('recipe.edit.opened', array_merge(
                $this->requestLogContext($request),
                $this->recipeLogContext($recipe)
            ));
        } else {
            $logger->info('recipe.edit.submitted', array_merge(
                $this->requestLogContext($request),
                $this->recipeLogContext($recipe),
                $this->submittedRecipeLogContext($request)
            ));
        }

        $form->handleRequest($request);

        $oldImage = $recipe->getImagePath();
        if ($form->isSubmitted() && $form->isValid() && $this->storeRecipeImage($form, $recipe)) {
            $logger->info('recipe.edit.valid', array_merge(
                $this->requestLogContext($request),
                $this->recipeLogContext($recipe)
            ));

            // Assigner les positions aux ingrédients et étapes
            $this->normalizeIngredientPositions($recipe);

            $position = 0;
            foreach ($recipe->getSteps() as $step) {
                $step->setPosition($position++);
            }

            // Map pictogramUrl -> Pictogram relation for local pictograms
            $this->mapPictogramsOnRecipe($recipe, $pictogramRepository);

            // update timestamp to indicate recipe changed
            $recipe->setUpdatedAt(new \DateTime());

            foreach ($this->recipeStepsLogContext($recipe) as $stepContext) {
                $logger->info('recipe.step.before_save', array_merge(
                    $this->requestLogContext($request),
                    ['recipe_id' => $recipe->getId()],
                    $stepContext
                ));
            }

            $entityManager->flush();
            $this->removeReplacedImage($oldImage, $recipe);

            $logger->info('recipe.edit.saved', array_merge(
                $this->requestLogContext($request),
                $this->recipeLogContext($recipe)
            ));

            $logger->info('recipe.edit.redirect', array_merge(
                $this->requestLogContext($request),
                [
                    'recipe_id' => $recipe->getId(),
                    'route_to' => 'app_recipe_preview',
                    'status' => Response::HTTP_SEE_OTHER,
                ]
            ));

            // Après mise à jour, afficher la prévisualisation avec les informations à jour
            return $this->redirectToRoute('app_recipe_preview', ['id' => $recipe->getId()], Response::HTTP_SEE_OTHER);
        }

        if ($form->isSubmitted()) {
            $logger->warning('recipe.edit.invalid', array_merge(
                $this->requestLogContext($request),
                $this->recipeLogContext($recipe),
                $this->formErrorsLogContext($form),
                $this->submittedRecipeLogContext($request)
            ));
        }

        return $this->render('recipe/edit.html.twig', [
            'recipe' => $recipe,
            'form' => $form,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function requestLogContext(Request $request): array
    {
        return [
            'request_id' => $request->attributes->get('request_id'),
            'route' => $request->attributes->get('_route'),
            'method' => $request->getMethod(),
            'content_length' => $this->contentLength($request),
            'is_xml_http_request' => $request->isXmlHttpRequest(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recipeLogContext(Recipe $recipe): array
    {
        return [
            'recipe_id' => $recipe->getId(),
            'ingredient_count' => $recipe->getIngredients()->count(),
            'step_count' => $recipe->getSteps()->count(),
            'utensil_count' => $recipe->getUtensils()->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function submittedRecipeLogContext(Request $request): array
    {
        $payload = $request->request->all();
        $recipePayload = $payload['recipe'] ?? [];
        $ingredients = is_array($recipePayload) && isset($recipePayload['ingredients']) && is_array($recipePayload['ingredients'])
            ? $recipePayload['ingredients']
            : [];
        $steps = is_array($recipePayload) && isset($recipePayload['steps']) && is_array($recipePayload['steps'])
            ? $recipePayload['steps']
            : [];
        $utensils = is_array($recipePayload) && isset($recipePayload['utensils']) && is_array($recipePayload['utensils'])
            ? $recipePayload['utensils']
            : [];

        return [
            'submitted_counts' => [
                'ingredients' => count($ingredients),
                'steps' => count($steps),
                'utensils' => count($utensils),
            ],
            'submitted_steps' => $this->submittedStepsLogContext($steps),
        ];
    }

    /**
     * @param array<mixed> $steps
     *
     * @return array<int, array<string, mixed>>
     */
    private function submittedStepsLogContext(array $steps): array
    {
        $submittedSteps = [];
        foreach ($steps as $index => $stepPayload) {
            if (!is_array($stepPayload)) {
                continue;
            }

            $pictogramUrls = $stepPayload['pictogramUrls'] ?? null;

            $submittedSteps[] = [
                'step_index' => is_numeric($index) ? (int) $index : $index,
                'position' => $stepPayload['position'] ?? null,
                'content_preview' => $this->previewText($stepPayload['content'] ?? null),
                'pictogramUrl' => $stepPayload['pictogramUrl'] ?? null,
                'pictogramUrls' => $pictogramUrls,
                'pictogram_count' => $this->countSubmittedPictogramUrls($pictogramUrls),
            ];
        }

        return $submittedSteps;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recipeStepsLogContext(Recipe $recipe): array
    {
        $steps = [];
        foreach ($recipe->getSteps() as $index => $step) {
            $pictogramUrls = $step->getPictogramUrls() ?? [];

            $steps[] = [
                'step_id' => $step->getId(),
                'step_index' => $index,
                'position' => $step->getPosition(),
                'content_preview' => $this->previewText($step->getContent()),
                'pictogramUrl' => $step->getPictogramUrl(),
                'pictogramUrls' => $pictogramUrls,
                'pictogram_count' => count($pictogramUrls),
            ];
        }

        return $steps;
    }

    /**
     * @return array<string, mixed>
     */
    private function formErrorsLogContext(FormInterface $form): array
    {
        $errors = [];
        foreach ($form->getErrors(true) as $error) {
            $origin = $error->getOrigin();
            $errors[] = [
                'field' => $origin?->getName(),
                'message' => $error->getMessage(),
            ];
        }

        return [
            'form_error_count' => count($errors),
            'form_errors' => $errors,
        ];
    }

    private function previewText(mixed $value, int $maxLength = 80): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $text = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? (string) $value);
        if ($text === '') {
            return null;
        }

        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return mb_substr($text, 0, $maxLength) . '...';
    }

    private function contentLength(Request $request): int
    {
        return max(0, (int) $request->headers->get('content-length', 0));
    }

    private function countSubmittedPictogramUrls(mixed $value): ?int
    {
        if (is_array($value)) {
            return count($value);
        }

        if (!is_string($value) || trim($value) === '') {
            return 0;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? count($decoded) : null;
    }

    private function mapPictogramsOnRecipe(Recipe $recipe, \App\Repository\PictogramRepository $pictogramRepository): void
    {
        $targets = [...$recipe->getIngredients()->toArray(), ...$recipe->getSteps()->toArray(), ...$recipe->getUtensils()->toArray()];

        // One query for all local pictograms of the recipe, instead of one per item
        $paths = array_values(array_unique(array_filter(array_map(fn ($t) => $this->localPictogramPath($t->getPictogramUrl()), $targets))));
        $byPath = [];
        foreach ($paths ? $pictogramRepository->findBy(['filePath' => $paths]) : [] as $pictogram) {
            $byPath[$pictogram->getFilePath()] = $pictogram;
        }

        foreach ($targets as $target) {
            $path = $this->localPictogramPath($target->getPictogramUrl());
            $target->setPictogram($path !== null ? ($byPath[$path] ?? null) : null);
        }
    }

    /** Path of a local pictogram (served from /uploads/pictograms/<file>), or null for external URLs. */
    private function localPictogramPath(?string $url): ?string
    {
        if (!$url || !str_contains($url, 'uploads/pictograms')) {
            return null;
        }

        return ltrim(parse_url($url, PHP_URL_PATH) ?: $url, '/');
    }

    /** Removes the stored image and cached PDF of a recipe. */
    private function removeRecipeFiles(Recipe $recipe): void
    {
        $this->removeStoredImage($recipe->getImagePath());
        $pdf = rtrim($this->getParameter('kernel.project_dir'), '/') . '/public/cache/pdf/' . $recipe->getId() . '.pdf';
        @unlink($pdf);
        @unlink($pdf . '.sha1');
    }

    /** Deletes the previous image once the new one is saved. */
    private function removeReplacedImage(?string $oldImage, Recipe $recipe): void
    {
        if ($oldImage !== $recipe->getImagePath()) {
            $this->removeStoredImage($oldImage);
        }
    }

    /** Removes an image this app stored; external URLs are left alone. */
    private function removeStoredImage(?string $imagePath): void
    {
        if ($imagePath && str_starts_with($imagePath, 'uploads/recipes/')) {
            @unlink($this->getParameter('recipe_image_directory') . '/' . basename($imagePath));
        }
    }

    /**
     * Enregistre l'image de la recette : fichier envoyé en priorité, sinon image téléchargée depuis l'URL saisie.
     * Renvoie false si l'URL n'a pas pu être utilisée ; l'erreur est alors ajoutée au champ imageUrl.
     */
    private function storeRecipeImage(FormInterface $form, Recipe $recipe): bool
    {
        $directory = (string) $this->getParameter('recipe_image_directory');

        $image = $form->has('imageFile') ? $form->get('imageFile')->getData() : null;
        if ($image instanceof UploadedFile) {
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new \RuntimeException("Impossible de créer le dossier des images de recettes.");
            }

            $extension = $image->guessExtension() ?: 'jpg';
            $filename = bin2hex(random_bytes(16)) . '.' . $extension;
            $image->move($directory, $filename);
            $recipe->setImagePath('uploads/recipes/' . $filename);

            return true;
        }

        $url = $form->has('imageUrl') ? trim((string) $form->get('imageUrl')->getData()) : '';
        if ($url === '') {
            return true;
        }

        try {
            $filename = $this->remoteImageDownloader->download($url, $directory);
        } catch (\InvalidArgumentException $e) {
            $form->get('imageUrl')->addError(new FormError($e->getMessage()));

            return false;
        }

        $recipe->setImagePath('uploads/recipes/' . $filename);

        return true;
    }

    private function normalizeIngredientPositions(Recipe $recipe): void
    {
        $ingredients = [];
        foreach ($recipe->getIngredients() as $originalIndex => $ingredient) {
            $ingredients[] = [
                'ingredient' => $ingredient,
                'originalIndex' => $originalIndex,
            ];
        }

        usort($ingredients, static function (array $left, array $right): int {
            $leftPosition = $left['ingredient']->getPosition() ?? PHP_INT_MAX;
            $rightPosition = $right['ingredient']->getPosition() ?? PHP_INT_MAX;

            return ($leftPosition <=> $rightPosition)
                ?: ($left['originalIndex'] <=> $right['originalIndex']);
        });

        foreach ($ingredients as $position => $entry) {
            $entry['ingredient']->setPosition($position);
        }
    }



    #[Route('/{id}', name: 'app_recipe_delete', methods: ['POST'])]
    public function delete(Request $request, Recipe $recipe, EntityManagerInterface $entityManager): Response
    {
        $token = $request->request->get('_token');

        if ($this->isCsrfTokenValid('delete' . $recipe->getId(), $token)) {
            $name = $recipe->getTitle();
            $entityManager->remove($recipe);
            $entityManager->flush();
            $this->removeRecipeFiles($recipe);
            $this->addFlash('success', 'Recette "' . $name . '" supprimée.');
        } else {
            $this->addFlash('error', 'Jeton CSRF invalide.');
        }

        return $this->redirectToRoute('app_recipe_index', [], Response::HTTP_SEE_OTHER);
    }
}
