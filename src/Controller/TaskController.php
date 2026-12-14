<?php

namespace App\Controller;

use App\Repository\TaskFilter;
use App\Repository\TaskRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TaskController extends AbstractController
{
    private const PER_PAGE = 30;

    public function __construct(private readonly TaskRepository $tasks)
    {
    }

    #[Route('/tasks', name: 'task_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $filter = TaskFilter::fromRequest($request);
        $page = max(1, $request->query->getInt('page', 1));
        $result = $this->tasks->search($filter, $page, self::PER_PAGE);

        return $this->render('task/list.html.twig', [
            'filter' => $filter,
            'query' => $filter->toQuery(),
            'states' => TaskRepository::STATES,
            'items' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
        ]);
    }

    #[Route('/tasks/{id}', name: 'task_show', methods: ['GET'])]
    public function show(string $id): Response
    {
        $task = $this->tasks->find($id);
        if ($task === null) {
            throw $this->createNotFoundException('Task not found');
        }

        return $this->render('task/show.html.twig', ['task' => $task]);
    }
}
