<?php

declare(strict_types=1);

namespace App\Controller;

use App\Project\Project;
use App\Project\ProjectRepository;
use App\SearchConsole\SearchConsoleStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SearchConsoleEvidenceController extends AbstractController
{
    #[Route('/projects/{slug}/search-console/evidence/{id}', name: 'app_search_console_evidence', requirements: [
        'slug' => Project::SLUG_PATTERN,
        'id' => '[1-9][0-9]{0,17}',
    ], methods: ['GET'])]
    public function __invoke(string $slug, int $id, ProjectRepository $projects, SearchConsoleStore $store): Response
    {
        $project = $projects->findBySlug($slug);
        $snapshot = $project === null ? null : $store->evidence($project, $id);
        if ($snapshot === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('search_console_evidence.html.twig', [
            'project' => $project,
            'snapshot' => $snapshot,
            'navigation' => $projects->listForNavigation(),
        ]);
    }
}
