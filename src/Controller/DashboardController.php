<?php

namespace App\Controller;

use App\Infra\RabbitApi;
use App\Repository\TaskRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    public function __construct(
        private readonly TaskRepository $tasks,
        private readonly RabbitApi $rabbit,
    ) {
    }

    #[Route('/', name: 'dashboard', methods: ['GET'])]
    public function index(): Response
    {
        $hourly = $this->tasks->hourly();

        return $this->render('dashboard/index.html.twig', [
            'rabbit' => $this->rabbit->queues(),
            'workers' => $this->tasks->workers(),
            'overview' => $this->tasks->overview(24),
            'hourly' => $hourly,
            'hourly_max' => max(1, ...array_map(static fn ($r) => (int) $r['created'], $hourly)),
            'latest' => $this->tasks->latestDone(12),
        ]);
    }
}
