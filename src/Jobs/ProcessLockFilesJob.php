<?php

namespace Statikbe\FilamentVoight\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Statikbe\FilamentVoight\Enums\AuditRunTrigger;
use Statikbe\FilamentVoight\Enums\DependencySyncStatus;
use Statikbe\FilamentVoight\Enums\SyncWarning;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Models\DependencySync;
use Statikbe\FilamentVoight\Models\EnvironmentPackageDependency;
use Statikbe\FilamentVoight\Models\Package;
use Statikbe\FilamentVoight\Parsers\BunLockParser;
use Statikbe\FilamentVoight\Parsers\ComposerLockParser;
use Statikbe\FilamentVoight\Parsers\LockfileParser;
use Statikbe\FilamentVoight\Parsers\PackageLockParser;
use Statikbe\FilamentVoight\Parsers\UnsupportedLockfileException;
use Statikbe\FilamentVoight\Parsers\YarnBerryLockParser;
use Statikbe\FilamentVoight\Parsers\YarnLockParser;
use Statikbe\FilamentVoight\Support\VersionKey;

/**
 * @phpstan-import-type ParsedPackage from LockfileParser
 */
class ProcessLockFilesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    /** @var array<int> */
    public array $backoff = [10, 60, 180];

    /**
     * Manifests are uploaded next to lockfiles so parsers can detect direct
     * dependencies; they are never parsed on their own.
     *
     * @var array<int, string>
     */
    private const array MANIFEST_FILENAMES = ['composer.json', 'package.json'];

    /**
     * Warnings collected while parsing, stored on the sync when it completes.
     *
     * @var array<int, array{code: string, context: array<string, string>}>
     */
    private array $warnings = [];

    public function __construct(
        public DependencySync $sync,
    ) {}

    public function handle(): void
    {
        if (empty($this->sync->lockfile_paths)) {
            $this->fail(new RuntimeException("DependencySync {$this->sync->id} has no lockfile paths"));

            return;
        }

        $this->sync->update(['status' => DependencySyncStatus::Processing]);

        Log::info('[Voight] Lock file processing started', [
            'sync' => $this->sync->id,
            'environment' => $this->sync->environment_id,
            'lockfiles' => $this->sync->lockfile_paths,
        ]);

        $this->warnings = [];

        try {
            $parsedLockfiles = $this->parseLockFiles();
            $packageCount = array_sum(array_map(count(...), $parsedLockfiles));

            Log::info('[Voight] Parsed lock files', [
                'sync' => $this->sync->id,
                'package_count' => $packageCount,
            ]);

            DB::transaction(function () use ($parsedLockfiles) {
                $this->syncPackages($parsedLockfiles);
            });

            $this->sync->update([
                'status' => DependencySyncStatus::Completed,
                'package_count' => $packageCount,
                'warnings' => $this->warnings ?: null,
                'synced_at' => now(),
            ]);

            $this->sync->environment->update(['scanned_at' => now()]);

            Log::info('[Voight] Lock file processing completed', [
                'sync' => $this->sync->id,
                'package_count' => $packageCount,
            ]);

            RunOsvScanJob::dispatch($this->sync->environment, AuditRunTrigger::PostSync);
            RunTagRulesJob::dispatchIfRulesExist();
        } catch (\Throwable $e) {
            Log::error('[Voight] Lock file processing failed', [
                'sync' => $this->sync->id,
                'environment' => $this->sync->environment_id,
                'error' => $e->getMessage(),
                'attempt' => $this->attempts(),
            ]);

            $this->sync->update([
                'status' => DependencySyncStatus::Failed,
                'error_message' => mb_substr($e->getMessage(), 0, 500),
            ]);

            throw $e;
        }
    }

    /**
     * Parse keys are only unique within one lockfile, so results stay grouped per lockfile path.
     *
     * @return array<string, array<int, ParsedPackage>> lockfile path => parsed packages
     */
    private function parseLockFiles(): array
    {
        $disk = Storage::disk(FilamentVoight::config()->getLockfilesDisk());
        $parsedLockfiles = [];

        foreach ($this->sync->lockfile_paths ?? [] as $path) {
            $filename = basename($path);

            if (in_array($filename, self::MANIFEST_FILENAMES, true)) {
                continue;
            }

            $content = $disk->get($path);

            if (! $content) {
                Log::warning('[Voight] Lockfile not found on disk, skipping', [
                    'sync' => $this->sync->id,
                    'path' => $path,
                ]);
                $this->addWarning(SyncWarning::LockfileMissingOnDisk, $path);

                continue;
            }

            try {
                $parsed = match ($filename) {
                    'composer.lock' => (new ComposerLockParser)->parse(
                        $content,
                        $this->findCompanionFile($path, 'composer.json', $disk),
                    ),
                    'package-lock.json' => (new PackageLockParser)->parse($content),
                    'yarn.lock' => $this->parseYarnLock($path, $content, $disk),
                    'bun.lock' => (new BunLockParser)->parse($content),
                    default => null,
                };
            } catch (UnsupportedLockfileException $e) {
                $this->warnUnsupported($e->warning, $path);

                continue;
            }

            if ($parsed === null) {
                $this->warnUnsupported(SyncWarning::UnsupportedLockfile, $path);

                continue;
            }

            if ($parsed === [] && $this->isUnreadable($filename, $content)) {
                $this->warnUnsupported(SyncWarning::LockfileUnreadable, $path);

                continue;
            }

            Log::debug('[Voight] Parsed lockfile', [
                'sync' => $this->sync->id,
                'file' => $filename,
                'packages_found' => count($parsed),
            ]);

            $parsedLockfiles[$path] = $parsed;
        }

        return $parsedLockfiles;
    }

    /**
     * Some parsers read a corrupt file as "nothing installed", which would look like every package was removed.
     */
    private function isUnreadable(string $filename, string $content): bool
    {
        return match ($filename) {
            'composer.lock', 'package-lock.json' => ! isset(json_decode($content, true)['packages']),
            'yarn.lock' => preg_match('/^(# yarn lockfile v1|__metadata:)/m', $content) !== 1,
            default => false,
        };
    }

    /**
     * @return array<int, ParsedPackage>
     */
    private function parseYarnLock(string $path, string $content, Filesystem $disk): array
    {
        $packageJson = $this->findCompanionFile($path, 'package.json', $disk);

        if (YarnBerryLockParser::detects($content)) {
            return (new YarnBerryLockParser)->parse($content, $packageJson);
        }

        if ($packageJson !== null && array_key_exists('workspaces', (array) json_decode($packageJson, true))) {
            $this->warnUnsupported(SyncWarning::YarnWorkspacesUnsupported, $path);
        }

        return (new YarnLockParser)->parse($content, $packageJson);
    }

    private function warnUnsupported(SyncWarning $warning, string $path): void
    {
        Log::warning('[Voight] Lockfile not fully supported', [
            'sync' => $this->sync->id,
            'path' => $path,
            'warning' => $warning->value,
        ]);

        $this->addWarning($warning, $path);
    }

    private function addWarning(SyncWarning $warning, string $path): void
    {
        $this->warnings[] = ['code' => $warning->value, 'context' => ['file' => basename($path)]];
    }

    /**
     * Look for a companion file (e.g. package.json) in the same directory as the given lockfile path.
     */
    private function findCompanionFile(string $lockfilePath, string $companionFilename, Filesystem $disk): ?string
    {
        $companionPath = dirname($lockfilePath) . '/' . $companionFilename;

        if (in_array($companionPath, $this->sync->lockfile_paths ?? [], true)) {
            return $disk->get($companionPath);
        }

        return null;
    }

    /**
     * Replace the environment's installed packages and edges with the parsed graph.
     *
     * @param  array<string, array<int, ParsedPackage>>  $parsedLockfiles  lockfile path => parsed packages
     */
    private function syncPackages(array $parsedLockfiles): void
    {
        $environmentId = $this->sync->environment_id;
        $environmentPackageModel = FilamentVoight::config()->getEnvironmentPackageModel();

        $environmentPackageModel::where('environment_id', $environmentId)->delete();

        $packageModels = $this->resolvePackageModels(array_merge(...array_values($parsedLockfiles)));
        $nodeIds = [];
        $nodeRows = [];
        $now = now();

        foreach ($parsedLockfiles as $path => $parsedPackages) {
            foreach ($parsedPackages as $parsed) {
                $id = Str::ulid()->toBase32();
                $nodeIds[$path][$parsed['key']] = $id;

                $nodeRows[] = [
                    'id' => $id,
                    'environment_id' => $environmentId,
                    'package_id' => $packageModels[self::packageKey($parsed)]->id,
                    'version' => $parsed['version'],
                    'version_sort' => VersionKey::for($parsed['version']),
                    'is_direct' => $parsed['is_direct'],
                    'is_dev' => $parsed['is_dev'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($nodeRows, 500) as $chunk) {
            $environmentPackageModel::insert($chunk);
        }

        foreach (array_chunk($this->edgeRows($parsedLockfiles, $nodeIds), 500) as $chunk) {
            EnvironmentPackageDependency::query()->insert($chunk);
        }
    }

    /**
     * @param  array<string, array<int, ParsedPackage>>  $parsedLockfiles
     * @param  array<string, array<string, string>>  $nodeIds  lockfile path => parse key => node id
     * @return array<int, array{parent_id: string, child_id: string, constraint: string|null, kind: string}>
     */
    private function edgeRows(array $parsedLockfiles, array $nodeIds): array
    {
        $edgeRows = [];

        foreach ($parsedLockfiles as $path => $parsedPackages) {
            foreach ($parsedPackages as $parsed) {
                $parentId = $nodeIds[$path][$parsed['key']];

                foreach ($parsed['dependencies'] as $dependency) {
                    $childId = $nodeIds[$path][$dependency['key']] ?? null;

                    if ($childId !== null) {
                        $edgeRows[$parentId . '|' . $childId] ??= [
                            'parent_id' => $parentId,
                            'child_id' => $childId,
                            'constraint' => $dependency['constraint'],
                            'kind' => $dependency['kind']->value,
                        ];
                    }
                }
            }
        }

        return array_values($edgeRows);
    }

    /**
     * @param  array<int, ParsedPackage>  $parsedPackages
     * @return array<string, Package> "type|name" => package
     */
    private function resolvePackageModels(array $parsedPackages): array
    {
        $uniquePackages = [];

        foreach ($parsedPackages as $parsed) {
            $uniquePackages[self::packageKey($parsed)] = $parsed;
        }

        $packageModel = FilamentVoight::config()->getPackageModel();

        $packages = $packageModel::whereIn('name', array_column($uniquePackages, 'name'))
            ->get()
            ->keyBy(fn (Package $package): string => $package->type->value . '|' . $package->name);

        foreach ($uniquePackages as $typeAndName => $parsed) {
            if (! $packages->has($typeAndName)) {
                $packages[$typeAndName] = $packageModel::create(['name' => $parsed['name'], 'type' => $parsed['type']]);
            }
        }

        return $packages->all();
    }

    /**
     * @param  ParsedPackage  $parsed
     * @return string "type|name", matching the keys of resolvePackageModels()
     */
    private static function packageKey(array $parsed): string
    {
        return $parsed['type']->value . '|' . $parsed['name'];
    }
}
