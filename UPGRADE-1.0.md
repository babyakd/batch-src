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
| `Yokai\Batch\Factory\JobExecutionLoggerFactoryInterface` | Creates and restores loggers (`create(string $id)` / `restore(string $ref)`) |
| `Yokai\Batch\Logger\InMemoryJobExecutionLogger` | Default implementation — accumulates logs in-memory |
| `Yokai\Batch\Logger\NullJobExecutionLogger` | Discards all logs — useful in tests |
| `Yokai\Batch\Factory\JobExecutionLoggerFactory\InMemoryJobExecutionLoggerFactory` | Factory for the in-memory logger (registered by default by the Symfony bundle) |
| `Yokai\Batch\Factory\JobExecutionLoggerFactory\NullJobExecutionLoggerFactory` | Factory for the null logger |
| `Yokai\Batch\Logger\YokaiBatchLogger` | Replaces `BatchLogger` — PSR-3 event listener that forwards logs to the active execution logger |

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

#### Constructor changes — `JsonJobExecutionSerializer`

`JsonJobExecutionSerializer` now requires a `JobExecutionLoggerFactoryInterface`:

```diff
new JsonJobExecutionSerializer(
+    new InMemoryJobExecutionLoggerFactory($clock), // any implementation of JobExecutionLoggerFactoryInterface
);
```

In a Symfony application the bundle wires this automatically.

#### Replacing `BatchLogger` with `YokaiBatchLogger`

`BatchLogger` and `YokaiBatchLogger` are functionally identical — both are PSR-3 loggers that
forward to the current job execution logger during job execution. Replace any references to
`BatchLogger` with `YokaiBatchLogger`.

---

### Dates come from a PSR-20 clock (BREAKING)

Every date set by the library (launch date, start time, end time, date of the in-memory log lines,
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

 // yokai/batch-monolog
-new StreamJobExecutionLoggerFactory($directory, $processors, $formatter, $subDirectories, $charsPerDirectory);
+new StreamJobExecutionLoggerFactory($directory, $clock, $processors, $formatter, $subDirectories, $charsPerDirectory);

-new StreamJobExecutionLogger($absolutePath, $reference, $processors, $formatter);
+new StreamJobExecutionLogger($absolutePath, $reference, $clock, $processors, $formatter);
```

With named arguments, only the new `clock:` argument has to be added.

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

Each job execution gets its own log file named after its id:

```php
use Yokai\Batch\Bridge\Monolog\StreamJobExecutionLoggerFactory;

new StreamJobExecutionLoggerFactory(
    directory: '/var/log/batch',
    clock: $clock, // any implementation of Psr\Clock\ClockInterface
);
```

For large workloads, files can be spread across nested subdirectories, named after a hash of the job execution id:

```php
new StreamJobExecutionLoggerFactory(
    directory: '/var/log/batch',
    clock: $clock,
    subDirectories: 2,
    charsPerDirectory: 2,
    // a job "60996f72" is stored at /var/log/batch/38/06/60996f72.log
);
```

Monolog processors and a custom formatter can also be injected to control how records are written.

In a Symfony application, configure the bridge through the bundle (see below).

---

### Symfony bundle configuration — job execution log storage

A new `logging` key controls how job execution logs are stored.
The default behaviour is unchanged (`memory` — logs kept in memory, then stored with the job execution):

```yaml
# config/packages/yokai_batch.yaml
yokai_batch:
    logging:
        type: memory   # memory (default) | null | stream | service
```

To persist logs to files (requires `yokai/batch-monolog`):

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
| `ItemJob` | the reader yields keys that are neither `int` nor `string` (`null`, a float, an object…), for instance an `IndexWithReader` on a nullable column or property | it worked, until an item was skipped with a warning or an error (`TypeError`), or with any skip for an object key (`Error`) |
| `RoutingWriter`, `ConditionalWriter` | `write()` receives keys that are neither `int` nor `string` | the keys were ignored |

**Action required:** none if your jobs only use valid values. Otherwise, make the `FilterUniqueProcessor`
closure return a scalar, a `Stringable` or `null`, only increment numeric summary values, pass a JSON
object to `yokai:batch:run`, and make your readers yield `int` or `string` keys.

---

### Item job components are terminated whatever the outcome of the job (BREAKING)

`ItemJob` used to call `flush()` on its components once the last batch was written,
and nothing when an exception stopped the job: a component had no way to release what it opened in `initialize()`.

`FlushableInterface` is replaced by `TerminableInterface`, whose `terminate()` method is called whatever the
outcome of the job, with a `BatchStatus` telling how the item job ended: `Completed`, `Failed` (or `Stopped`).
The order of the calls does not change: the reader, then the processor, then the writer.

| 0.x | 1.x |
|-----|-----|
| `Yokai\Batch\Job\Item\FlushableInterface::flush(): void` | `Yokai\Batch\Job\Item\TerminableInterface::terminate(BatchStatus $status): void` |
| `ElementConfiguratorTrait::flushElement(object $element)` | `ElementConfiguratorTrait::terminateElement(object $element, BatchStatus $status)` |
| `AbstractElementDecorator::flush()` | `AbstractElementDecorator::terminate(BatchStatus $status)` |

**Action required** for your components that implemented `FlushableInterface`: implement `TerminableInterface`,
release your resources whatever the status, and finalize your output only when the job completed.

```diff
-use Yokai\Batch\Job\Item\FlushableInterface;
+use Yokai\Batch\BatchStatus;
+use Yokai\Batch\Job\Item\TerminableInterface;

-class CsvFileWriter implements ItemWriterInterface, InitializableInterface, FlushableInterface
+class CsvFileWriter implements ItemWriterInterface, InitializableInterface, TerminableInterface
 {
-    public function flush(): void
+    public function terminate(BatchStatus $status): void
     {
+        // called even if the job failed: release your resources
         fclose($this->handle);
+        if ($status->isSuccessful()) {
+            // finalize your output, only when every item was written
+        }
     }
 }
```

Decorators that called `flushElement($element)` call `terminateElement($element, $status)`,
with the status they received. `ElementConfiguratorTrait` also provides `initializeElements()` and
`terminateElements()`, for a list of components: `AbstractElementDecorator`, `TransformingWriter`,
`RoutingWriter` and `RoutingProcessor` use them to give their components the guarantees of `ItemJob` below.

What `ItemJob` guarantees:

- `terminate()` is called once on every component that was initialized
  (twice on an object that is both the processor and the writer, for instance);
- a component whose `initialize()` throws is not terminated, nor are the following ones:
  it must release what it acquired before throwing;
- when `terminate()` throws while the job is failing, the error is logged, and the original exception is thrown;
- when `terminate()` throws while the job completes, the following components are terminated with `Failed`,
  and the job fails with this error.

#### Test helpers

`TestDebugComponent` (and so `TestDebugReader`, `TestDebugProcessor`, `TestDebugWriter`) implements `TerminableInterface`:

- `assertWasUsed()` checks that the component was terminated (it checked that it was flushed);
- the second argument of `assertWasNotUsed()` is renamed from `$flushed` to `$terminated`;
- the new `assertWasTerminatedWith(BatchStatus $status)` checks that it was terminated once, with this status.

#### Files of a failed job (`JsonLinesWriter`, OpenSpout `FlatFileWriter`)

Both writers now close their file when the job fails or is stopped. The file is kept, with the items written so far.
Before, `JsonLinesWriter` left its file open until PHP freed the writer, and the XLSX or ODS file of a
`FlatFileWriter` was left empty (unreadable); it is now a valid file, with fewer rows.

Such a file may look complete: check the status of the job execution before using it.
Two new optional arguments change this behavior, on both writers:

```php
use Yokai\Batch\Job\Item\Writer\Filesystem\PartialOutput;

new JsonLinesWriter(
    filePath: $path,
    onFailure: PartialOutput::Delete, // delete the file when the job does not complete (default: PartialOutput::Keep)
    temporarySuffix: '.partial',      // write to "<path>.partial", renamed to "<path>" only when the job completes
);
```

`terminate(BatchStatus::Completed)` on a writer that was not initialized throws a `BadMethodCallException`,
as `flush()` did for `FlatFileWriter` (and now for `JsonLinesWriter` too, as does `write()`).
With another status, it does nothing.

#### Readers

`JsonLinesReader`, `FixedColumnSizeFileReader` and the OpenSpout `FlatFileReader` close their file in a `finally` block,
which also runs when the job stops reading before the end of the file. No action required.
PHP already closed the file of the first two when it destroyed the generator; for the OpenSpout reader,
`close()` is now always called, but OpenSpout keeps the stream of the ODS/XLSX sheet being read until the garbage
collector runs.

---

### Item writers receive the index of each item in the reader (BREAKING)

`ItemJob` used to give a list to `ItemWriterInterface::write()`: the index of each item in the reader was lost,
and a `TransformingWriter` reported the items skipped by its processor with their position in the batch
(with batches of 100 items, the `itemIndex` of the 251st item was `50`).

`write()` now receives a `Yokai\Batch\Job\Item\ItemBatch`: an `iterable` that can be iterated over several times,
and counted (`Countable`), whose keys are the indexes the items had in the reader.
The signature of `write(iterable $items)` does not change, but the keys do:

- they are not positions in the batch: the first item of the second batch of 100 items has the index `100`,
  or whatever key the reader gave to it (a string for `IndexWithReader`, for instance);
- an index may appear several times: every item of an `ExpandProcessedItem` has the index of the item read,
  and a reader may yield the same key twice.

**Action required** for your writers that expected a list:

| 0.x | 1.x |
|-----|-----|
| `$items[0]`, `array_map($callback, $items)`, `array_chunk($items, 10)`… | `$items->items()` (an `ItemBatch` is not an array) |
| `iterator_to_array($items)` | `iterator_to_array($items, false)`: with keys, items sharing an index would be lost |
| `json_encode($items)`, `$items` stored or serialized | `iterator_to_array($items, false)` |
| `new CallbackWriter(function (array $items) {…})` | `new CallbackWriter(function (iterable $items) {…})` |

Writers that only iterate over the values (`foreach ($items as $item)`) need no change.
To call a writer with a list yourself, an array is still accepted; `ItemBatch::fromList($items)` builds a batch from it.

What changes in built-in components:

- `TransformingWriter` reports a skipped item with its index in the reader, in the warning (`itemIndex`)
  and in the log (`Skipping item in writer transformation <index>.`): the same index as a skip in the processor
  of the item job. It gives the transformed items, with their index, to the writer it decorates.
- `RoutingWriter` and `ConditionalWriter` give an `ItemBatch` to the writers they decorate, keeping the index of each item.
- `LaunchJobForItemsBatchWriter` with a parameter name still gives a list of the items to the launched job.
  With a closure, the closure receives the `ItemBatch`: do not put it as is in the parameters
  (`fn (iterable $items) => ['items' => $items]`), it is an object, encoded as an empty JSON object `{}`
  when the job execution is stored or sent to an asynchronous launcher, and the items would be lost without error.
  Put `iterator_to_array($items, false)` instead.
- The OpenSpout `FlatFileReader` yields, as the index of each item, the rank of its row among the non-empty rows
  of the sheet (header included, starting at 1), instead of its rank among the items read.
  It is the index used in the warnings of the reader, and the row number when the sheet has no empty row:
  the item of the second row, after the header, has the index `2`. OpenSpout skips empty rows, so after one,
  the index is lower than the row number. When several sheets are read, an index is found once per sheet.
  `iterator_to_array($reader->read())` loses items: use `iterator_to_array($reader->read(), false)`.
- The test helper `InMemoryWriter` has a new `getBatchIndexes()` method, the indexes of the items of `getBatchItems()`.

---

### Warnings no longer keep the item, and the memory they use is bounded (BREAKING)

A `Warning` used to keep its whole context: the skipped item itself (an entity kept alive with its whole graph,
even after the entity manager was cleared), and the trace of the exception for `SkipItemException::onError()`.
The job execution kept every warning, and stored them all after each batch:
20,000 items skipped on error kept more than 100 MB in memory.

Now the job execution counts every warning, and a warning policy decides, from the rank of each warning,
how much of it is kept: in full, reduced (every value of the context is a scalar), or not at all (only counted).
The trace of the exception of an item skipped on error follows thresholds of its own.
The default policy, `TieredWarningPolicy::default()`:

- keeps the first 1,000 warnings of a job execution, reduced, and only counts the following ones;
- keeps the whole trace of the first 10 errors, the first 10 lines of the trace up to the 1,000th error,
  and no trace beyond.

What changes:

| Before | After |
|--------|-------|
| `context['item']` of a skipped item warning is the item | it is a scalar representation of the item: JSON for an array (truncated to 1,024 bytes), the class for an object, see `Yokai\Batch\Reporting\ScalarRepresentation` |
| an object or a resource in the context of any warning is kept | it is replaced by its representation |
| `getWarnings()` / `getAllWarnings()` return every warning added | they return the warnings kept; `countWarnings()` / `countAllWarnings()` return the number of warnings added |
| arrays in the context are kept as is | with the default policy, they are encoded in JSON: `violations` of the validator bridge, `headers` and `row` of the OpenSpout `FlatFileReader`, `identity` of the `DoctrineDBALUpsertWriter` |
| strings in the context are kept as is | with the default policy, they are truncated to 1,024 bytes (except the `trace`), and invalid UTF-8 bytes are replaced |
| `context['trace']` of `onError()` is always there | it is reduced from the 11th error, and absent from the 1,001st |
| the warning is logged with its whole context | it is logged with the context kept, and only with its `itemIndex` when it is only counted |
| the summary has no `warnings` key | `warnings` holds the number of warnings added (`countWarnings()`): the key is reserved |
| `getWarnings()` returns the instances given to `addWarning()` | it returns copies, built as the policy decides, even in full: compare their message and context, not the instances |
| `yokai:batch:run` exits with `2` when warnings were kept | it exits with `2` when warnings were added, kept or not |

The `warnings` key of the summary is reserved: a value your application put under this key is replaced by the number
of warnings, and incrementing it yourself would count warnings twice. Use another key.

**Action required** if you read the warnings of a job execution:

- count them with `countWarnings()` or `countAllWarnings()`, not `count($execution->getWarnings())`;
- read the index of the item with `$warning->getItemIndex()`, and do not expect the item in the context;
- if you overrode the templates of the user interface, `execution.warnings|length` is the number of warnings kept,
  use `execution.countWarnings` for the number of warnings added.

To keep every warning in full (memory is not bounded anymore, but objects and resources of the context are still
replaced by their representation):

```php
use Yokai\Batch\Reporting\TieredWarningPolicy;

new JobExecutionFactory($idGenerator, $parametersBuilder, $loggerFactory, $clock, TieredWarningPolicy::unbounded());
// or, for some jobs only
new JobExecutionFactory($idGenerator, $parametersBuilder, $loggerFactory, $clock, null, ['import' => TieredWarningPolicy::unbounded()]);
// or, for a job execution you create yourself
JobExecution::createRoot($id, $jobName, $logger, warningPolicy: TieredWarningPolicy::unbounded());
```

With the Symfony bundle, configure the thresholds under `yokai_batch.warnings` (and `yokai_batch.warnings.jobs`),
or point `yokai_batch.warnings.service` to a service built by `TieredWarningPolicy::unbounded()`.

New classes and methods:

- `Yokai\Batch\Reporting\WarningPolicyInterface`, `TieredWarningPolicy`, `Detail` (`Full`, `Reduced`, `None`)
  and `ScalarRepresentation`;
- `JobExecutionFactory` accepts a default warning policy and a warning policy per job name (two new optional arguments),
  and `JobExecutionAccessor` gives a job execution read from the storage the warning policy of its job;
- `JobExecution::createRoot()` accepts a warning policy (new optional last argument); child executions use the one of
  their parent; `getWarningPolicy()` and `setWarningPolicy()`;
- `JobExecution::countWarnings()`, `countAllWarnings()`, `describeSkippedItem()` and `restoreWarning()`;
- `Warning::getItemIndex()`, `sanitized()` and `reduced()`.

**Action required** for your own skip causes (`SkipItemCauseInterface`) that put the item in a warning:
build the context with `$execution->describeSkippedItem($index, $item)`, which returns the index of the item and its
representation, only computed when the warning is kept. An item put in the context anyway is replaced by its
representation when it is an object.

**Action required** for your own storages or serializers: put the warnings back with
`$execution->restoreWarning($warning)` instead of `$execution->addWarning($warning, false)`, which now counts the
warning and applies the policy. The number of warnings is restored with the summary.

---

### Item jobs store their progress at most every 5 seconds (BREAKING)

`ItemJob` used to store the root job execution after each batch, and `JobWithChildJobs` after each child.
Each store serializes the whole job execution, which grows with the items: the cost of storing became quadratic.

Now both store their progress through a `Yokai\Batch\Job\JobExecutionTicker`, instead of the storage:
the root execution is stored at most once per interval, 5 seconds by default, and always after the last batch
(or the last child). The progress shown while a job is running can be one interval late.

What changes:

| Before | After |
|--------|-------|
| `new ItemJob($batchSize, $reader, $processor, $writer, $executionStorage)` | `new ItemJob($batchSize, $reader, $processor, $writer, $ticker)` |
| `new JobWithChildJobs($executionStorage, $jobExecutor, $childJobs)` | `new JobWithChildJobs($ticker, $jobExecutor, $childJobs)` |
| the execution is stored after each batch | at most once per interval, and always after the last batch, even when nothing was written |
| `JobWithChildJobs::withAnonymousChildren($children, $storage, $clock, $dispatcher)` | unchanged, a new optional last argument is the ticker, defaults to a ticker with the default interval on `$storage` |

**Action required** where you build an `ItemJob` or a `JobWithChildJobs`: give a `JobExecutionTicker`
instead of the storage. With the Symfony bundle, it is a service: inject `JobExecutionTicker` instead of
`JobExecutionStorageInterface`, and give it to `JobWithChildJobs::withAnonymousChildren()` as its last argument,
to apply the `yokai_batch.progress` configuration.

```php
use Yokai\Batch\Job\JobExecutionTicker;

$ticker = new JobExecutionTicker($executionStorage, $clock);
// or with another interval, in seconds, for all jobs and for some jobs
$ticker = new JobExecutionTicker($executionStorage, $clock, 10, ['import' => 60]);

new ItemJob(500, $reader, $processor, $writer, $ticker);
```

To store the progress after each batch, as before, use an interval of `0`:
`new JobExecutionTicker($executionStorage, $clock, 0)`, or with the Symfony bundle:

```yaml
# config/packages/yokai_batch.yaml
yokai_batch:
  progress:
    interval: 0
```

A job of yours that stored the root execution while running can call `$ticker->tick($jobExecution)` instead,
and `$ticker->tick($jobExecution, force: true)` when the execution must be stored anyway
(`force` does not mean that the job ends).

---

### A job execution can be stopped (BREAKING)

`BatchStatus::Stopped` was "not used yet": a job could only be interrupted by killing its process.
Now a job execution can be stopped from any process, with a `Yokai\Batch\Job\JobExecutionStopper`,
the `yokai:batch:stop` command or the "Stop" button of the user interface.
A pending job execution is stopped at once; a running one is requested to stop,
and its job stops at its next safe point: where it calls the `JobExecutionTicker`.

```php
use Yokai\Batch\Job\JobExecutionStopper;

(new JobExecutionStopper($executionStorage, $clock))->stop($execution);
```

#### `Stopped` wins over `Completed`

`JobExecution::setStatus()` never replaces a status with one of lower precedence.
It compared the integer values, so `Stopped` (3) was replaced by `Completed` (4):
a job with children, whose child was stopped, ended `Completed`.
It now compares the new `BatchStatus::precedence()`: `Pending`, `Running`, `Completed`, `Stopped`, `Abandoned`, `Failed`.
The values of the statuses, stored in the job executions, do not change.

**Action required** if your code relied on `Completed` replacing `Stopped`, for instance an `ExceptionEvent`
listener that sets `Stopped` on a job execution that its job then completes: it now stays `Stopped`.

#### The ticker can stop the job

Each time it stores the job execution, `JobExecutionTicker::tick()` checks whether a stop was requested,
and throws a `Yokai\Batch\Exception\JobExecutionStoppedException` if so.
The `JobExecutor` catches it: the job execution ends `Stopped`, without failure,
and it logs "Job stopped on request" (`info`), instead of "Job did not executed successfully" (`error`).
No `ExceptionEvent` is dispatched for it.
Right after it stores a root execution as `Running`, the `JobExecutor` also checks whether a stop was requested
while it was pending, by a stopper that read it before the worker started it: if so, the job is not executed,
and the job execution ends `Stopped` the same way.
`yokai:batch:run` tells "<job> was stopped on request." instead of "An error occurred during the <job> execution.",
and still exits with the error code: the job did not complete.

| Before | After |
|--------|-------|
| `tick(JobExecution $execution, bool $force = false)` | `tick(JobExecution $execution, bool $force = false, bool $stoppable = true)`, may throw `JobExecutionStoppedException` |
| | `JobExecutionTicker::isStopRequested(JobExecution $execution): bool` reads the request whatever the interval |
| the components of an `ItemJob` are terminated with `Completed` or `Failed` | also with `Stopped`, when the job stops after a batch |
| `JobWithChildJobs` executes every child | it checks the request before each child, and does not execute the following ones once stopped (`Abandoned`) |

**Action required** for your jobs that call `tick()`:

- let the `JobExecutionStoppedException` through: if you catch `Throwable` around `tick()`, rethrow it,
  and release what your job holds in a `finally` block;
- call `tick($jobExecution, force: true, stoppable: false)` once your job has nothing left to do,
  so that a stop requested meanwhile does not stop a job that did all its work.

A job that does not call the ticker runs until its end, as before.

#### New field: `JobExecution::$stopRequestedAt`

```php
$execution->getStopRequestedAt(): ?DateTimeInterface  // null if no stop was requested
$execution->isStopRequested(): bool
$execution->setStopRequestedAt(?DateTimeInterface)    // to restore it, immutable once set, throws ImmutablePropertyException
```

Only a root job execution has one. To request a stop, use the `JobExecutionStopper`, not this setter.

#### Storages: `StoppableJobExecutionStorageInterface`

A storage that keeps the stop requests implements the new
`Yokai\Batch\Storage\StoppableJobExecutionStorageInterface`:
`requestStop(string $jobName, string $executionId, DateTimeInterface $requestedAt): bool` and
`isStopRequested(string $jobName, string $executionId): bool`.
`requestStop()` decides from the status stored, in one operation: it records the request of a pending or running
execution, and stops a pending one at once (status `Stopped`, end time), returning `true` then.
The stopper never stores its copy of the execution, that a worker may have started since it was read.
Its `store()` must never remove a request: the process that runs the job keeps storing the job execution it has in memory.
`JobExecutionStorageTestTrait::assertStopRequests($storage, $requestedAt)` checks this contract on your storage, in your tests.
`FilesystemJobExecutionStorage`, `DoctrineDBALJobExecutionStorage` and `InMemoryJobExecutionStorage` implement it.
With another storage, nothing changes, and job executions cannot be stopped.

Your own storage or serializer can restore the date of the request with `$execution->setStopRequestedAt()`.

#### Data migration — `DoctrineDBALJobExecutionStorage`

A new nullable column `stop_requested_at` (datetime) must be added to the job execution table (default:
`yokai_batch_job_execution`). `store()` never writes it: only `requestStop()` does.

**Option A — use the built-in `setup()` method**, or the `bin/console yokai:batch:setup-storage` command,
as for `launched_at` above.

**Option B — manual migration**

```sql
ALTER TABLE yokai_batch_job_execution
    ADD COLUMN stop_requested_at DATETIME DEFAULT NULL;
```

Adapt the column type to your database platform. There is nothing to backfill.

**Without the column, every job fails**: `store()`, `retrieve()` and `query()` work, but the `JobExecutionTicker`
reads the column each time it stores the progress, and `isStopRequested()` throws a `RuntimeException`
("Cannot read the stop request of a job execution."): an `ItemJob` fails at its first progress store,
a `JobWithChildJobs` before its first child. Migrate before deploying, as for `launched_at`.

#### Data migration — `FilesystemJobExecutionStorage`

The JSON files have a new `stopRequestedAt` key. Existing files load without error (a missing key is read as `null`):
there is nothing to migrate.

`FilesystemJobExecutionStorage::store()` now reads the file of the job execution before writing it, to keep a stop
request written meanwhile by another process, and writes a temporary file (`<id>.json.<random>.tmp`), renamed to
`<id>.json`: another process never reads a file that is half written.
`store()` and `requestStop()` read and write while holding an exclusive lock (`flock`) on a `.lock` file,
created in the directory of each job. On a filesystem without locks, or if the `.lock` file cannot be opened,
they run unlocked, and two processes that write the file at the same moment can lose what the first one wrote.

Side effects of the rename, to check if several users write the same directory (a web server and a worker):

- the file belongs to the last process that wrote it, with its umask;
- writing needs the right to write in the directory, not in the file;
- a directory with the sticky bit refuses to replace the file of another user: remove the sticky bit;
- a process killed between the write and the rename leaves a `.tmp` file, never read as a job execution: remove it;
- on NFS, the rename is atomic in a directory, but the attribute cache of a client can delay the stop of a job
  by a few seconds.

#### Symfony bundle

- The `Yokai\Batch\Job\JobExecutionStopper` service exists when the storage implements
  `StoppableJobExecutionStorageInterface`, which is then also an alias of the storage.
- New command: `yokai:batch:stop <job> <id>`, `Yokai\Batch\Bridge\Symfony\Console\StopJobCommand`.
- New route `yokai_batch.job_stop` (`POST /jobs/{job}/{id}/stop`), imported with the other routes of the user interface.
  The page of a pending or running job execution has a "Stop" button, when CSRF protection is enabled
  (`symfony/security-csrf`), and shows when a stop was requested.
- New security attribute `yokai_batch.ui.security.attributes.stop`, `IS_AUTHENTICATED` by default like the others.
- `yokai/batch-symfony-framework` now requires `symfony/routing`, already required by `symfony/framework-bundle`.

**Action required:**

- every authenticated user can stop a job execution from the user interface by default:
  configure the `stop` attribute, and support `JOB_STOP` (or yours) in your voter if you have one;
- if you build the `JobController` or the `JobSecurity` yourself, give the new constructor arguments:
  the URL generator, the stopper and the CSRF token manager (both nullable) for the controller,
  the `stop` attribute for the security;
- if you overrode `show.html.twig` or `show/_information.html.twig`, add the button (the template receives
  a `stopToken` variable, `null` when the button is not offered) and the date of the request if you want them.

### Job executions left running by a dead process are marked as failed (BREAKING)

A process killed while it runs a job (out of memory, `kill -9`, container stopped) used to leave its job execution
`Running` forever. A running job now records a sign of life each time its progress is stored, and the new
`Yokai\Batch\Job\FailStaleJobExecutionsJob` marks as failed the job executions silent for longer than the threshold of
their job, with a failure telling that the process is gone. See "When the process running a job dies" in the documentation.

#### New field: `JobExecution::$heartbeatAt`

```php
$execution->getHeartbeatAt(): ?DateTimeInterface  // null until the progress is stored by the ticker
$execution->setHeartbeatAt(?DateTimeInterface)    // changes while the job runs, not immutable
```

`JobExecutionTicker::tick()` sets it on the root job execution, to the time of the clock, each time it stores it,
and only then. Only a root job execution has one.

**Action required** for your jobs that run for a while: call `JobExecutionTicker::tick()` in their loop
(see "How does a job show its progress while it runs?"). A job that never calls it is silent from its start until
its end: give it a threshold longer than its duration, or it is marked as failed while it runs.

#### `store()` never stores back as running a job execution that has ended

The built-in storages (`FilesystemJobExecutionStorage`, `DoctrineDBALJobExecutionStorage`,
`InMemoryJobExecutionStorage`) throw the new `Yokai\Batch\Exception\JobExecutionAlreadyFinishedException` when
the job execution given is `Pending` or `Running`, while the one stored has ended (`isFinished()`, a new method of
`BatchStatus`: neither `Pending` nor `Running`). `getStatus()` tells the status stored.
The check is in the same operation as the write: a condition of the `UPDATE` statement for DBAL, a read of the file
under the lock of the job directory for the filesystem. A job execution that has ended can still replace one that
has ended.

The `JobExecutor` catches it, from the job or from its first store: the job stops (an `ItemJob` terminates its
components with `Failed`), the job execution in memory takes the status stored and an end time, and it is **not
stored**, so that what the other process wrote is kept. It logs "Job execution has ended in another process, it is
not stored" (`warning`). A child job execution lets it through, so that its parent job stops.
Unless the status stored is `Stopped`, the root job execution in memory also gets the exception as a failure, not
stored, so that its caller, as the `yokai:batch:run` command, tells why the job stopped.
A job execution stopped while a worker was starting it (see "A job execution can be stopped" above) now ends this way
with these storages: the worker does not store it as running over the stopped one.

A job that does not call the ticker until its end is not told: when it ends, the `JobExecutor` stores its job
execution, ended too (`Completed` for instance), over the failed one, and the failure is lost.

**Action required:**

- your jobs that call `tick()` or `store()`: let the `JobExecutionAlreadyFinishedException` through,
  as the `JobExecutionStoppedException`;
- your code that calls `JobExecutionStorageInterface::store()` with a pending or running job execution:
  expect this exception;
- your own storage: implement the check if you run the `FailStaleJobExecutionsJob` with it, otherwise a process that
  was declared dead while alive stores its job execution back as running.
  `JobExecutionStorageTestTrait::assertEndedExecutionsAreNotReopened($storage)` checks this contract in your tests.

#### New interface: `ConditionalJobExecutionStorageInterface`

`Yokai\Batch\Storage\ConditionalJobExecutionStorageInterface::storeIfRunning(JobExecution): bool` stores a job
execution only if the one stored is `Running`, in the same operation, and returns whether it did. The three built-in
storages implement it. The `FailStaleJobExecutionsJob` uses it to store a failed job execution, so that it does not
replace one that its process has just ended. With a storage that does not implement it, it calls `store()`, and this
race is possible. `JobExecutionStorageTestTrait::assertStoresIfRunning($storage, $date)` checks the contract.

#### New criterion of `Query`: `heartbeat` (BREAKING for custom implementations)

`QueryBuilder::heartbeat(?DateTimeInterface $from, ?DateTimeInterface $to)` filters the executions whose last sign of
life is in a frame: their heartbeat, or their start time when they have none. `Query` has a new `heartbeat()` method,
and a new last constructor argument, `?TimeFilter $heartbeat = null`.
Your own `QueryableJobExecutionStorageInterface` must handle it to be used with the `FailStaleJobExecutionsJob`:
`JobExecutionStorageTestTrait::assertQueriesByHeartbeat($storage, $date)` checks it in your tests.

The built-in storages now sort the job executions with the same date by id, so that the pages of a query neither
repeat nor skip one (`assertSortsSameDatesById($storage, $date)` checks it). The order of such job executions may
differ from before.

#### Data migration — `DoctrineDBALJobExecutionStorage`

A new nullable column `heartbeat_at` (datetime), with an index, must be added to the job execution table (default:
`yokai_batch_job_execution`).

**Option A — use the built-in `setup()` method**, or the `bin/console yokai:batch:setup-storage` command,
as for `launched_at` above.

**Option B — manual migration**

```sql
ALTER TABLE yokai_batch_job_execution
    ADD COLUMN heartbeat_at DATETIME DEFAULT NULL;

CREATE INDEX IDX_yokai_batch_job_execution_heartbeat_at
    ON yokai_batch_job_execution (heartbeat_at);
```

Adapt the column type and the index name to your database platform. There is nothing to backfill: a job execution
without heartbeat is checked against its start time.

**Without the column, every job fails**: `store()` writes it. Migrate before deploying.

The job executions left `Running` by a process that died before the upgrade are marked as failed at the first run of
the `FailStaleJobExecutionsJob`, from their start time. A job still run by a process with the code of 0.x sends no
sign of life: run the detection once these processes are gone.

#### Data migration — `FilesystemJobExecutionStorage`

The JSON files have a new `heartbeatAt` key. Existing files load without error (a missing key is read as `null`):
there is nothing to migrate.

#### Symfony bundle

- New configuration, all optional:

  ```yaml
  yokai_batch:
    stale_executions:
      default_threshold: 1 hour   # the default
      jobs:
        import_products: 3 hours  # the threshold of some jobs, by job name
  ```

- New job `yokai_batch.fail_stale_job_executions` (`Yokai\Batch\Job\FailStaleJobExecutionsJob` service), and new
  command `yokai:batch:fail-stale` (`Yokai\Batch\Bridge\Symfony\Console\FailStaleJobExecutionsCommand`) that runs it.
  Both exist only when the storage implements `QueryableJobExecutionStorageInterface`.
  Nothing runs them for you: schedule the command, or the job, every few minutes for instance.
  The job appears in the job filter of the user interface, and each run is a job execution.

**Action required:** schedule the detection, and set a threshold for the jobs that can be silent for more than an
hour while they run (a job that never calls the ticker, a long SQL query in a single call…).
