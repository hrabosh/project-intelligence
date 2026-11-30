<?php

declare(strict_types=1);

namespace App\Controller;

use App\Project\Project;
use App\Project\ProjectRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProjectController extends AbstractController
{
    public function __construct(private readonly ProjectRepository $projects)
    {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(): Response
    {
        $navigation = $this->projects->listForNavigation();

        if ($navigation === []) {
            return $this->render('projects.html.twig', ['project' => null, 'navigation' => []]);
        }

        return $this->redirectToRoute('app_project', ['slug' => $navigation[0]['slug']]);
    }

    #[Route('/projects/{slug}', name: 'app_project', requirements: ['slug' => Project::SLUG_PATTERN], methods: ['GET'])]
    public function show(string $slug): Response
    {
        $project = $this->projects->findBySlug($slug);

        if ($project === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('projects.html.twig', [
            'project' => $project,
            'navigation' => $this->projects->listForNavigation(),
        ]);
    }
}
