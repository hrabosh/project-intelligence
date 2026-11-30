<?php

declare(strict_types=1);

namespace App\Controller;

use App\Project\Project;
use App\Project\ProjectRepository;
use App\Recommendation\RecommendationDecision;
use App\Recommendation\RecommendationStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class RecommendationController extends AbstractController
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly RecommendationStore $recommendations,
    ) {
    }

    #[Route('/projects/{slug}/recommendations/{id}', name: 'app_recommendation_detail', requirements: [
        'slug' => Project::SLUG_PATTERN,
        'id' => '[1-9][0-9]{0,17}',
    ], methods: ['GET'])]
    public function detail(string $slug, int $id): Response
    {
        $project = $this->project($slug);
        $recommendation = $this->recommendations->find($project, $id);
        if ($recommendation === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('recommendation_detail.html.twig', [
            'project' => $project,
            'recommendation' => $recommendation,
            'history' => $this->recommendations->history($project, $id),
            'navigation' => $this->projects->listForNavigation(),
        ]);
    }

    #[Route('/projects/{slug}/recommendations/{id}/decision', name: 'app_recommendation_decide', requirements: [
        'slug' => Project::SLUG_PATTERN,
        'id' => '[1-9][0-9]{0,17}',
    ], methods: ['POST'])]
    public function decide(Request $request, string $slug, int $id): Response
    {
        $project = $this->project($slug);
        if ($this->recommendations->find($project, $id) === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('recommendation-'.$project->id.'-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $decision = RecommendationDecision::tryFrom($request->request->getString('decision'));
        $version = filter_var($request->request->getString('version'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reason = $request->request->getString('reason');
        $until = $decision === RecommendationDecision::Defer ? $request->request->getString('deferred_until') : null;
        if ($decision === null || !is_int($version) || !mb_check_encoding($reason, 'UTF-8')
            || str_contains($reason, "\0") || mb_strlen($reason) > 500
        ) {
            $this->addFlash('recommendation_error', 'Zkontrolujte rozhodnutí, případné budoucí datum a délku důvodu.');

            return $this->back($slug, $id);
        }

        $reason = trim($reason);
        $actor = $this->getUser();
        if ($actor === null) {
            throw $this->createAccessDeniedException();
        }
        $result = $this->recommendations->decide($project, $id, $version, $decision, $until, $reason === '' ? null : $reason, $actor->getUserIdentifier());
        match ($result) {
            'missing' => throw $this->createNotFoundException(),
            'stale' => $this->addFlash('recommendation_error', 'Doporučení se mezitím změnilo. Zkontrolujte poslední stav.'),
            'invalid' => $this->addFlash('recommendation_error', 'Toto rozhodnutí není v aktuálním stavu dostupné nebo odložení vyžaduje budoucí datum.'),
            'unchanged' => $this->addFlash('recommendation_success', 'Doporučení už má požadovaný stav.'),
            'updated' => $this->addFlash('recommendation_success', 'Rozhodnutí bylo uloženo.'),
        };

        return $this->back($slug, $id);
    }

    private function project(string $slug): Project
    {
        $project = $this->projects->findBySlug($slug);
        if ($project === null) {
            throw $this->createNotFoundException();
        }

        return $project;
    }

    private function back(string $slug, int $id): Response
    {
        return $this->redirectToRoute('app_recommendation_detail', ['slug' => $slug, 'id' => $id], Response::HTTP_SEE_OTHER);
    }
}
