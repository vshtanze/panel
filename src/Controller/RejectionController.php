<?php

namespace App\Controller;

use App\Repository\TaskRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class RejectionController extends AbstractController
{
    private const PER_PAGE = 50;

    public function __construct(private readonly TaskRepository $tasks)
    {
    }

    #[Route('/rejections', name: 'rejections', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $q = $request->query->get('q');
        $page = max(1, $request->query->getInt('page', 1));
        $result = $this->tasks->rejections($page, self::PER_PAGE, \is_string($q) ? $q : null);

        return $this->render('rejection/index.html.twig', [
            'q' => $q,
            'items' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
        ]);
    }
}
