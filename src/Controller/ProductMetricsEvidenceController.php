<?php

declare(strict_types=1);

namespace App\Controller;

use App\ProductMetrics\ProductMetricsRead;
use App\Project\Project;
use App\Project\ProjectRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ProductMetricsEvidenceController extends AbstractController
{
    #[Route('/projects/{slug}/product-metrics/evidence/{id}', name: 'app_product_metrics_evidence', requirements: [
        'slug' => Project::SLUG_PATTERN,
        'id' => '[1-9][0-9]{0,17}',
    ], methods: ['GET'])]
    public function __invoke(string $slug, int $id, ProjectRepository $projects, ProductMetricsRead $metrics): Response
    {
        $project = $projects->findBySlug($slug);
        if ($project === null || ($snapshot = $metrics->evidence($project, $id)) === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('product_metrics_evidence.html.twig', [
            'project' => $project,
            'snapshot' => $snapshot,
            'navigation' => $projects->listForNavigation(),
        ]);
    }
}
