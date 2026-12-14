<?php

namespace App\Controller;

use App\Infra\S3Client;
use App\Infra\Thumbnails;
use App\Repository\TaskRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves generated images from the private S3 bucket through the panel
 * (the browser never talks to S3 directly).
 */
final class ImageController extends AbstractController
{
    public function __construct(
        private readonly TaskRepository $tasks,
        private readonly S3Client $s3,
        private readonly Thumbnails $thumbnails,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/image/{id}', name: 'task_image', methods: ['GET'])]
    public function full(string $id): Response
    {
        $key = $this->objectKey($id);
        try {
            $bytes = $this->s3->getObject($key);
        } catch (\Throwable $e) {
            $this->logger->error('S3 read failed', ['key' => $key, 'error' => $e->getMessage()]);

            return new Response('Image unavailable', Response::HTTP_BAD_GATEWAY);
        }

        return new Response($bytes, Response::HTTP_OK, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }

    #[Route('/image/{id}/thumb', name: 'task_thumb', methods: ['GET'])]
    public function thumb(string $id): Response
    {
        $key = $this->objectKey($id);
        try {
            $path = $this->thumbnails->path($key, fn (): string => $this->s3->getObject($key));
        } catch (\Throwable $e) {
            $this->logger->error('Thumbnail failed', ['key' => $key, 'error' => $e->getMessage()]);

            return new Response('Image unavailable', Response::HTTP_BAD_GATEWAY);
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'image/jpeg');
        $response->headers->set('Cache-Control', 'private, max-age=31536000, immutable');

        return $response;
    }

    private function objectKey(string $id): string
    {
        $task = $this->tasks->find($id);
        if ($task === null || $task['state'] !== 'DONE' || empty($task['object_key'])) {
            throw $this->createNotFoundException('No image for this task');
        }

        return $task['object_key'];
    }
}
