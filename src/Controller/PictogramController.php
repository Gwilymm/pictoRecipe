<?php

namespace App\Controller;

use App\Entity\Pictogram;
use App\Form\PictogramType;
use App\Repository\PictogramRepository;
use App\Service\ImageHosts;
use App\Service\RemoteImageDownloader;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Mime\MimeTypes;

#[Route('/pictogram')]
final class PictogramController extends AbstractController
{
	#[Route(name: 'app_pictogram_index', methods: ['GET'])]
	public function index(PictogramRepository $pictogramRepository): Response
	{
		return $this->render('pictogram/index.html.twig', [
			'pictograms' => $pictogramRepository->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC']),
		]);
	}

	#[Route('/wikimedia', name: 'app_pictogram_wikimedia', methods: ['GET'])]
	public function wikimedia(): Response
	{
		return $this->render('pictogram/wikimedia.html.twig');
	}

	#[Route('/new', name: 'app_pictogram_new', methods: ['GET', 'POST'])]
	public function new(
		Request $request,
		EntityManagerInterface $entityManager,
		HttpClientInterface $http,
		#[Autowire(service: 'monolog.logger')]
		LoggerInterface $logger
	): Response {
		$t0 = microtime(true);
		$pictogram = new Pictogram();
		$form = $this->createForm(PictogramType::class, $pictogram);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {

			$uploadedFile = $form->get('imageFile')->getData();
			$externalUrl  = $request->request->get('externalImageTemp');
			$uploadContext = array_merge($this->requestLogContext($request), [
				'action' => 'new',
				'source' => $uploadedFile ? 'form_upload' : ($externalUrl ? 'external_url' : 'missing'),
				'external_host' => is_string($externalUrl) ? parse_url($externalUrl, PHP_URL_HOST) : null,
			], $this->fileLogContext($uploadedFile));

			$logger->info('pictogram.upload.requested', $uploadContext);

			/**
			 * Si une IMAGE OFF est choisie → on LA TÉLÉCHARGE comme si c’était un file upload
			 */
			if (!$uploadedFile && $externalUrl) {
				try {
					$uploadedFile = $this->downloadExternalImage($externalUrl, $http);
					$uploadContext = array_merge($uploadContext, $this->fileLogContext($uploadedFile));
				} catch (\Throwable $e) {
					$logger->error('pictogram.upload.failed', array_merge($uploadContext, [
						'reason' => 'external_download_failed',
						'exception_class' => $e::class,
						'exception_message' => $e->getMessage(),
						'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
					]));
					$this->addFlash('error', "Impossible de télécharger l'image externe : " . $e->getMessage());
					return $this->redirectToRoute('app_pictogram_new');
				}
			}

			/**
			 * Pipeline unique : que l’image vienne d’un upload ou d’OpenFoodFacts
			 */
			if ($uploadedFile) {
				$this->storePictogramFile($pictogram, $uploadedFile);
			} else {
				$logger->warning('pictogram.upload.failed', array_merge($uploadContext, [
					'reason' => 'missing_image',
					'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
				]));
				$this->addFlash('error', 'Veuillez uploader une image ou en sélectionner une.');
				return $this->redirectToRoute('app_pictogram_new');
			}

			$entityManager->persist($pictogram);
			$entityManager->flush();

			$logger->info('pictogram.upload.saved', array_merge($uploadContext, [
				'pictogram_id' => $pictogram->getId(),
				'name_preview' => $this->previewText($pictogram->getName()),
				'file_path' => $pictogram->getFilePath(),
				'format' => $pictogram->getFormat(),
				'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
			]));

			$this->addFlash('success', '✅ Pictogramme "' . $pictogram->getName() . '" ajouté avec succès !');
			return $this->redirectToRoute('app_pictogram_index');
		}

		if ($form->isSubmitted()) {
			$logger->warning('pictogram.upload.failed', array_merge($this->requestLogContext($request), [
				'action' => 'new',
				'reason' => 'invalid_form',
				'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
			]));
		}

		return $this->render('pictogram/new.html.twig', [
			'pictogram' => $pictogram,
			'form' => $form,
		]);
	}

	#[Route('/{id}/validate', name: 'app_pictogram_validate', methods: ['POST'])]
	public function validate(Request $request, Pictogram $pictogram, EntityManagerInterface $entityManager): Response
	{
		if ($this->isCsrfTokenValid('validate' . $pictogram->getId(), $request->getPayload()->getString('_token'))) {
			$pictogram->setValidated(true);
			$entityManager->flush();

			$this->addFlash('success', 'Image validée pour la recherche automatique.');
		}

		return $this->redirect($request->headers->get('referer') ?: $this->generateUrl('app_pictogram_index'));
	}


	#[Route('/{id}', name: 'app_pictogram_show', methods: ['GET'])]
	public function show(Pictogram $pictogram): Response
	{
		return $this->render('pictogram/show.html.twig', [
			'pictogram' => $pictogram,
		]);
	}

	#[Route('/{id}/edit', name: 'app_pictogram_edit', methods: ['GET', 'POST'])]
	public function edit(
		Request $request,
		Pictogram $pictogram,
		EntityManagerInterface $entityManager,
		HttpClientInterface $http,
		#[Autowire(service: 'monolog.logger')]
		LoggerInterface $logger
	): Response
	{
		$t0 = microtime(true);
		$form = $this->createForm(PictogramType::class, $pictogram);
		$form->handleRequest($request);

		if ($form->isSubmitted() && $form->isValid()) {
			$file = $form->get('imageFile')->getData();
			$externalUrl  = $request->request->get('externalImageTemp');
			$uploadContext = array_merge($this->requestLogContext($request), [
				'action' => 'edit',
				'pictogram_id' => $pictogram->getId(),
				'source' => $file ? 'form_upload' : ($externalUrl ? 'external_url' : 'none'),
				'external_host' => is_string($externalUrl) ? parse_url($externalUrl, PHP_URL_HOST) : null,
			], $this->fileLogContext($file));

			if ($file || $externalUrl) {
				$logger->info('pictogram.upload.requested', $uploadContext);
			}

			// If no uploaded file but an external image was selected via the UI,
			// download it and turn it into a temporary File object to be processed
			if (!$file && $externalUrl) {
				try {
					$file = $this->downloadExternalImage($externalUrl, $http);
					$uploadContext = array_merge($uploadContext, $this->fileLogContext($file));
				} catch (\Throwable $e) {
					$logger->error('pictogram.upload.failed', array_merge($uploadContext, [
						'reason' => 'external_download_failed',
						'exception_class' => $e::class,
						'exception_message' => $e->getMessage(),
						'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
					]));
					$this->addFlash('error', "Impossible de télécharger l'image externe : " . $e->getMessage());
					return $this->redirectToRoute('app_pictogram_edit', ['id' => $pictogram->getId()]);
				}
			}
				if ($file) {
					$this->storePictogramFile($pictogram, $file);
				}

			$entityManager->flush();

			if ($file || $externalUrl) {
				$logger->info('pictogram.upload.saved', array_merge($uploadContext, [
					'pictogram_id' => $pictogram->getId(),
					'name_preview' => $this->previewText($pictogram->getName()),
					'file_path' => $pictogram->getFilePath(),
					'format' => $pictogram->getFormat(),
					'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
				]));
			}

			$this->addFlash('success', '✅ Pictogramme "' . $pictogram->getName() . '" modifié avec succès !');
			return $this->redirectToRoute('app_pictogram_index', [], Response::HTTP_SEE_OTHER);
		}

		if ($form->isSubmitted()) {
			$logger->warning('pictogram.upload.failed', array_merge($this->requestLogContext($request), [
				'action' => 'edit',
				'pictogram_id' => $pictogram->getId(),
				'reason' => 'invalid_form',
				'duration_ms' => round((microtime(true) - $t0) * 1000, 1),
			]));
		}

		return $this->render('pictogram/edit.html.twig', [
			'pictogram' => $pictogram,
			'form' => $form,
		]);
	}

	#[Route('/{id}', name: 'app_pictogram_delete', methods: ['POST'])]
	public function delete(Request $request, Pictogram $pictogram, EntityManagerInterface $entityManager): Response
	{
		if ($this->isCsrfTokenValid('delete' . $pictogram->getId(), $request->getPayload()->getString('_token'))) {
			$name = $pictogram->getName();
			$filePath = $pictogram->getFilePath();
			$entityManager->remove($pictogram);
			$entityManager->flush();
			$this->removePictogramFiles($filePath, $entityManager);
			$this->addFlash('success', '🗑️ Pictogramme "' . $name . '" supprimé avec succès !');
		}

		return $this->redirectToRoute('app_pictogram_index', [], Response::HTTP_SEE_OTHER);
	}


	/**
	 * Removes the image and thumbnail of a deleted pictogram, unless a recipe still points to the file
	 * (recipes keep the image URL as plain text, so deleting the file would break them and their PDFs).
	 */
	private function removePictogramFiles(?string $filePath, EntityManagerInterface $entityManager): void
	{
		if (!$filePath || !str_starts_with($filePath, 'uploads/pictograms/')) {
			return;
		}

		$name = basename($filePath);
		$used = $entityManager->getConnection()->fetchOne(
			'SELECT 1 FROM ingredient WHERE pictogram_url LIKE :p
			 UNION ALL SELECT 1 FROM utensil WHERE pictogram_url LIKE :p
			 UNION ALL SELECT 1 FROM step WHERE pictogram_url LIKE :p OR CAST(pictogram_urls AS TEXT) LIKE :p
			 LIMIT 1',
			['p' => '%/uploads/pictograms/' . $name . '%'],
		);
		if ($used !== false) {
			return;
		}

		$dir = $this->getParameter('pictogram_directory');
		@unlink($dir . '/' . $name);
		@unlink($dir . '/thumbs/' . $name);
	}

	/**
	 * Stores an uploaded image as the pictogram's file. Keeps the original when GD cannot convert it.
	 */
	private function storePictogramFile(Pictogram $pictogram, File $file): void
	{
		$dir = $this->getParameter('pictogram_directory');
		$mime = $file->getMimeType();

		$filename = uniqid() . '.png';
		$destination = $dir . DIRECTORY_SEPARATOR . $filename;
		if ($this->convertToPng($file->getPathname(), $destination, $mime)) {
			$thumbDir = $dir . '/thumbs';
			if (!is_dir($thumbDir)) mkdir($thumbDir, 0755, true);
			$this->createThumbnail($destination, $thumbDir . '/' . $filename, 70);
			$pictogram->setFilePath('uploads/pictograms/' . $filename);
			$pictogram->setFormat('png');

			return;
		}

		$extension = $file->guessExtension() ?? 'bin';
		$file->move($dir, $origFilename = uniqid() . '.' . $extension);
		$pictogram->setFilePath('uploads/pictograms/' . $origFilename);
		$pictogram->setFormat($extension);
	}

	/**
	 * Try to convert a raster image to PNG using GD. Returns true on success.
	 */
	private function convertToPng(string $sourcePath, string $destinationPath, ?string $mime): bool
	{
		try {
			switch ($mime) {
				case 'image/jpeg':
				case 'image/jpg':
					$src = @imagecreatefromjpeg($sourcePath);
					break;

				case 'image/png':
					$src = @imagecreatefrompng($sourcePath);
					break;

				case 'image/gif':
					$src = @imagecreatefromgif($sourcePath);
					break;

				case 'image/webp':
					$src = @imagecreatefromwebp($sourcePath);
					break;

				default:
					return false;
			}

			if (!$src) {
				return false;
			}

			$srcW = imagesx($src);
			$srcH = imagesy($src);

			if ($srcW <= 0 || $srcH <= 0) {
				unset($src);
				return false;
			}

			$finalSize = 256;

			$canvas = imagecreatetruecolor($finalSize, $finalSize);
			if (!$canvas) {
				unset($src);
				return false;
			}

			$white = imagecolorallocate($canvas, 255, 255, 255);
			imagefilledrectangle($canvas, 0, 0, $finalSize, $finalSize, $white);

			$ratio = min($finalSize / $srcW, $finalSize / $srcH);
			$newW = (int) ($srcW * $ratio);
			$newH = (int) ($srcH * $ratio);

			$dstX = (int) (($finalSize - $newW) / 2);
			$dstY = (int) (($finalSize - $newH) / 2);

			imagecopyresampled(
				$canvas,
				$src,
				$dstX,
				$dstY,
				0,
				0,
				$newW,
				$newH,
				$srcW,
				$srcH
			);

			$ok = imagepng($canvas, $destinationPath, 9);

			unset($src, $canvas);

			return $ok;
		} catch (\Throwable) {
			return false;
		}
	}


	/**
	 * Create a PNG thumbnail from a raster image using GD (preserves transparency when possible).
	 * Returns true on success.
	 */
	private function createThumbnail(string $sourcePath, string $thumbnailPath, int $size = 70): bool
	{
		if (!file_exists($sourcePath)) {
			return false;
		}

		$src = @imagecreatefrompng($sourcePath);
		if (!$src) {
			return false;
		}

		$canvas = imagecreatetruecolor($size, $size);
		if (!$canvas) {
			return false;
		}

		// Canvas carré blanc
		$white = imagecolorallocate($canvas, 255, 255, 255);
		imagefilledrectangle($canvas, 0, 0, $size, $size, $white);

		$srcW = imagesx($src);
		$srcH = imagesy($src);

		if ($srcW <= 0 || $srcH <= 0) {
			return false;
		}

		$ratio = min($size / $srcW, $size / $srcH);
		$newW = (int) ($srcW * $ratio);
		$newH = (int) ($srcH * $ratio);

		$dstX = (int) (($size - $newW) / 2);
		$dstY = (int) (($size - $newH) / 2);

		imagecopyresampled(
			$canvas,
			$src,
			$dstX,
			$dstY,
			0,
			0,
			$newW,
			$newH,
			$srcW,
			$srcH
		);

		$ok = imagepng($canvas, $thumbnailPath, 9);

		unset($src, $canvas);

		return $ok;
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
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function fileLogContext(?File $file): array
	{
		if ($file === null) {
			return [
				'original_filename' => null,
				'mime_type' => null,
				'file_size' => null,
			];
		}

		$originalName = method_exists($file, 'getClientOriginalName')
			? $file->getClientOriginalName()
			: $file->getFilename();

		return [
			'original_filename' => $this->previewText($originalName, 120),
			'mime_type' => $file->getMimeType(),
			'file_size' => $file->getSize(),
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

	private function downloadExternalImage(string $url, HttpClientInterface $http): File
	{
		if (str_starts_with($url, 'data:image/')) {
			if (!preg_match('#^data:image/png;base64,(.+)$#s', $url, $matches)) {
				throw new \RuntimeException('Image composite invalide.');
			}
			$path = tempnam(sys_get_temp_dir(), 'picto_') . '.png';
			register_shutdown_function(static fn () => @unlink($path)); // temp copy, removed after the request
			$data = base64_decode($matches[1], true);
			if ($data === false || file_put_contents($path, $data) === false) {
				throw new \RuntimeException('Impossible de préparer l’image composite.');
			}
			return new File($path);
		}

		$parts = parse_url($url);

		if (($parts['scheme'] ?? null) !== 'https') {
			throw new \RuntimeException('URL externe non sécurisée.');
		}

		$host = $parts['host'] ?? null;

		if (!ImageHosts::isAllowed($host)) {
			throw new \RuntimeException('Domaine image non autorisé : ' . ($host ?? 'inconnu'));
		}

		$response = $http->request('GET', $url, [
			'headers' => [
				'User-Agent' => 'PictoRecette/1.0',
				'Accept' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8',
			],
			'timeout' => 15,
			'max_duration' => 30,
			'max_redirects' => 3,
		]);

		$statusCode = $response->getStatusCode();

		if ($statusCode === 429) {
			throw new \RuntimeException(
				'Wikimedia a temporairement limité les téléchargements. Réessaie dans quelques minutes.'
			);
		}

		if ($statusCode !== 200) {
			throw new \RuntimeException('Status HTTP image externe : ' . $statusCode);
		}

		$headers = $response->getHeaders(false);
		$contentType = $headers['content-type'][0] ?? '';

		if (str_contains($contentType, ';')) {
			$contentType = trim(explode(';', $contentType)[0]);
		}

		$allowedMimeTypes = [
			'image/jpeg',
			'image/png',
			'image/webp',
			'image/gif',
		];

		if (!in_array($contentType, $allowedMimeTypes, true)) {
			throw new \RuntimeException('Type de fichier non autorisé : ' . $contentType);
		}

		$extensions = [
			'image/jpeg' => 'jpg',
			'image/png' => 'png',
			'image/webp' => 'webp',
			'image/gif' => 'gif',
		];

		$extension = $extensions[$contentType] ?? 'img';

		$tempPath = tempnam(sys_get_temp_dir(), 'picto_');

		if ($tempPath === false) {
			throw new \RuntimeException('Impossible de créer le fichier temporaire.');
		}

		$tempPathWithExtension = $tempPath . '.' . $extension;
		register_shutdown_function(static fn () => @unlink($tempPathWithExtension)); // temp copy, removed after the request

		// Read by chunks and stop at the cap: a huge file must not fill PHP memory
		$content = '';
		foreach ($http->stream($response) as $chunk) {
			$content .= $chunk->getContent();
			if (strlen($content) > RemoteImageDownloader::MAX_BYTES) {
				$response->cancel();
				throw new \RuntimeException('Image trop volumineuse (5 Mo maximum).');
			}
		}
		file_put_contents($tempPathWithExtension, $content);

		@unlink($tempPath);

		return new File($tempPathWithExtension);
	}
}
