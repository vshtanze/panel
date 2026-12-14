<?php

namespace App\Controller;

use App\Repository\TaskRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class StatsController extends AbstractController
{
    private const PERIODS = [1, 7, 30, 90];

    public function __construct(private readonly TaskRepository $tasks)
    {
    }

    #[Route('/stats', name: 'stats', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $days = $request->query->getInt('days', 7);
        if (!\in_array($days, self::PERIODS, true)) {
            $days = 7;
        }
        $nsfw = $this->tasks->nsfwHistogram($days);

        return $this->render('stats/index.html.twig', [
            'days' => $days,
            'periods' => self::PERIODS,
            'by_params' => $this->tasks->byParams($days),
            'error_codes' => $this->tasks->errorCodes($days),
            'nsfw' => $nsfw,
            'nsfw_max' => max(1, ...array_column($nsfw, 'cnt')),
            'top_users' => $this->tasks->topUsers($days),
        ]);
    }
}
