<?php

declare(strict_types=1);

namespace App\Brief;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class GenerateDailyBriefHandler
{
    public function __construct(
        private readonly DailyBriefStore $store,
        private readonly BriefEvidence $evidence,
        private readonly BriefPresentation $presentation,
        private readonly BriefSettings $settings,
        private readonly BriefModel $model,
    ) {
    }

    public function __invoke(GenerateDailyBrief $job): void
    {
        $run = $this->store->pending($job);
        if ($run === false) {
            return;
        }

        $evidence = $this->evidence->load(
            $job->projectId,
            $run['local_date'],
            $run['project_timezone'],
            new \DateTimeImmutable($run['cutoff_at']),
            $run['search_generation'],
            $run['ga4_generation'],
        );
        $input = $evidence['input'];
        $modelInput = $this->presentation->modelInput($input);
        $fallback = $this->presentation->fallback($input);
        $slot = $this->store->claim($job, $evidence, $modelInput, $fallback, $this->settings, (bool) $run['is_demo']);
        if ($slot === null) {
            return;
        }

        try {
            $schema = $this->presentation->schema($input);
            // The committed reservation is also the one-shot latch before this external call.
            if (!$this->store->hasLiveReservation($job)) {
                return;
            }

            $result = $this->model->generate($modelInput, $schema);
            $presentation = $result->status === 'success' && $result->json !== null
                ? $this->presentation->validate($result->json, $input)
                : null;
            $this->store->finish($job, $result, $presentation);
        } finally {
            $this->store->releaseSlot($slot);
        }
    }
}
