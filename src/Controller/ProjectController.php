<?php

declare(strict_types=1);

namespace App\Controller;

use App\Brief\DailyBriefStore;
use App\Ga4\Ga4Store;
use App\Operations\OperationsStore;
use App\ProductMetrics\ProductMetricsRead;
use App\Project\Project;
use App\Project\ProjectRepository;
use App\Recommendation\RecommendationStore;
use App\SearchConsole\SearchConsoleStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProjectController extends AbstractController
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly OperationsStore $operations,
        private readonly SearchConsoleStore $searchConsole,
        private readonly DailyBriefStore $dailyBriefs,
        private readonly Ga4Store $ga4,
        private readonly ProductMetricsRead $productMetrics,
        private readonly RecommendationStore $recommendations,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(): Response
    {
        $navigation = $this->projects->listForNavigation();

        if ($navigation === []) {
            return $this->render('projects.html.twig', [
                'project' => null,
                'navigation' => [],
                'operations' => null,
                'searchConsole' => null,
                'dailyBrief' => null,
                'ga4' => null,
                'productMetrics' => [],
                'recommendations' => [],
            ]);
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
            'operations' => $this->operations->dashboard($project),
            'searchConsole' => $this->searchConsole->dashboard($project),
            'dailyBrief' => $this->dailyBriefs->latest($project),
            'ga4' => $this->ga4->dashboard($project),
            'productMetrics' => $this->productMetrics->dashboard($project),
            'recommendations' => $this->recommendations->forProject($project),
        ]);
    }
}
