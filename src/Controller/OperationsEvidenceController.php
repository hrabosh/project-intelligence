<?php

declare(strict_types=1);

namespace App\Controller;

use App\Operations\OperationsStore;
use App\Project\Project;
use App\Project\ProjectRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class OperationsEvidenceController extends AbstractController
{
    #[Route('/projects/{slug}/operations/evidence/{id}', name: 'app_operations_evidence', requirements: [
        'slug' => Project::SLUG_PATTERN,
        'id' => '[1-9][0-9]{0,17}',
    ], methods: ['GET'])]
    public function __invoke(string $slug, int $id, ProjectRepository $projects, OperationsStore $operations): Response
    {
        $project = $projects->findBySlug($slug);
        $snapshot = $project === null ? null : $operations->evidence($project, $id);

        if ($snapshot === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('operations_evidence.html.twig', [
            'project' => $project,
            'snapshot' => $snapshot,
            'navigation' => $projects->listForNavigation(),
        ]);
    }
}
