<?php

namespace App\Job\Import;

use Yokai\Batch\Bridge\Symfony\Framework\JobWithStaticNameInterface;
use Yokai\Batch\Job\AbstractDecoratedJob;
use Yokai\Batch\Job\JobExecutionTicker;
use Yokai\Batch\Job\JobExecutor;
use Yokai\Batch\Job\JobWithChildJobs;

final class ImportStarWarsJob extends AbstractDecoratedJob implements JobWithStaticNameInterface
{
    public static function getJobName(): string
    {
        return 'starwars_import';
    }

    public function __construct(JobExecutionTicker $ticker, JobExecutor $jobExecutor)
    {
        parent::__construct(
            new JobWithChildJobs($ticker, $jobExecutor, [
                ImportStarWarsPlanetJob::getJobName(),
                ImportStarWarsSpecieJob::getJobName(),
                ImportStarWarsCharacterJob::getJobName(),
            ]),
        );
    }
}
