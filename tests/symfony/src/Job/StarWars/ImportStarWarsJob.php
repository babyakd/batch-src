<?php

declare(strict_types=1);

namespace Yokai\Batch\Sources\Tests\Symfony\App\Job\StarWars;

use Yokai\Batch\Bridge\Symfony\Framework\JobWithStaticNameInterface;
use Yokai\Batch\Job\AbstractDecoratedJob;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobWithChildJobs;

/**
 * Star Wars entities meta-import job.
 *  - {@see ImportStarWarsPlanetJob} : import planets
 *  - {@see ImportStarWarsSpecieJob} : import species
 *  - {@see ImportStarWarsCharacterJob} : import characters
 */
final class ImportStarWarsJob extends AbstractDecoratedJob implements JobWithStaticNameInterface
{
    public static function getJobName(): string
    {
        return 'star-wars.import';
    }

    public function __construct(JobExecutionTicker $ticker, JobExecutor $jobExecutor)
    {
        parent::__construct(
            new JobWithChildJobs($ticker, $jobExecutor, [
                // in that case, job order matters
                ImportStarWarsPlanetJob::getJobName(),
                ImportStarWarsSpecieJob::getJobName(),
                ImportStarWarsCharacterJob::getJobName(),
            ]),
        );
    }
}
