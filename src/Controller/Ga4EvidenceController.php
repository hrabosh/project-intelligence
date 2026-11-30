<?php

declare(strict_types=1);

namespace App\Controller;

use App\Project\Project;
use App\Project\ProjectRepository;
use App\Ga4\Ga4Store;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class Ga4EvidenceController extends AbstractController
{
    #[Route('/projects/{slug}/ga4/evidence/{id}', name: 'app_ga4_evidence', requirements: [
        'slug' => Project::SLUG_PATTERN,
        'id' => '[1-9][0-9]{0,17}',
    ], methods: ['GET'])]
    public function __invoke(string $slug, int $id, ProjectRepository $projects, Ga4Store $store): Response
    {
        $project = $projects->findBySlug($slug);
        $snapshot = $project === null ? null : $store->evidence($project, $id);
        if ($snapshot === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('ga4_evidence.html.twig', [
            'project' => $project,
            'snapshot' => $snapshot,
            'navigation' => $projects->listForNavigation(),
        ]);
    }
}
