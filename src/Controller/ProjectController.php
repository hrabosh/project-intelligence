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
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\Uid\Uuid;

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
            ]);
        }

        return $this->redirectToRoute('app_project', ['slug' => $navigation[0]['slug']]);
    }

    #[Route('/new-project', name: 'app_project_new', methods: ['GET', 'POST'])]
    public function create(Request $request, SluggerInterface $slugger): Response
    {
        $values = ['name' => '', 'slug' => '', 'timezone' => Project::DEFAULT_TIMEZONE];
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('project-create', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $values = [
                'name' => trim($request->request->getString('name')),
                'slug' => trim($request->request->getString('slug')),
                'timezone' => $request->request->getString('timezone'),
            ];
            if ($values['slug'] === '') {
                $values['slug'] = rtrim($slugger->slug($values['name'], '-', 'cs')->lower()->slice(0, 80)->toString(), '-');
            }

            try {
                $project = new Project(Uuid::v4()->toRfc4122(), $values['slug'], $values['name'], $values['timezone'], false);
                $this->projects->add($project);
                $this->addFlash('project_created', 'Projekt byl vytvořen.');

                return $this->redirectToRoute('app_source_settings', ['slug' => $project->slug], Response::HTTP_SEE_OTHER);
            } catch (\InvalidArgumentException $invalid) {
                $error = $invalid->getMessage();
            } catch (UniqueConstraintViolationException) {
                $error = 'Tato adresa už patří jinému projektu. Zadejte jinou část adresy.';
            }
        }

        return $this->render('project_new.html.twig', [
            'values' => $values,
            'timezones' => \DateTimeZone::listIdentifiers(),
            'error' => $error,
        ], new Response(status: $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/projects/{slug}', name: 'app_project', requirements: ['slug' => Project::SLUG_PATTERN], methods: ['GET'])]
    public function show(string $slug): Response
    {
        $project = $this->project($slug);

        return $this->render('projects.html.twig', $this->workspace($project) + [
            'operations' => $this->operations->dashboard($project),
            'searchConsole' => $this->searchConsole->dashboard($project),
            'dailyBrief' => $this->dailyBriefs->latest($project),
            'ga4' => $this->ga4->dashboard($project),
            'productMetrics' => $this->productMetrics->dashboard($project),
            'recommendations' => $this->recommendations->forProject($project),
        ]);
    }

    #[Route('/projects/{slug}/investigation', name: 'app_project_investigation', requirements: ['slug' => Project::SLUG_PATTERN], methods: ['GET'])]
    public function investigation(string $slug): Response
    {
        $project = $this->project($slug);

        return $this->render('investigation.html.twig', $this->workspace($project) + [
            'operations' => $this->operations->dashboard($project),
        ]);
    }

    #[Route('/projects/{slug}/history', name: 'app_project_history', requirements: ['slug' => Project::SLUG_PATTERN], methods: ['GET'])]
    public function history(string $slug): Response
    {
        $project = $this->project($slug);

        return $this->render('history.html.twig', $this->workspace($project) + [
            'operations' => $this->operations->dashboard($project),
            'searchConsole' => $this->searchConsole->dashboard($project),
            'ga4' => $this->ga4->dashboard($project),
            'briefHistory' => $this->dailyBriefs->history($project),
            'decisionHistory' => $this->recommendations->recentDecisions($project),
        ]);
    }

    private function project(string $slug): Project
    {
        return $this->projects->findBySlug($slug) ?? throw $this->createNotFoundException();
    }

    /** @return array{project: Project, navigation: list<array{slug: string, name: string, is_demo: bool}>} */
    private function workspace(Project $project): array
    {
        return ['project' => $project, 'navigation' => $this->projects->listForNavigation()];
    }
}
