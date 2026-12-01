<?php

declare(strict_types=1);

namespace App\Controller;

use App\Ga4\Ga4Store;
use App\Operations\OperationsStore;
use App\ProductMetrics\ProductMetricsRead;
use App\Project\Project;
use App\Project\ProjectRepository;
use App\SearchConsole\SearchConsoleStore;
use App\Source\SourceProvider;
use App\Source\SourceSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class SourceSettingsController extends AbstractController
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly SourceSettings $settings,
        private readonly OperationsStore $operations,
        private readonly SearchConsoleStore $searchConsole,
        private readonly Ga4Store $ga4,
        private readonly ProductMetricsRead $productMetrics,
    ) {
    }

    #[Route('/projects/{slug}/sources', name: 'app_source_settings', requirements: ['slug' => Project::SLUG_PATTERN], methods: ['GET'])]
    public function show(string $slug): Response
    {
        $project = $this->editableProject($slug);

        return $this->render('source_settings.html.twig', $this->status($project) + [
            'sources' => $this->settings->view($project),
            'credential_storage_ready' => $this->settings->isEnabled(),
            'search_types' => SourceSettings::SEARCH_TYPES,
            'devices' => SourceSettings::DEVICES,
        ]);
    }

    #[Route('/projects/{slug}/source-status', name: 'app_project_source_status', requirements: ['slug' => Project::SLUG_PATTERN], methods: ['GET'])]
    public function sourceStatus(string $slug): Response
    {
        $project = $this->projects->findBySlug($slug) ?? throw $this->createNotFoundException();
        if (!$project->isDemo) {
            return $this->redirectToRoute('app_source_settings', ['slug' => $project->slug]);
        }

        return $this->render('source_settings.html.twig', $this->status($project) + ['sources' => []]);
    }

    /** @return array<string, mixed> */
    private function status(Project $project): array
    {
        return [
            'project' => $project,
            'navigation' => $this->projects->listForNavigation(),
            'operations' => $this->operations->dashboard($project),
            'searchConsole' => $this->searchConsole->dashboard($project),
            'ga4' => $this->ga4->dashboard($project),
            'productMetrics' => $this->productMetrics->dashboard($project),
        ];
    }

    #[Route('/projects/{slug}/sources/{source}', name: 'app_source_save', requirements: [
        'slug' => Project::SLUG_PATTERN,
        'source' => 'better-stack|search-console|ga4',
    ], methods: ['POST'])]
    public function save(string $slug, string $source, Request $request): Response
    {
        $project = $this->editableProject($slug);
        if (!$this->isCsrfTokenValid('source-'.$project->id.'-'.$source, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $provider = SourceProvider::from($source);
        try {
            $this->settings->save($project, $provider, $request->request->all());
            $this->addFlash('source_success_'.$source, $provider->label().' · Nastavení uloženo. Další import zařadí plánovač.');
        } catch (\InvalidArgumentException $failure) {
            $this->addFlash('source_error_'.$source, $provider->label().' · '.$failure->getMessage());
        }

        return $this->redirectToRoute('app_source_settings', ['slug' => $project->slug, '_fragment' => $source], Response::HTTP_SEE_OTHER);
    }

    private function editableProject(string $slug): Project
    {
        $project = $this->projects->findBySlug($slug);
        if ($project === null || $project->isDemo) {
            throw $this->createNotFoundException();
        }

        return $project;
    }
}
