<?php

declare(strict_types=1);

namespace Yokai\Batch\Storage;

use Closure;
use DateTimeInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Exception\CannotRemoveJobExecutionException;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Exception\FilesystemException;
use Yokai\Batch\Exception\JobExecutionAlreadyFinishedException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\Exception\RuntimeException;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Serializer\JobExecutionSerializerInterface;

/**
 * This {@see JobExecutionStorageInterface} do persist {@see JobExecution} on a filesystem.
 * Every {@see JobExecution} will be stored on an individual file,
 * in a dir named with the job name : /path/to/dir/{job name}/{execution id}.{extension}.
 *
 * Example:
 *
 *     /path/to/dir/
 *     ├── import/
 *     │   └── 61519f8e0e868.json
 *     │   └── 61519f8e465a6.json
 *     ├── export/
 *     │   └── 61519f8e0f4a7.json
 *     │   └── 61519f8e46fb3.json
 *
 * A stop request is kept in the file of the execution: {@see FilesystemJobExecutionStorage::store()} reads the file
 * before writing it, to keep a request written meanwhile by another process,
 * and to never store back as pending or running an execution that has ended in the file.
 * {@see FilesystemJobExecutionStorage::storeIfRunning()} decides from the same read.
 * Both read and write the file while they hold an exclusive lock (flock) on a ".lock" file, one per job directory,
 * so that one never writes over what the other has just written.
 * A filesystem that does not support locks (some network filesystems) leaves this race open:
 * this storage is meant for development, or for a single machine with a few jobs.
 *
 * A file is written aside, then renamed: another process never reads a file that is half written.
 * The file then belongs to the last process that wrote it, and every process needs to write in the directory.
 */
final readonly class FilesystemJobExecutionStorage implements
    QueryableJobExecutionStorageInterface,
    StoppableJobExecutionStorageInterface,
    ConditionalJobExecutionStorageInterface
{
    public function __construct(
        private JobExecutionSerializerInterface $serializer,
        private string $directory,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function store(JobExecution $execution): void
    {
        try {
            $this->locked($execution->getJobName(), function () use ($execution): void {
                $this->mergeStored($execution);
                $this->executionToFile($execution);
            });
        } catch (JobExecutionAlreadyFinishedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new CannotStoreJobExecutionException($execution->getJobName(), $execution->getId(), $exception);
        }
    }

    public function storeIfRunning(JobExecution $execution): bool
    {
        try {
            return $this->locked($execution->getJobName(), function () use ($execution): bool {
                if (!$this->mergeStored($execution, ifRunning: true)) {
                    return false;
                }
                $this->executionToFile($execution);

                return true;
            });
        } catch (Throwable $exception) {
            throw new CannotStoreJobExecutionException($execution->getJobName(), $execution->getId(), $exception);
        }
    }

    public function requestStop(string $jobName, string $executionId, DateTimeInterface $requestedAt): bool
    {
        try {
            return $this->locked($jobName, function () use ($jobName, $executionId, $requestedAt): bool {
                $execution = $this->fileToExecution($this->buildFilePath($jobName, $executionId));
                $status = $execution->getStatus();
                if ($status !== BatchStatus::Pending && $status !== BatchStatus::Running) {
                    return false;
                }

                if (!$execution->isStopRequested()) {
                    $execution->setStopRequestedAt($requestedAt);
                }
                if ($status === BatchStatus::Pending) {
                    $execution->setStatus(BatchStatus::Stopped);
                    $execution->setEndTime($requestedAt);
                }
                $this->executionToFile($execution);

                return $status === BatchStatus::Pending;
            });
        } catch (Throwable $exception) {
            throw new CannotStoreJobExecutionException($jobName, $executionId, $exception);
        }
    }

    public function isStopRequested(string $jobName, string $executionId): bool
    {
        $path = $this->buildFilePath($jobName, $executionId);
        if (!\file_exists($path)) {
            return false;
        }

        try {
            return $this->fileToExecution($path)->isStopRequested();
        } catch (Throwable $exception) {
            throw RuntimeException::error($exception, \sprintf('Cannot read job execution file "%s".', $path));
        }
    }

    public function remove(JobExecution $execution): void
    {
        try {
            $path = $this->buildFilePath($execution->getJobName(), $execution->getId());
            if (!\file_exists($path)) {
                throw FilesystemException::fileNotFound($path);
            }
            if (!@\unlink($path)) {
                throw FilesystemException::cannotRemoveFile($path);
            }
        } catch (Throwable $exception) {
            throw new CannotRemoveJobExecutionException($execution->getJobName(), $execution->getId(), $exception);
        }
    }

    public function retrieve(string $jobName, string $executionId): JobExecution
    {
        try {
            $path = $this->buildFilePath($jobName, $executionId);

            return $this->fileToExecution($path);
        } catch (Throwable $exception) {
            throw new JobExecutionNotFoundException($jobName, $executionId, $exception);
        }
    }

    public function list(string $jobName): iterable
    {
        $glob = new \GlobIterator($this->buildFilePath($jobName, '*'));
        /** @var \SplFileInfo $file */
        foreach ($glob as $file) {
            try {
                yield $this->fileToExecution($file->getPathname());
            } catch (Throwable $exception) {
                $this->logger->warning(
                    'Failed to read job execution file, skipping.',
                    ['file' => $file->getPathname(), 'exception' => $exception],
                );
            }
        }
    }

    public function query(Query $query): iterable
    {
        $jobExecutions = $this->rawQuery($query);

        $order = match ($query->sort()) {
            SortDirection::StartAsc  => static fn(JobExecution $left, JobExecution $right): int => $left->getStartTime() <=> $right->getStartTime(),
            SortDirection::StartDesc => static fn(JobExecution $left, JobExecution $right): int => $right->getStartTime() <=> $left->getStartTime(),
            SortDirection::EndAsc    => static fn(JobExecution $left, JobExecution $right): int => $left->getEndTime() <=> $right->getEndTime(),
            SortDirection::EndDesc   => static fn(JobExecution $left, JobExecution $right): int => $right->getEndTime() <=> $left->getEndTime(),
            default => null,
        };

        if ($order) {
            // Executions with the same date are in a stable order, so that the pages neither repeat nor skip one
            \uasort(
                $jobExecutions,
                fn(JobExecution $left, JobExecution $right): int => $order($left, $right)
                    ?: $left->getId() <=> $right->getId(),
            );
        }

        return \array_slice($jobExecutions, $query->offset(), $query->limit());
    }

    public function count(Query $query): int
    {
        $jobExecutions = $this->rawQuery($query);

        return \count($jobExecutions);
    }

    public function purge(Query $query): void
    {
        foreach ($this->rawQuery($query) as $execution) {
            $this->remove($execution);
        }
    }

    /**
     * @return list<JobExecution>
     */
    private function rawQuery(Query $query): array
    {
        $jobExecutions = [];
        $glob = new \GlobIterator(
            \implode(DIRECTORY_SEPARATOR, [$this->directory, '**', '*']) . '.' . $this->serializer->extension(),
        );
        /** @var \SplFileInfo $file */
        foreach ($glob as $file) {
            try {
                $execution = $this->fileToExecution($file->getPathname());
            } catch (Throwable $exception) {
                $this->logger->warning(
                    'Failed to read job execution file, skipping.',
                    ['file' => $file->getPathname(), 'exception' => $exception],
                );

                continue;
            }

            $names = $query->jobs();
            if ($names !== [] && !\in_array($execution->getJobName(), $names, true)) {
                continue;
            }

            $ids = $query->ids();
            if ($ids !== [] && !\in_array($execution->getId(), $ids, true)) {
                continue;
            }

            $statuses = $query->statuses();
            if ($statuses !== [] && !\in_array($execution->getStatus(), $statuses, true)) {
                continue;
            }

            $startTime = $execution->getStartTime();
            $startDateFrom = $query->startTime()?->getFrom();
            if ($startDateFrom !== null && ($startTime === null || $startTime < $startDateFrom)) {
                continue;
            }
            $startDateTo = $query->startTime()?->getTo();
            if ($startDateTo !== null && ($startTime === null || $startTime > $startDateTo)) {
                continue;
            }

            $endTime = $execution->getEndTime();
            $endDateFrom = $query->endTime()?->getFrom();
            if ($endDateFrom !== null && ($endTime === null || $endTime < $endDateFrom)) {
                continue;
            }
            $endDateTo = $query->endTime()?->getTo();
            if ($endDateTo !== null && ($endTime === null || $endTime > $endDateTo)) {
                continue;
            }

            $heartbeat = $execution->getHeartbeatAt() ?? $startTime;
            $heartbeatFrom = $query->heartbeat()?->getFrom();
            if ($heartbeatFrom !== null && ($heartbeat === null || $heartbeat < $heartbeatFrom)) {
                continue;
            }
            $heartbeatTo = $query->heartbeat()?->getTo();
            if ($heartbeatTo !== null && ($heartbeat === null || $heartbeat > $heartbeatTo)) {
                continue;
            }

            $jobExecutions[] = $execution;
        }

        return $jobExecutions;
    }

    private function buildFilePath(string $jobName, string $executionId): string
    {
        return \implode(DIRECTORY_SEPARATOR, [$this->directory, $jobName, $executionId])
            . '.' . $this->serializer->extension();
    }

    /**
     * Run an operation that reads then writes a file of a job, while holding the lock of the job directory.
     * Without the directory, no file of the job exists yet, and without lock support, the operation runs unlocked:
     * the lock only protects a stop request from a process that writes the file at the same moment.
     *
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     */
    private function locked(string $jobName, Closure $operation): mixed
    {
        $lock = @\fopen(\implode(DIRECTORY_SEPARATOR, [$this->directory, $jobName, '.lock']), 'c');
        if ($lock === false) {
            return $operation();
        }

        try {
            \flock($lock, LOCK_EX);

            return $operation();
        } finally {
            \flock($lock, LOCK_UN);
            \fclose($lock);
        }
    }

    /**
     * The execution is read against the file, in one read, before it is written:
     * - an execution that has ended in the file, in another process, is not stored back as pending or running;
     * - a stop request written meanwhile in the file, by another process, is put in the execution, to be kept;
     * - with $ifRunning, the execution is to be written only if the one in the file is running.
     *
     * @return bool Whether the execution is to be written.
     *
     * @throws JobExecutionAlreadyFinishedException If the execution is pending or running, and has ended in the file.
     */
    private function mergeStored(JobExecution $execution, bool $ifRunning = false): bool
    {
        $unfinished = !$execution->getStatus()->isFinished();
        $path = $this->buildFilePath($execution->getJobName(), $execution->getId());
        if (!$ifRunning && !$unfinished && $execution->isStopRequested()) {
            return true;
        }

        try {
            $stored = \file_exists($path) ? $this->fileToExecution($path) : null;
        } catch (Throwable) {
            // A file that cannot be read is replaced, as it always was, but it is not known to be running
            return !$ifRunning;
        }

        if ($stored === null || ($ifRunning && $stored->getStatus() !== BatchStatus::Running)) {
            return !$ifRunning;
        }

        if ($unfinished && $stored->getStatus()->isFinished()) {
            throw new JobExecutionAlreadyFinishedException(
                $execution->getJobName(),
                $execution->getId(),
                $stored->getStatus(),
            );
        }

        if (!$execution->isStopRequested()) {
            $execution->setStopRequestedAt($stored->getStopRequestedAt());
        }

        return true;
    }

    private function executionToFile(JobExecution $execution): void
    {
        $path = $this->buildFilePath($execution->getJobName(), $execution->getId());
        $dir = \dirname($path);
        if (!\is_dir($dir) && @\mkdir($dir, 0777, true) === false) {
            throw FilesystemException::cannotCreateDir($path);
        }

        $content = $this->serializer->serialize($execution);

        // Written aside, then renamed: another process never reads a file that is half written
        $temporaryPath = $path . '.' . \bin2hex(\random_bytes(8)) . '.tmp';
        if (@\file_put_contents($temporaryPath, $content) === false || !@\rename($temporaryPath, $path)) {
            @\unlink($temporaryPath);

            throw FilesystemException::cannotWriteFile($path);
        }
    }

    private function fileToExecution(string $file): JobExecution
    {
        $content = @\file_get_contents($file);
        if ($content === false) {
            throw FilesystemException::cannotReadFile($file);
        }

        return $this->serializer->unserialize($content);
    }
}
