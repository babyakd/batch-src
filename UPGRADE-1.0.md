# UPGRADE FROM 0.8 to 1.0

If you are upgrading from 0.7, follow the [0.7 to 0.8 upgrade guide](UPGRADE-0.8.md) first.

## Requirements

All `yokai/batch*` packages must be upgraded together: they now require each other with `^1.0.0`.

PHP, Symfony and Doctrine requirements are the same as in 0.8.

`yokai/batch` now requires `psr/clock` (interfaces only), see [dates come from a PSR-20 clock](#dates-come-from-a-psr-20-clock-breaking).

## Code changes

### New field: `JobExecution::$launchedAt`

`JobExecution` now tracks when a job was launched (i.e. when `JobLauncherInterface::launch()` was
called), separately from when it started executing.

Two new methods are available:

```php
$execution->getLaunchedAt(): ?DateTimeInterface   // null if not launched yet
$execution->setLaunchedAt(?DateTimeInterface)     // immutable once set, throws ImmutablePropertyException
```

If you create executions through `JobExecutionFactory::create()` (the recommended way), `launchedAt`
is set automatically. No action required.

#### Data migration — `DoctrineDBALJobExecutionStorage`

A new nullable column `launched_at` (datetime) must be added to the job execution table (default:
`yokai_batch_job_execution`).

**Option A — use the built-in `setup()` method**

Call `SetupableJobExecutionStorageInterface::setup()` on the storage service. It is idempotent and
will add the missing column and index without touching existing data.

```php
/** @var \Yokai\Batch\Bridge\Doctrine\DBAL\DoctrineDBALJobExecutionStorage $storage */
$storage->setup();
```

Via the Symfony console command (if `batch-symfony-console` is installed):

```bash
bin/console yokai:batch:setup-storage
```

**Option B — manual migration**

```sql
ALTER TABLE yokai_batch_job_execution
    ADD COLUMN launched_at DATETIME DEFAULT NULL;

CREATE INDEX IDX_yokai_batch_job_execution_launched_at
    ON yokai_batch_job_execution (launched_at);
```

Adapt the column type (`DATETIME`, `TIMESTAMP`, etc.) and the index name to your database platform
and naming conventions.

**Backfill existing rows**

After the column is added, existing rows have `launched_at = NULL`. Backfill them using
`start_time` as a reasonable approximation of when the job was launched:

```sql
UPDATE yokai_batch_job_execution
SET launched_at = start_time
WHERE launched_at IS NULL
  AND start_time IS NOT NULL;
```

#### Data migration — `FilesystemJobExecutionStorage`

Existing JSON files on disk load without error (the deserializer treats a missing `launchedAt` key
as `null`), but the field will remain `null` for all historical executions unless you backfill it.

Use `jq` to add `launchedAt` from `startTime` to every existing file in your batch directory
(default: `var/batch`):

```bash
find var/batch -name '*.json' | while read -r file; do
    jq 'if .launchedAt == null then .launchedAt = .startTime else . end' "$file" > "$file.tmp" \
        && mv "$file.tmp" "$file"
done
```

Adjust the path (`var/batch`) to match your configured storage directory.

---

### Logger architecture refactoring (BREAKING)

The monolithic `JobExecutionLogger` class and `BatchLogger` class have been removed and replaced by
a small, pluggable interface hierarchy.

#### Removed classes

| 0.x class | Replacement |
|-----------|-------------|
| `Yokai\Batch\JobExecutionLogger` | `Yokai\Batch\Logger\InMemoryJobExecutionLogger` |
| `Yokai\Batch\Logger\BatchLogger` | `Yokai\Batch\Logger\YokaiBatchLogger` |
| `Yokai\Batch\JobExecutionLogs` | No direct equivalent — logs are now managed by `JobExecutionLoggerInterface` |

#### New interfaces and classes

| Class / Interface | Description |
|-------------------|-------------|
| `Yokai\Batch\Logger\JobExecutionLoggerInterface` | PSR-3 logger + `getReference()`, `getLogs()`, `getLogsContent()` |
| `Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface` | Creates and restores loggers, deletes logs (`create(string $id)` / `restore(string $ref)` / `delete(string $ref)`) |
| `Yokai\Batch\Logger\InMemoryJobExecutionLogger` | Accumulates logs in-memory, stored with the job execution (the 0.x behaviour) |
| `Yokai\Batch\Logger\NullJobExecutionLogger` | Discards all logs — useful in tests |
| `Yokai\Batch\Logger\File\FileJobExecutionLogger` | Writes logs to a local file, one per job execution |
| `Yokai\Batch\Logger\File\LogDirectory` | The directory of the log files: names, reads and deletes them |
| `Yokai\Batch\Logger\File\LogLineFormatter` | Formats the lines of the in-memory and file loggers |
| `Yokai\Batch\Factory\JobExecutionLoggerFactory\FileJobExecutionLoggerFactory` | Factory for the file logger (registered by default by the Symfony bundle) |
| `Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory` | Factory for the in-memory logger |
| `Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory` | Factory for the null logger |
| `Yokai\Batch\Logger\YokaiBatchLogger` | Replaces `BatchLogger` — PSR-3 event listener that forwards logs to the active execution logger |
| `Yokai\Batch\Exception\CannotDeleteLogsException` | Thrown by `JobExecutionLoggerFactoryInterface::delete()` when logs exist but cannot be deleted |

#### Lines of the in-memory logger

The `InMemoryJobExecutionLogger` writes the same lines as the 0.x `JobExecutionLogger`
(`[2026-12-12 13:14:15] INFO: message {"context":"as JSON"}`), except that:

- a message on several lines is written on one line (new lines are replaced by a space),
  so that `getLogs()` returns one line per log;
- a context that cannot be encoded to JSON (invalid UTF-8 sequences, `NAN`, resources…) no longer throws
  `JsonException`, which made the job fail: invalid UTF-8 sequences are replaced by `\ufffd`,
  values that cannot be encoded by `null` (or `0`).

#### `JobExecution::getLogger()` return type changed

```diff
-public function getLogger(): LoggerInterface
+public function getLogger(): JobExecutionLoggerInterface  // extends LoggerInterface
```

This is backwards-compatible for code that only calls PSR-3 methods on the returned logger.

#### Constructor changes — `JobExecutionFactory`

`JobExecutionFactory` now requires a third argument (and a fourth one, the clock):

```diff
new JobExecutionFactory(
    $idGenerator,
    $parametersBuilder,
+    new InMemoryJobExecutionLoggerFactory($clock), // any implementation of JobExecutionLoggerFactoryInterface
+    $clock, // see "Dates come from a PSR-20 clock" below
);
```

In a Symfony application the bundle wires this automatically.

#### Constructor changes — `DoctrineDBALJobExecutionStorage`

`DoctrineDBALJobExecutionStorage` now requires a `JobExecutionLoggerFactoryInterface` as its
second argument (before the options array):

```diff
new DoctrineDBALJobExecutionStorage(
    $doctrine,
+    new InMemoryJobExecutionLoggerFactory($clock), // any implementation of JobExecutionLoggerFactoryInterface
    $options,
);
```

In a Symfony application the bundle wires this automatically.

#### Constructor changes — `FilesystemJobExecutionStorage`

`FilesystemJobExecutionStorage` now requires a `JobExecutionLoggerFactoryInterface` as its
second argument (after the serializer), to delete the logs of the job executions it removes:

```diff
new FilesystemJobExecutionStorage(
    $serializer,
+    $loggerFactory, // the same JobExecutionLoggerFactoryInterface as the one given to the serializer
    $directory,
    $logger,
);
```

In a Symfony application the bundle wires this automatically.

#### Constructor changes — `JsonJobExecutionSerializer`

`JsonJobExecutionSerializer` now requires a `JobExecutionLoggerFactoryInterface`:

```diff
new JsonJobExecutionSerializer(
+    new InMemoryJobExecutionLoggerFactory($clock), // any implementation of JobExecutionLoggerFactoryInterface
);
```

In a Symfony application the bundle wires this automatically.

#### Removing job executions deletes their logs

`JobExecutionStorageInterface::remove()` and `QueryableJobExecutionStorageInterface::purge()`, in the built-in
`FilesystemJobExecutionStorage` and `DoctrineDBALJobExecutionStorage`, now delete the logs of the job executions,
before the job executions themselves, with the new method of the logger factory:

```php
public function delete(string $logsReference): void;
```

- Logs that do not exist (anymore) are not an error.
- Logs that exist but cannot be deleted make the removal fail (`CannotRemoveJobExecutionException` from `remove()`,
  `CannotDeleteLogsException` from the `purge()` of the DBAL storage): the job executions stay, and the removal
  can be tried again. The DBAL storage purges by batches of 1,000 job executions: the batches before the failing
  one are already removed.
- A job execution is never removed without its logs: `purge()` only removes the job executions it has read, once
  their logs are deleted. A job execution that starts to match the query during the purge (one that ends, when you
  purge by status) is either removed with its logs, or left for the next purge. `QueryableJobExecutionStorageInterface::purge()` declares both exceptions, which extend
  `Yokai\Batch\Exception\RuntimeException`.

**Action required** if you implemented `JobExecutionLoggerFactoryInterface` while testing 1.x: add `delete()`.
It does nothing for logs that are already gone, ignores a reference that designates no logs of your factory,
and throws `CannotDeleteLogsException` when logs exist but cannot be deleted.
If you implemented your own storage, delete the logs of root job executions (child job executions share them)
in `remove()` and `purge()`, and in `purge()` only remove the job executions whose logs you deleted (by their ids,
for instance), not every job execution that matches the query when you remove them.

The `StreamJobExecutionLoggerFactory` of `yokai/batch-monolog` deletes the log file, and keeps the subdirectories.

#### Replacing `BatchLogger` with `YokaiBatchLogger`

`BatchLogger` and `YokaiBatchLogger` are functionally identical — both are PSR-3 loggers that
forward to the current job execution logger during job execution. Replace any references to
`BatchLogger` with `YokaiBatchLogger`.

---

### Dates come from a PSR-20 clock (BREAKING)

Every date set by the library (launch date, start time, end time, date of the in-memory and file log lines,
current time of the `TimeScheduler` and of the `{date}` variable) now comes from a
[PSR-20](https://www.php-fig.org/psr/psr-20/) `Psr\Clock\ClockInterface`, instead of `new DateTime()`.
Tests can control these dates, and the library no longer reads the time of the system behind your back.

The core provides two implementations:

| Class | Description |
|-------|-------------|
| `Yokai\Batch\Clock\SystemClock` | Current time of the system, in the default timezone of PHP |
| `Yokai\Batch\Test\Clock\FrozenClock` | For tests: returns the date it was given, until `set()` or `advance()` is called |

Any other PSR-20 implementation works (`symfony/clock` for instance).

**The clock is a required argument**: a forgotten clock is reported by static analysis,
instead of silently falling back to the system clock.

#### Constructor and method changes

```diff
 new JobExecutionFactory(
     $idGenerator,
     $parametersBuilder,
     $loggerFactory,
+    $clock,
 );

 new JobExecutor(
     $jobRegistry,
     $jobExecutionStorage,
     $eventDispatcher,
+    $clock,
 );

 JobWithChildJobs::withAnonymousChildren(
     $children,
     $executionStorage,
+    $clock,
     $eventDispatcher, // still optional, now the 4th argument
 );

-new InMemoryJobExecutionLogger($logs);
+new InMemoryJobExecutionLogger($clock, $logs);

-new InMemoryJobExecutionLoggerFactory();
+new InMemoryJobExecutionLoggerFactory($clock);

-new TimeScheduler($config);
+new TimeScheduler($config, $clock);

-new ReplaceWithVariablesParameterAccessor($accessor, $variables);
+new ReplaceWithVariablesParameterAccessor($accessor, $clock, $variables);

-new BufferingJobLauncher($idGenerator);
+new BufferingJobLauncher($idGenerator, $clock);

 // yokai/batch-monolog, see also "New bridge: yokai/batch-monolog" below
-new StreamJobExecutionLoggerFactory($directory, $processors, $formatter, $subDirectories, $charsPerDirectory);
+new StreamJobExecutionLoggerFactory($logDirectory, $clock, $processors, $formatter);

-new StreamJobExecutionLogger($absolutePath, $reference, $processors, $formatter);
+new StreamJobExecutionLogger($logDirectory, $reference, $clock, $processors, $formatter);
```

With named arguments, only the new `clock:` argument has to be added (and the `LogDirectory` of the monolog bridge).

#### `JobExecution::createRoot()` requires a logger

`JobExecution` no longer creates an `InMemoryJobExecutionLogger` when no logger is given, because that logger needs a clock.
The logger is now required, and is the third argument:

```diff
-JobExecution::createRoot($id, $jobName, $status, $parameters, $summary, $logger);
+JobExecution::createRoot($id, $jobName, $logger, $status, $parameters, $summary);
```

`JobExecutionFactory::create()` keeps creating the logger with the logger factory: no change if you use it.
In tests, `new NullJobExecutionLogger()` is enough when the logs do not matter.

#### `JobExecution::getDuration()` returns `null` until the job execution has ended

It no longer reads the current time for a job execution that has not started or not ended.

```diff
-public function getDuration(): DateInterval
+public function getDuration(): ?DateInterval
```

For the duration of a running job execution, ask the clock: `$execution->getStartTime()?->diff($clock->now())`.

#### Timezone of the dates

As before, the dates set by the library are in the default timezone of PHP, whatever the timezone of the clock:
the instant comes from the clock, the timezone from `date_default_timezone_get()`.
Storages that write dates without their timezone (Doctrine DBAL) keep reading them back correctly.

The `InMemoryJobExecutionLogger` reads the default timezone of PHP when a line is written
(it used to keep the first default timezone it read, for the whole process).

#### Symfony bundle

The bundle wires the clock automatically: it uses the clock of the application when there is one
(the `clock` service, or else the `Psr\Clock\ClockInterface` service), and a `SystemClock` otherwise.
The chosen clock is the `yokai_batch.clock` service, for the components you build yourself
(a `TimeScheduler` in a job, for instance). Define this service (or alias) yourself to give the bundle a clock of its own.
No configuration change is required.

---

### New bridge: `yokai/batch-monolog`

A new optional bridge package adds file-based log storage for job executions via
[Monolog](https://seldaek.github.io/monolog)'s `StreamHandler`.

```bash
composer require yokai/batch-monolog
```

It requires `monolog/monolog` 3.12 or later, the first version that reads the date of log records from a PSR-20 clock.

The core library writes job execution logs to files too, without Monolog (see the next section):
use this bridge when you need Monolog processors or formatters.

Each job execution gets its own log file named after its id, in a `LogDirectory` of the core library:

```php
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;
use Yokai\Batch\Logger\File\LogDirectory;

new StreamJobExecutionLoggerFactory(
    directory: new LogDirectory('/var/log/batch'),
    clock: $clock, // any implementation of Psr\Clock\ClockInterface
);
```

For large workloads, files can be spread across nested subdirectories, named after a hash of the job execution id:

```php
new StreamJobExecutionLoggerFactory(
    directory: new LogDirectory('/var/log/batch', subDirectories: 2, charsPerDirectory: 2),
    clock: $clock,
    // a job "60996f72" is stored at /var/log/batch/38/06/60996f72.log
);
```

Monolog processors and a custom formatter can also be injected to control how records are written.

**If you tested 1.x**: the directory and its subdirectory options moved to the `LogDirectory`,
given to the factory and to the logger, and the log files are read by the `LogDirectory`:

```diff
-new StreamJobExecutionLoggerFactory($directory, $clock, $processors, $formatter, $subDirectories, $charsPerDirectory);
+new StreamJobExecutionLoggerFactory(new LogDirectory($directory, $subDirectories, $charsPerDirectory), $clock, $processors, $formatter);

-new StreamJobExecutionLogger($absolutePath, $reference, $clock, $processors, $formatter);
+new StreamJobExecutionLogger($logDirectory, $reference, $clock, $processors, $formatter);
```

A job execution id that could designate another file (`../x`, for instance) is encoded to name the file
(`..%2Fx.log`), instead of being refused. Usual ids (uniqid, UUID, ULID) are left unchanged.
An id longer than 255 bytes once encoded cannot name a file: `create()` throws an `InvalidArgumentException`.

In a Symfony application, configure the bridge through the bundle (see below).

---

### Job execution logs in files, without Monolog

The core library provides a `FileJobExecutionLoggerFactory`, writing the logs of each job execution
in its own file, with the same lines as the in-memory logger, and no dependency:

```php
use Yokai\Batch\Factory\JobExecutionLoggerFactory\FileJobExecutionLoggerFactory;
use Yokai\Batch\Logger\File\LogDirectory;

new FileJobExecutionLoggerFactory(
    directory: new LogDirectory('/var/log/batch'), // subDirectories and charsPerDirectory, like the monolog bridge
    clock: $clock,
);
```

- The directory of the file is created when the job execution is created: the launch fails if it cannot be written,
  or if the job execution id is too long to name a file (more than 255 bytes once encoded).
  It is created again, if missing, when the first line is written (by a worker, for instance).
- Lines are written to the file immediately; a line that cannot be written never makes the job fail
  (the first one triggers a PHP warning).
- Files are named, read and deleted like the ones of the monolog bridge: switching from one to the other keeps logs readable.
- Job executions stored with in-memory logs remain readable.

It is the default of the Symfony bundle, see below.

---

### Symfony bundle configuration — job execution log storage

A new `logging` key controls how job execution logs are stored.

**The default changed (BREAKING)**: job execution logs are now written to files, one per job execution,
in `%kernel.logs_dir%/batch` (`var/log/batch`), instead of being kept in memory and stored with the job execution.

```yaml
# config/packages/yokai_batch.yaml
yokai_batch:
    logging:
        type: file   # file (default) | memory | null | stream | service
        file:
            directory: '%kernel.logs_dir%/batch'
            sub_directories: 0        # subdirectory depth (0 = flat)
            chars_per_directory: 2    # characters in each subdirectory name
```

- The directory must be writable by every process that launches or executes job executions (web server,
  Messenger workers, etc.), and readable by the user interface. With several servers or containers,
  it must be a shared volume; otherwise, keep the 0.x behaviour.
- Do not let a `logrotate` or a cleanup of `var/log` remove the files: they are deleted with their job executions.
- Job executions stored before the switch keep the logs they were stored with, and remain readable.
- The user interface answers "not found" when the logs of a job execution cannot be read (a log file written
  on another server, or removed since), instead of downloading an empty file.
  This also applies to job executions without logs (`null` logging, for instance).

**To keep the 0.x behaviour** (logs kept in memory, then stored with the job execution):

```yaml
yokai_batch:
    logging:
        type: memory
```

Switch before running jobs with `file` logging: the in-memory logger does not read log files.
Job executions logged to files and then read with `memory` show the path of their log file as logs,
and their log files are not deleted with them.

To persist logs to files with Monolog processors or formatters (requires `yokai/batch-monolog`):

```yaml
yokai_batch:
    logging:
        type: stream
        stream:
            directory: '%kernel.logs_dir%/batch'
            sub_directories: 0        # subdirectory depth (0 = flat)
            chars_per_directory: 2    # characters in each subdirectory name
            processors: []            # Monolog processor service ids
            formatter: ~              # Monolog formatter service id (optional)
```

The directory must be shared by every process that launches, executes or displays job executions
(web server, Messenger workers, etc.).
Job executions stored before the switch keep the logs they were stored with, and remain readable.

To use a custom service implementing `JobExecutionLoggerFactoryInterface`:

```yaml
yokai_batch:
    logging:
        type: service
        service: App\Batch\MyJobExecutionLoggerFactory
```

---

### Symfony bundle configuration — storage DSN

The `storage` key of the `yokai_batch` bundle now accepts a **DSN string** as a shorthand:

```yaml
# 1.x — new shorthand DSN form
yokai_batch:
    storage: 'filesystem://%kernel.project_dir%/var/batch'
    # or
    storage: 'dbal://default?table=yokai_batch_job_execution'
    # or
    storage: 'service://?id=App\BatchStorage\MyCustomStorage'
```

The existing verbose forms (`storage.filesystem`, `storage.dbal`, `storage.service`) continue to
work and require no change.

---

### Symfony bundle configuration — UI pagination

New options let you tune the job list UI pagination:

```yaml
# 1.x — default values shown
yokai_batch:
    ui:
        pagination:
            page_size: 20   # number of executions per page
            page_range: 2   # number of page links shown on each side of the current page
```

---

### Concrete classes are now `final` and/or `readonly` (BREAKING for subclasses)

As part of the PHP 8.2 modernization, **all concrete classes** in the codebase have been made `final`
and/or `readonly` wherever that was appropriate. Classes that were only marked `@final` in their
docblock now enforce it at the language level.

**Action required:** If you extend any concrete class from this library, refactor your code to use
composition instead. Extending `final` classes or `readonly` classes is a PHP compile error.

---

### `BatchStatus` is now a backed enum (BREAKING)

`BatchStatus` has been converted from a `readonly class` with integer constants to a PHP 8.1
`backed int enum`.

#### Before / After

```diff
-use Yokai\Batch\BatchStatus;

-$status = new BatchStatus(BatchStatus::PENDING);
-$status->getValue(); // int
-(string) $status;    // "PENDING"

+$status = BatchStatus::Pending;
+$status->value;  // int (1)
+$status->name;   // "Pending"
```

#### Removed

| Removed | Replacement |
|---------|-------------|
| `BatchStatus::PENDING` (int constant) | `BatchStatus::Pending` (enum case) |
| `BatchStatus::RUNNING` | `BatchStatus::Running` |
| `BatchStatus::STOPPED` | `BatchStatus::Stopped` |
| `BatchStatus::COMPLETED` | `BatchStatus::Completed` |
| `BatchStatus::ABANDONED` | `BatchStatus::Abandoned` |
| `BatchStatus::FAILED` | `BatchStatus::Failed` |
| `BatchStatus::__construct(int $value)` | — |
| `BatchStatus::getValue(): int` | `BatchStatus->value` (enum property) |
| `BatchStatus::is(int $value): bool` | `=== BatchStatus::CaseName` |
| `BatchStatus::isOneOf(int ...$values): bool` | `in_array($status, [...], true)` |
| `BatchStatus::__toString()` | `BatchStatus->name` |

#### Signature changes

```diff
-JobExecution::setStatus(BatchStatus $status)   // was: setStatus(int $value)
-ExceptionEvent::getStatus(): BatchStatus       // was: getStatus(): int (via BatchStatus object)
-ExceptionEvent::setStatus(BatchStatus $status) // was: setStatus(int $value)

// QueryBuilder / Query
-QueryBuilder::statuses(int ...$statuses): self
+QueryBuilder::statuses(BatchStatus ...$statuses): self

-Query::statuses(): int[]
+Query::statuses(): BatchStatus[]
```

#### Usage example

```php
use Yokai\Batch\Storage\QueryBuilder;
use Yokai\Batch\BatchStatus;

$storage->purge(
    (new QueryBuilder())
        ->statuses(BatchStatus::Failed, BatchStatus::Abandoned)
        ->getQuery()
);
```

---

### `SortDirection` is now a backed enum (BREAKING)

The `SORT_BY_*` string constants on `Query` have been removed and replaced by the
`SortDirection` backed string enum.

#### Before / After

```diff
-use Yokai\Batch\Storage\Query;
+use Yokai\Batch\Storage\SortDirection;

-(new QueryBuilder())->sort(Query::SORT_BY_END_DESC);
+(new QueryBuilder())->sort(SortDirection::EndDesc);
```

#### Removed

| Removed | Replacement |
|---------|-------------|
| `Query::SORT_BY_START_ASC` | `SortDirection::StartAsc` |
| `Query::SORT_BY_START_DESC` | `SortDirection::StartDesc` |
| `Query::SORT_BY_END_ASC` | `SortDirection::EndAsc` |
| `Query::SORT_BY_END_DESC` | `SortDirection::EndDesc` |

#### Signature changes

```diff
-QueryBuilder::sort(string $by): self  // threw UnexpectedValueException on invalid values
+QueryBuilder::sort(SortDirection $by): self

-Query::sort(): string|null
+Query::sort(): SortDirection|null
```

---

### New method: `QueryableJobExecutionStorageInterface::purge()` (BREAKING for custom implementations)

A new method has been added to `QueryableJobExecutionStorageInterface`:

```php
public function purge(Query $query): void;
```

It deletes **all** job executions that match the given query.

> **Note:** `limit` and `offset` from the `Query` are intentionally ignored — every matching
> execution is deleted, regardless of pagination settings.

#### Usage

```php
use Yokai\Batch\Storage\QueryBuilder;

// Delete all failed "import" executions
$storage->purge(
    (new QueryBuilder())
        ->jobs(['import'])
        ->statuses(BatchStatus::Failed)
        ->getQuery()
);
```

#### Impact on custom implementations

If you have a class that implements `QueryableJobExecutionStorageInterface`, you must add a `purge()` method:

```php
public function purge(Query $query): void
{
    // Delete all executions matching $query (ignore $query->getLimit() / $query->getOffset())
}
```

The built-in `DoctrineDBALJobExecutionStorage` and `FilesystemJobExecutionStorage` already implement this method — no action required if you use either of them.

---

### OpenSpout — `HeaderStrategy` and `SheetFilter` interface changes (BREAKING)

The two interfaces have new, intentional public contracts. The previous `@internal` methods have been removed.

#### `HeaderStrategy`

`setHeaders()` and `getItem()` are replaced by a single method:

```diff
-public function setHeaders(array $headers): bool;
-public function getItem(array $row): array;
+public function process(array $row, bool $isFirstRow): array|null;
```

`process()` receives the raw row and whether it is the first row of the sheet. Return `null` to skip the row (e.g. it is a header row), or return an array to yield it as an item.

#### `SheetFilter`

`list()` is replaced by `accepts()`:

```diff
-public function list(ReaderInterface $reader): Generator;
+public function accepts(SheetInterface $sheet): bool;
```

`accepts()` receives a single sheet and returns whether it should be read.

---

### Stricter checks on invalid values (BREAKING for invalid usages)

Some components used to accept invalid values silently. They now throw an
`Yokai\Batch\Exception\UnexpectedValueException`.

| Component | Invalid value | Before |
|-----------|---------------|--------|
| `FilterUniqueProcessor` | the closure returns a value that cannot be cast to string (array, non `Stringable` object) | an array was cast to `"Array"` (with a PHP warning), so every such item was considered a duplicate of the first one |
| `Summary::increment()` | the current value is not numeric | a boolean or a leading-numeric string (`"5abc"`) was incremented |
| `RunJobCommand` | the JSON configuration has non string keys, a JSON list for instance (`'["value"]'`) | the list was passed to the job as parameters named `0`, `1`… |

**Action required:** none if your jobs only use valid values. Otherwise, make the `FilterUniqueProcessor`
closure return a scalar, a `Stringable` or `null`, only increment numeric summary values, and pass a JSON
object to `yokai:batch:run`.
