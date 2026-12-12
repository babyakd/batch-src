<?php

declare(strict_types=1);

namespace Yokai\Batch\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Yokai\Batch\BatchStatus;
use Yokai\Batch\Clock\SystemClock;
use Yokai\Batch\Exception\CannotDeleteLogsException;
use Yokai\Batch\Exception\CannotRemoveJobExecutionException;
use Yokai\Batch\Exception\CannotStoreJobExecutionException;
use Yokai\Batch\Exception\JobExecutionNotFoundException;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory;
use Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface;
use Yokai\Batch\JobExecution;
use Yokai\Batch\Logger\InMemoryJobExecutionLogger;
use Yokai\Batch\Logger\NullJobExecutionLogger;
use Yokai\Batch\Serializer\JobExecutionSerializerInterface;
use Yokai\Batch\Serializer\JsonJobExecutionSerializer;
use Yokai\Batch\Storage\FilesystemJobExecutionStorage;
use Yokai\Batch\Storage\Query;
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\Storage\SortDirection;
use Yokai\Batch\Test\Storage\JobExecutionStorageTestTrait;

final class FilesystemJobExecutionStorageTest extends TestCase
{
    use JobExecutionStorageTestTrait;

    private const STORAGE_DIR = ARTIFACT_DIR . '/filesystem-storage';
    private const READONLY_STORAGE_DIR = ARTIFACT_DIR . '/filesystem-storage-readonly';

    private Stub&JobExecutionSerializerInterface $serializer;

    public static function setUpBeforeClass(): void
    {
        \mkdir(self::READONLY_STORAGE_DIR);
        \mkdir(self::READONLY_STORAGE_DIR . '/export');
        \file_put_contents(self::READONLY_STORAGE_DIR . '/export/123456789.txt', 'export/123456789');
        \chmod(self::READONLY_STORAGE_DIR . '/export/123456789.txt', 555);
        \chmod(self::READONLY_STORAGE_DIR . '/export', 0555);
    }

    protected function setUp(): void
    {
        $this->serializer = $this->createStub(JobExecutionSerializerInterface::class);
        $this->serializer->method('extension')
            ->willReturn('txt');
    }

    private function createSerializerMock(): MockObject&JobExecutionSerializerInterface
    {
        $serializer = $this->createMock(JobExecutionSerializerInterface::class);
        $serializer->method('extension')
            ->willReturn('txt');

        return $serializer;
    }

    private function createStorage(
        string $dir = self::STORAGE_DIR,
        JobExecutionSerializerInterface|null $serializer = null,
        JobExecutionLoggerFactoryInterface|null $loggerFactory = null,
    ): FilesystemJobExecutionStorage {
        return new FilesystemJobExecutionStorage(
            $serializer ?? $this->serializer,
            $loggerFactory ?? new NullJobExecutionLoggerFactory(),
            $dir,
        );
    }

    /**
     * A root job execution, which logs reference is given.
     */
    private static function createRootWithLogs(string $id, string $jobName, string $logsReference): JobExecution
    {
        $logger = new InMemoryJobExecutionLogger(new SystemClock(), $logsReference);

        return JobExecution::createRoot($id, $jobName, $logger);
    }

    /**
     * A logger factory that records the logs it is asked to delete, and fails for the references given.
     */
    private static function createLogsDeletionSpy(string ...$undeletable): JobExecutionLoggerFactoryInterface
    {
        return new class($undeletable) implements JobExecutionLoggerFactoryInterface {
            /**
             * @var list<string>
             */
            public array $deleted = [];

            /**
             * @param list<string> $undeletable
             */
            public function __construct(
                private readonly array $undeletable,
            ) {
            }

            public function create(string $jobExecutionId): InMemoryJobExecutionLogger
            {
                return new InMemoryJobExecutionLogger(new SystemClock());
            }

            public function restore(string $logsReference): InMemoryJobExecutionLogger
            {
                return new InMemoryJobExecutionLogger(new SystemClock(), $logsReference);
            }

            public function delete(string $logsReference): void
            {
                if (\in_array($logsReference, $this->undeletable, true)) {
                    throw new CannotDeleteLogsException($logsReference);
                }

                $this->deleted[] = $logsReference;
            }
        };
    }

    public function testStore(): void
    {
        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());

        $serializer = $this->createSerializerMock();
        $serializer->expects(self::once())
            ->method('serialize')
            ->with($jobExecution)
            ->willReturn('serialized job execution');

        $this->createStorage(serializer: $serializer)->store($jobExecution);

        $file = self::STORAGE_DIR . '/export/123456789.txt';
        self::assertFileExists($file);
        self::assertIsReadable($file);
        self::assertSame('serialized job execution', \file_get_contents($file));
    }

    public function testStoreFileNotWritable(): void
    {
        $this->expectException(CannotStoreJobExecutionException::class);

        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());
        $serializer = $this->createSerializerMock();
        $serializer->expects(self::once())
            ->method('serialize')
            ->with($jobExecution)
            ->willReturn('serialized job execution');

        $this->createStorage(self::READONLY_STORAGE_DIR, $serializer)->store($jobExecution);
    }

    public function testStoreFilePathNotFound(): void
    {
        $this->expectException(CannotStoreJobExecutionException::class);

        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());

        $this->createStorage('/path/not/found')->store($jobExecution);
    }

    public function testRetrieve(): void
    {
        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());
        \file_put_contents(self::STORAGE_DIR . '/export/123456789.txt', 'serialized and stored job execution');

        $serializer = $this->createSerializerMock();
        $serializer->expects(self::once())
            ->method('unserialize')
            ->with('serialized and stored job execution')
            ->willReturn($jobExecution);

        self::assertSame($jobExecution, $this->createStorage(serializer: $serializer)->retrieve('export', '123456789'));
    }

    #[DataProvider('list')]
    public function testList(string $jobName, array $expectedCouples): void
    {
        $storage = $this->createStorage(
            __DIR__ . '/fixtures/filesystem-job-execution',
            new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock())),
        );

        self::assertExecutions($expectedCouples, $storage->list($jobName));
    }

    public static function list(): \Generator
    {
        yield [
            'export',
            [
                ['export', '20210920'],
                ['export', '20210922'],
            ],
        ];
        yield [
            'list',
            [
                ['list', '20210910'],
                ['list', '20210915'],
                ['list', '20210920'],
            ],
        ];
    }

    #[DataProvider('query')]
    public function testQueryWithProvider(QueryBuilder $query, array $expectedCouples): void
    {
        $storage = $this->createStorage(
            __DIR__ . '/fixtures/filesystem-job-execution',
            new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock())),
        );

        self::assertExecutions($expectedCouples, $storage->query($query->getQuery()));
        self::assertCount($storage->count($query->getQuery()), $expectedCouples);
    }

    public static function query(): \Generator
    {
        yield 'No filter' => [
            new QueryBuilder(),
            [
                ['export', '20210920'],
                ['export', '20210922'],
                ['list', '20210910'],
                ['list', '20210915'],
                ['list', '20210920'],
            ],
        ];
        yield 'Filter ids' => [
            (new QueryBuilder())
                ->ids(['20210920']),
            [
                ['export', '20210920'],
                ['list', '20210920'],
            ],
        ];
        yield 'Filter job names' => [
            (new QueryBuilder())
                ->jobs(['list']),
            [
                ['list', '20210910'],
                ['list', '20210915'],
                ['list', '20210920'],
            ],
        ];
        yield 'Filter statuses' => [
            (new QueryBuilder())
                ->statuses([BatchStatus::Failed]),
            [
                ['list', '20210910'],
            ],
        ];
        yield 'Order by start ASC' => [
            (new QueryBuilder())
                ->sort(SortDirection::StartAsc),
            [
                ['list', '20210910'],
                ['list', '20210915'],
                ['export', '20210920'],
                ['list', '20210920'],
                ['export', '20210922'],
            ],
        ];
        yield 'Order by start DESC' => [
            (new QueryBuilder())
                ->sort(SortDirection::StartDesc),
            [
                ['export', '20210922'],
                ['list', '20210920'],
                ['export', '20210920'],
                ['list', '20210915'],
                ['list', '20210910'],
            ],
        ];
        yield 'Order by end ASC' => [
            (new QueryBuilder())
                ->sort(SortDirection::EndAsc),
            [
                ['list', '20210910'],
                ['list', '20210915'],
                ['export', '20210920'],
                ['list', '20210920'],
                ['export', '20210922'],
            ],
        ];
        yield 'Order by end DESC' => [
            (new QueryBuilder())
                ->sort(SortDirection::EndDesc),
            [
                ['export', '20210922'],
                ['list', '20210920'],
                ['export', '20210920'],
                ['list', '20210915'],
                ['list', '20210910'],
            ],
        ];
        yield 'Filter start time lower boundary' => [
            (new QueryBuilder())
                ->startTime(new \DateTimeImmutable('2021-09-20T10:35:48+0200'), null),
            [
                ['export', '20210920'],
                ['export', '20210922'],
                ['list', '20210920'],
            ],
        ];
        yield 'Filter start time upper boundary' => [
            (new QueryBuilder())
                ->startTime(null, new \DateTimeImmutable('2021-09-20T10:35:50+0200')),
            [
                ['export', '20210920'],
                ['list', '20210910'],
                ['list', '20210915'],
            ],
        ];
        yield 'Filter start time boundaries' => [
            (new QueryBuilder())
                ->startTime(
                    new \DateTimeImmutable('2021-09-20T10:35:48+0200'),
                    new \DateTimeImmutable('2021-09-20T10:35:50+0200'),
                ),
            [
                ['export', '20210920'],
            ],
        ];
        yield 'Filter end time lower boundary' => [
            (new QueryBuilder())
                ->endTime(new \DateTimeImmutable('2021-09-20T10:35:48+0200'), null),
            [
                ['export', '20210920'],
                ['export', '20210922'],
                ['list', '20210920'],
            ],
        ];
        yield 'Filter end time upper boundary' => [
            (new QueryBuilder())
                ->endTime(null, new \DateTimeImmutable('2021-09-20T10:35:50+0200')),
            [
                ['export', '20210920'],
                ['list', '20210910'],
                ['list', '20210915'],
            ],
        ];
        yield 'Filter end time boundaries' => [
            (new QueryBuilder())
                ->endTime(
                    new \DateTimeImmutable('2021-09-20T10:35:48+0200'),
                    new \DateTimeImmutable('2021-09-20T10:35:50+0200'),
                ),
            [
                ['export', '20210920'],
            ],
        ];
    }

    public function testCountIgnoresLimit(): void
    {
        $storage = $this->createStorage(
            __DIR__ . '/fixtures/filesystem-job-execution',
            new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock())),
        );

        // Fixtures contain 5 executions in total.
        // With limit(2, 0), query() must return 2 results while count() must return 5.
        $query = (new QueryBuilder())->limit(2, 0)->getQuery();

        $results = [];
        foreach ($storage->query($query) as $execution) {
            $results[] = $execution;
        }
        self::assertCount(2, $results);
        self::assertSame(5, $storage->count($query));
    }

    public function testRetrieveFilePathNotFound(): void
    {
        $this->expectException(JobExecutionNotFoundException::class);

        $this->createStorage('/path/not/found')->retrieve('123456789', 'export');
    }

    public function testRemoveFilePathNotFound(): void
    {
        $this->expectException(CannotRemoveJobExecutionException::class);

        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());
        $this->createStorage('/path/not/found')->remove($jobExecution);
    }

    public function testRemove(): void
    {
        $jobExecution = JobExecution::createRoot('will_be_removed', 'export', new NullJobExecutionLogger());

        $serializer = $this->createSerializerMock();
        $serializer->expects(self::once())
            ->method('serialize')
            ->with($jobExecution)
            ->willReturn('serialized job execution');

        $path = self::STORAGE_DIR . '/export/will_be_removed.txt';
        $storage = $this->createStorage(serializer: $serializer);
        self::assertFileDoesNotExist($path);
        $storage->store($jobExecution);
        self::assertFileExists($path);
        $storage->remove($jobExecution);
        self::assertFileDoesNotExist($path);
    }

    public function testRemoveDeletesLogs(): void
    {
        $logs = self::createLogsDeletionSpy();
        $storage = $this->createStorage(
            self::STORAGE_DIR . '/remove-logs',
            new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock())),
            $logs,
        );
        $export = self::createRootWithLogs('123', 'export', '123.log');
        $export->addChildExecution(JobExecution::createChild($export, 'extract'));
        $storage->store($export);

        $storage->remove($export);

        self::assertSame(['123.log'], $logs->deleted);
        self::assertFileDoesNotExist(self::STORAGE_DIR . '/remove-logs/export/123.json');
    }

    public function testRemoveChildDoesNotDeleteLogsOfTheRoot(): void
    {
        $logs = self::createLogsDeletionSpy();
        $storage = $this->createStorage(loggerFactory: $logs);
        $export = self::createRootWithLogs('123', 'export', '123.log');
        $export->addChildExecution($extract = JobExecution::createChild($export, 'extract'));
        @\mkdir(self::STORAGE_DIR . '/extract', 0777, true);
        \file_put_contents(self::STORAGE_DIR . '/extract/123.txt', 'serialized child job execution');

        $storage->remove($extract);

        self::assertSame([], $logs->deleted);
        self::assertFileDoesNotExist(self::STORAGE_DIR . '/extract/123.txt');
    }

    public function testRemoveWhenLogsCannotBeDeleted(): void
    {
        $storage = $this->createStorage(loggerFactory: self::createLogsDeletionSpy('123.log'));
        $export = self::createRootWithLogs('123', 'export', '123.log');
        @\mkdir(self::STORAGE_DIR . '/export', 0777, true);
        \file_put_contents(self::STORAGE_DIR . '/export/123.txt', 'serialized job execution');

        try {
            $storage->remove($export);
            self::fail('An exception should have been thrown.');
        } catch (CannotRemoveJobExecutionException $exception) {
            self::assertInstanceOf(CannotDeleteLogsException::class, $exception->getPrevious());
        }

        // the job execution stays, so its removal can be tried again
        self::assertFileExists(self::STORAGE_DIR . '/export/123.txt');
    }

    public function testRemoveFileNotWritable(): void
    {
        $this->expectException(CannotRemoveJobExecutionException::class);

        $jobExecution = JobExecution::createRoot('123456789', 'export', new NullJobExecutionLogger());
        $this->createStorage(self::READONLY_STORAGE_DIR)->remove($jobExecution);
    }

    public function testPurge(): void
    {
        $storage = $this->createStorage(
            self::STORAGE_DIR . '/purge',
            new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock())),
        );

        foreach (['20210920', '20210922'] as $id) {
            $storage->store(JobExecution::createRoot($id, 'export', new NullJobExecutionLogger()));
        }
        foreach (['20210910', '20210915', '20210920'] as $id) {
            $storage->store(JobExecution::createRoot($id, 'list', new NullJobExecutionLogger()));
        }

        // limit is ignored by purge — all 3 "list" executions must be deleted
        $storage->purge((new QueryBuilder())->jobs(['list'])->limit(1, 0)->getQuery());

        self::assertExecutions(
            [
                ['export', '20210920'],
                ['export', '20210922'],
            ],
            $storage->query((new QueryBuilder())->getQuery()),
        );
    }

    public function testPurgeDeletesLogs(): void
    {
        $logs = self::createLogsDeletionSpy();
        $storage = $this->createStorage(
            self::STORAGE_DIR . '/purge-logs',
            new JsonJobExecutionSerializer(new InMemoryJobExecutionLoggerFactory(new SystemClock())),
            $logs,
        );
        foreach ([['123', 'export'], ['456', 'import'], ['789', 'import']] as [$id, $name]) {
            $execution = self::createRootWithLogs($id, $name, "$id.log");
            $execution->addChildExecution(JobExecution::createChild($execution, 'child'));
            $storage->store($execution);
        }

        $storage->purge((new QueryBuilder())->jobs(['import'])->getQuery());

        // one deletion per root job execution
        $deleted = $logs->deleted;
        \sort($deleted);
        self::assertSame(['456.log', '789.log'], $deleted);
        self::assertExecutions([['export', '123']], $storage->query((new QueryBuilder())->getQuery()));
    }
}
