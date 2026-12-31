<?php

use Carbon\CarbonInterface;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\TestResponse;
use Statikbe\FilamentVoight\Enums\AuditRunTrigger;
use Statikbe\FilamentVoight\Models\AuditFinding;
use Statikbe\FilamentVoight\Models\AuditRun;
use Statikbe\FilamentVoight\Models\Environment;
use Statikbe\FilamentVoight\Models\EnvironmentPackage;
use Statikbe\FilamentVoight\Models\Package;
use Statikbe\FilamentVoight\Models\Team;
use Statikbe\FilamentVoight\Models\Vulnerability;
use Statikbe\FilamentVoight\Services\EnvironmentVulnerabilityTracker;
use Statikbe\FilamentVoight\Services\RecordEnvironmentAuditRunsService;
use Statikbe\FilamentVoight\Tests\Support\Passport\FakePassportAccessToken;
use Statikbe\FilamentVoight\Tests\Support\User;
use Statikbe\FilamentVoight\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * Raw contents of a lockfile fixture under tests/Fixtures/lockfiles.
 */
function lockfileFixture(string $path): string
{
    return file_get_contents(__DIR__ . '/Fixtures/lockfiles/' . $path);
}

/**
 * A single QueryBuilder filter rule, shaped for `tableDeferredFilters.queryBuilder.rules`.
 *
 * @param  array<string, mixed>  $settings
 * @return array<string, array<string, mixed>>
 */
function queryBuilderRule(string $type, string $operator, array $settings = []): array
{
    return [(string) Str::uuid() => ['type' => $type, 'data' => ['operator' => $operator, 'settings' => $settings]]];
}

/**
 * @return array<string, mixed>
 */
function rawVuln(string $id, string $pkgName, string $fixed): array
{
    return [
        'id' => $id,
        'aliases' => ['CVE-x'],
        'summary' => 'summary of ' . $id,
        'details' => 'details',
        'published' => '2021-02-15T16:13:26Z',
        'modified' => '2024-03-15T09:12:01Z',
        'database_specific' => ['severity' => 'HIGH'],
        'affected' => [[
            'package' => ['name' => $pkgName, 'ecosystem' => 'Packagist'],
            'ranges' => [['type' => 'ECOSYSTEM', 'events' => [['introduced' => '0'], ['fixed' => $fixed]]]],
        ]],
    ];
}

/**
 * Index parsed packages by their key.
 *
 * @param  array<int, array<string, mixed>>  $packages
 * @return array<string, array<string, mixed>>
 */
function byKey(array $packages): array
{
    return collect($packages)->keyBy('key')->all();
}

/**
 * The keys a parsed package depends on, sorted.
 *
 * @param  array<string, mixed>  $package
 * @return array<int, string>
 */
function dependencyKeys(array $package): array
{
    return collect($package['dependencies'])->pluck('key')->sort()->values()->all();
}

/**
 * Fake the async OSV scanner: POST /scans (distinct ids per call), the
 * presigned upload, GET /scans/{id} with the given status, and the result
 * download. Scanner URL must be https://scanner.test/scans.
 *
 * @param  array<string, mixed>  $result  result.json body
 * @param  array<string, mixed>|null  $error  error object for status=failed
 */
function fakeScanner(array $result = ['findings' => [], 'vulnerabilities' => [], 'summary' => []], string $status = 'done', ?array $error = null): void
{
    $counter = 0;

    Http::fake(function (Request $request) use (&$counter, $result, $status, $error) {
        $url = $request->url();

        if ($request->method() === 'POST' && $url === 'https://scanner.test/scans') {
            $counter++;
            $id = '01J9ZK3M4N5P6R7S8T9V0W' . str_pad((string) $counter, 4, '0', STR_PAD_LEFT);

            return Http::response([
                'scan_id' => $id,
                'upload' => ['url' => "https://s3.test/upload/{$id}", 'method' => 'PUT', 'headers' => ['Content-Type' => 'application/json'], 'expires_at' => '2026-10-05T10:15:00.000Z'],
            ], 201);
        }

        if ($request->method() === 'PUT' && str_starts_with($url, 'https://s3.test/upload/')) {
            return Http::response('', 200);
        }

        if ($request->method() === 'GET' && str_starts_with($url, 'https://scanner.test/scans/')) {
            $id = basename($url);

            return Http::response([
                'scan_id' => $id,
                'type' => 'locks',
                'status' => $status,
                'created_at' => '2026-10-05T10:00:00.000Z',
                'result_url' => $status === 'done' ? "https://s3.test/result/{$id}" : null,
                'error' => $error,
            ], 200);
        }

        if ($request->method() === 'GET' && str_starts_with($url, 'https://s3.test/result/')) {
            return Http::response($result, 200);
        }

        return Http::response('unexpected request ' . $request->method() . ' ' . $url, 500);
    });
}

/**
 * A persisted user, member of the given teams.
 */
function mcpUser(Team ...$teams): User
{
    $user = User::forceCreate([
        'name' => 'MCP user',
        'email' => fake()->unique()->safeEmail(),
        'password' => 'secret',
    ]);

    foreach ($teams as $team) {
        $team->users()->attach($user->id);
    }

    return $user;
}

/**
 * Records a finding in the environment's latest audit run (created when missing), and
 * installs the package version in the environment unless $installed is false.
 *
 * @param  array<string, mixed>  $node  attributes of the installed copy (is_direct, is_dev)
 */
function mcpFinding(Environment $environment, Vulnerability $vulnerability, string $package = 'lodash', string $version = '1.0.0', ?string $fixedVersion = '2.0.0', array $node = ['is_direct' => true], string $type = 'npm', bool $installed = true): AuditFinding
{
    $run = AuditRun::query()->where('environment_id', $environment->id)->orderByDesc('started_at')->first()
        ?? AuditRun::factory()->for($environment)->create();
    $packageModel = Package::query()->firstOrCreate(['name' => $package, 'type' => $type]);

    if ($installed && ! EnvironmentPackage::query()->where(['environment_id' => $environment->id, 'package_id' => $packageModel->id, 'version' => $version])->exists()) {
        EnvironmentPackage::factory()->for($environment)->for($packageModel)->create(['version' => $version, ...$node]);
    }

    return AuditFinding::factory()->for($run)->for($packageModel)->for($vulnerability)->create([
        'installed_version' => $version,
        'fixed_version' => $fixedVersion,
    ]);
}

/**
 * The structured content of an MCP tool response.
 *
 * @return array<string, mixed>
 */
function structuredContent(TestResponse $response): array
{
    $content = [];

    $response->assertHasNoErrors()->assertStructuredContent(function (AssertableJson $json) use (&$content) {
        $content = $json->toArray();
        $json->etc();
    });

    return $content;
}

/**
 * A Passport 13 access token as the Passport guard hands it to the user, without
 * installing Passport.
 *
 * @param  array<string>  $scopes
 */
function fakePassportAccessToken(array $scopes): object
{
    if (! class_exists('Laravel\Passport\AccessToken')) {
        class_alias(FakePassportAccessToken::class, 'Laravel\Passport\AccessToken');
    }

    $class = 'Laravel\Passport\AccessToken';

    return new $class(['oauth_access_token_id' => 'token-id', 'oauth_scopes' => $scopes]);
}

/**
 * A real PNG of the given size: favicons are only stored when their bytes are a raster image.
 */
function pngIcon(int $size = 1): string
{
    $image = imagecreatetruecolor($size, $size);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * A real ICO file wrapping a 1x1 PNG.
 */
function icoIcon(): string
{
    $png = pngIcon();

    return pack('vvv', 0, 1, 1) . pack('CCCCvvVV', 1, 1, 0, 0, 1, 32, strlen($png), 22) . $png;
}

/**
 * Lets the first recording of a run end in a deadlock. Laravel only retries the outermost transaction, so
 * this leaves the transaction around the test; RefreshDatabase then migrates again for the next test.
 */
function deadlockOnFirstRecording(): void
{
    DB::rollBack();
    app()->instance('db.transactions', new DatabaseTransactionsManager);
    DB::connection()->setTransactionManager(app('db.transactions'));

    app()->instance(RecordEnvironmentAuditRunsService::class, new class(app(EnvironmentVulnerabilityTracker::class)) extends RecordEnvironmentAuditRunsService
    {
        private bool $hasFailed = false;

        public function record(Environment $environment, array $findingsMap, array $vulnerabilityModels, array $rawVulnerabilities, AuditRunTrigger $trigger, ?CarbonInterface $scanStartedAt = null, array $skippedPackageKeys = []): AuditRun
        {
            $auditRun = parent::record($environment, $findingsMap, $vulnerabilityModels, $rawVulnerabilities, $trigger, $scanStartedAt, $skippedPackageKeys);

            if (! $this->hasFailed) {
                $this->hasFailed = true;

                throw new PDOException('Deadlock found when trying to get lock');
            }

            return $auditRun;
        }
    });
}
