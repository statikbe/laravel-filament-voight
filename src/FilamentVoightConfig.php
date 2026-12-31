<?php

namespace Statikbe\FilamentVoight;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Statikbe\FilamentVoight\Http\Middleware\EnsureMcpUserToken;
use Statikbe\FilamentVoight\Models\AlertRecipient;
use Statikbe\FilamentVoight\Models\AlertSetting;
use Statikbe\FilamentVoight\Models\AuditFinding;
use Statikbe\FilamentVoight\Models\AuditRun;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Models\BoardCardComment;
use Statikbe\FilamentVoight\Models\BoardCardMove;
use Statikbe\FilamentVoight\Models\Customer;
use Statikbe\FilamentVoight\Models\DependencySync;
use Statikbe\FilamentVoight\Models\Environment;
use Statikbe\FilamentVoight\Models\EnvironmentPackage;
use Statikbe\FilamentVoight\Models\EnvironmentSystemDetail;
use Statikbe\FilamentVoight\Models\EnvironmentVulnerability;
use Statikbe\FilamentVoight\Models\NightlySweep;
use Statikbe\FilamentVoight\Models\OsvScan;
use Statikbe\FilamentVoight\Models\Package;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Models\Tag;
use Statikbe\FilamentVoight\Models\TagRule;
use Statikbe\FilamentVoight\Models\TagType;
use Statikbe\FilamentVoight\Models\Team;
use Statikbe\FilamentVoight\Models\Vulnerability;
use Statikbe\FilamentVoight\Models\VulnerablePackageRange;

class FilamentVoightConfig
{
    // -- Panel --

    public function getPanelPath(): string
    {
        return $this->packageConfig('panel.path', 'voight');
    }

    // -- Scanner --

    public function getScannerUrl(): ?string
    {
        return $this->packageConfig('scanner.url');
    }

    public function getScannerToken(): ?string
    {
        return $this->packageConfig('scanner.token');
    }

    /** Packages per nightly batch, clamped to the scanner's 1..8000 (MAX_PACKAGES_PER_BATCH). */
    public function getScannerBatchSize(): int
    {
        return max(1, min(8000, (int) $this->packageConfig('scanner.batch_size', 5000)));
    }

    public function getScannerCallbackSecret(): ?string
    {
        $secret = $this->packageConfig('scanner.callback_secret');

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * Where the scanner posts completion callbacks, or null when callbacks are
     * off (polling still completes every scan). The scanner only accepts https,
     * and callbacks need a callback secret to be verified.
     */
    public function getScannerCallbackUrl(): ?string
    {
        $url = $this->packageConfig('scanner.callback_url');

        if ($url === null) {
            // Default to the package's own callback route, when it is registered.
            $url = Route::has('voight.scans.callback') ? route('voight.scans.callback') : null;
        }

        if ($url === null || $url === '') {
            return null;
        }

        $url = (string) $url;

        if ($this->getScannerCallbackSecret() === null) {
            Log::warning('Voight scanner callbacks are disabled: VOIGHT_SCANNER_CALLBACK_SECRET is not set, so every callback would be rejected. Scans still complete by polling.');

            return null;
        }

        if (! str_starts_with(strtolower($url), 'https://')) {
            Log::warning("Voight scanner callbacks are disabled: the callback URL {$url} is not https. Scans still complete by polling.");

            return null;
        }

        return $url;
    }

    public function getScannerPollInterval(): int
    {
        return (int) ($this->packageConfig('scanner.poll_interval') ?? 15);
    }

    public function getScannerMaxResubmits(): int
    {
        return (int) ($this->packageConfig('scanner.max_resubmits') ?? 2);
    }

    /** Minutes a scan may stay pending or processing before the reaper fails it. */
    public function getScannerReapScansAfterMinutes(): int
    {
        return (int) ($this->packageConfig('scanner.reap_scans_after_minutes') ?? 120);
    }

    /** Minutes a nightly sweep may stay scanning or recording before the reaper fails it. */
    public function getScannerReapSweepsAfterMinutes(): int
    {
        return (int) ($this->packageConfig('scanner.reap_sweeps_after_minutes') ?? 360);
    }

    public function getScannerNightlyCron(): string
    {
        return (string) $this->packageConfig('scanner.nightly_cron', '0 0 * * *');
    }

    // -- Lockfiles --

    public function getLockfilesDisk(): string
    {
        return $this->packageConfig('lockfiles.disk', 'voight-lockfiles');
    }

    // -- Environments --

    /**
     * @return array<string, array<int, string>>
     */
    public function getEnvironmentStagePrefixes(): array
    {
        return $this->packageConfig('environments.stages', []);
    }

    // -- Teams --

    public function getTeamAvatarDisk(): string
    {
        return $this->packageConfig('teams.avatar_disk', 'public');
    }

    // -- Icons --

    /**
     * Icon overrides keyed by VoightIcon value (e.g. "severity.critical").
     *
     * @return array<string, mixed>
     */
    public function getIconOverrides(): array
    {
        return (array) $this->packageConfig('icons', []);
    }

    // -- Favicons --

    public function isFaviconFetchingEnabled(): bool
    {
        return (bool) $this->packageConfig('favicons.enabled', true);
    }

    public function getFaviconsDisk(): string
    {
        return $this->packageConfig('favicons.disk', 'public');
    }

    public function getFaviconsDirectory(): string
    {
        return $this->packageConfig('favicons.directory', 'voight/favicons');
    }

    public function getFaviconRefreshAfterDays(): int
    {
        return (int) $this->packageConfig('favicons.refresh_after_days', 30);
    }

    /**
     * @return array<string>
     */
    public function getFaviconFallbackDrivers(): array
    {
        return $this->packageConfig('favicons.fallback_drivers', []);
    }

    /**
     * @return array{username: string, password: string}|null
     */
    public function getFaviconBasicAuth(): ?array
    {
        $username = (string) $this->packageConfig('favicons.basic_auth.username', '');

        if ($username === '') {
            return null;
        }

        return ['username' => $username, 'password' => (string) $this->packageConfig('favicons.basic_auth.password', '')];
    }

    // -- API --

    /**
     * @return array<string>
     */
    public function getApiMiddleware(): array
    {
        return $this->packageConfig('api.middleware', ['auth:sanctum']);
    }

    // -- MCP --

    public function mcpEnabled(): bool
    {
        return (bool) $this->packageConfig('mcp.enabled', false);
    }

    public function getMcpPath(): string
    {
        return $this->packageConfig('mcp.path', 'mcp/voight');
    }

    /**
     * @return array<string>
     */
    public function getMcpMiddleware(): array
    {
        return $this->packageConfig('mcp.middleware', ['auth:api', EnsureMcpUserToken::class]);
    }

    public function mcpWriteToolsEnabled(): bool
    {
        return (bool) $this->packageConfig('mcp.write_tools', true);
    }

    /**
     * Whether the host registered Mcp::oauthRoutes(), so clients that only speak
     * OAuth (claude.ai, ChatGPT) can connect.
     */
    public function mcpOAuthAvailable(): bool
    {
        return Route::has('mcp.oauth.protected-resource') || Route::has('mcp.oauth.protected-resource.nested');
    }

    // -- Models --

    /**
     * @return class-string<Customer>
     */
    public function getCustomerModel(): string
    {
        return $this->packageConfig('models.customer', Customer::class);
    }

    /**
     * @return class-string<Project>
     */
    public function getProjectModel(): string
    {
        return $this->packageConfig('models.project', Project::class);
    }

    /**
     * @return class-string<Environment>
     */
    public function getEnvironmentModel(): string
    {
        return $this->packageConfig('models.environment', Environment::class);
    }

    /**
     * @return class-string<Package>
     */
    public function getPackageModel(): string
    {
        return $this->packageConfig('models.package', Package::class);
    }

    /**
     * @return class-string<EnvironmentPackage>
     */
    public function getEnvironmentPackageModel(): string
    {
        return $this->packageConfig('models.environment_package', EnvironmentPackage::class);
    }

    /**
     * @return class-string<DependencySync>
     */
    public function getDependencySyncModel(): string
    {
        return $this->packageConfig('models.dependency_sync', DependencySync::class);
    }

    /**
     * @return class-string<EnvironmentSystemDetail>
     */
    public function getEnvironmentSystemDetailModel(): string
    {
        return $this->packageConfig('models.environment_system_detail', EnvironmentSystemDetail::class);
    }

    /**
     * @return class-string<Vulnerability>
     */
    public function getVulnerabilityModel(): string
    {
        return $this->packageConfig('models.vulnerability', Vulnerability::class);
    }

    /**
     * @return class-string<VulnerablePackageRange>
     */
    public function getVulnerablePackageRangeModel(): string
    {
        return $this->packageConfig('models.vulnerable_package_range', VulnerablePackageRange::class);
    }

    /**
     * @return class-string<AuditRun>
     */
    public function getAuditRunModel(): string
    {
        return $this->packageConfig('models.audit_run', AuditRun::class);
    }

    /**
     * @return class-string<AuditFinding>
     */
    public function getAuditFindingModel(): string
    {
        return $this->packageConfig('models.audit_finding', AuditFinding::class);
    }

    /**
     * @return class-string<OsvScan>
     */
    public function getOsvScanModel(): string
    {
        return $this->packageConfig('models.osv_scan', OsvScan::class);
    }

    /**
     * @return class-string<NightlySweep>
     */
    public function getNightlySweepModel(): string
    {
        return $this->packageConfig('models.nightly_sweep', NightlySweep::class);
    }

    /**
     * @return class-string<TagType>
     */
    public function getTagTypeModel(): string
    {
        return $this->packageConfig('models.tag_type', TagType::class);
    }

    /**
     * @return class-string<TagRule>
     */
    public function getTagRuleModel(): string
    {
        return $this->packageConfig('models.tag_rule', TagRule::class);
    }

    /**
     * @return class-string<Board>
     */
    public function getBoardModel(): string
    {
        return $this->packageConfig('models.board', Board::class);
    }

    /**
     * @return class-string<BoardCardComment>
     */
    public function getBoardCardCommentModel(): string
    {
        return $this->packageConfig('models.board_card_comment', BoardCardComment::class);
    }

    /**
     * @return class-string<BoardCardMove>
     */
    public function getBoardCardMoveModel(): string
    {
        return $this->packageConfig('models.board_card_move', BoardCardMove::class);
    }

    /**
     * @return class-string<EnvironmentVulnerability>
     */
    public function getEnvironmentVulnerabilityModel(): string
    {
        return $this->packageConfig('models.environment_vulnerability', EnvironmentVulnerability::class);
    }

    /**
     * @return class-string<Tag>
     */
    public function getTagModel(): string
    {
        return $this->packageConfig('models.tag', Tag::class);
    }

    /**
     * @return class-string<AlertSetting>
     */
    public function getAlertSettingModel(): string
    {
        return $this->packageConfig('models.alert_setting', AlertSetting::class);
    }

    /**
     * Resolve the host application's authenticatable user model.
     *
     * The module never references App\Models\User directly, so the class
     * is resolved from config at runtime.
     *
     * @return class-string
     */
    public function getUserModel(): string
    {
        return $this->packageConfig('models.user')
            ?? config('auth.providers.users.model')
            ?? User::class;
    }

    // -- Notifications --

    public function getSlackDefaultChannel(): ?string
    {
        return $this->packageConfig('notifications.slack_default_channel');
    }

    /**
     * The mailer used to send alert emails. Null lets the host app's default mailer handle them.
     */
    public function getAlertMailer(): ?string
    {
        $mailer = $this->packageConfig('notifications.mailer');

        return blank($mailer) ? null : $mailer;
    }

    /**
     * @return array{address: string, name: string|null}|null
     */
    public function getAlertMailFrom(): ?array
    {
        $address = $this->packageConfig('notifications.mail_from_address');

        if (blank($address)) {
            return null;
        }

        return [
            'address' => $address,
            'name' => $this->packageConfig('notifications.mail_from_name'),
        ];
    }

    public function getAlertsPanelId(): string
    {
        return $this->packageConfig('notifications.panel_id') ?: 'voight';
    }

    public function getAlertsQueue(): ?string
    {
        return $this->packageConfig('notifications.queue');
    }

    // -- Morph Map --

    /**
     * @return array<string, class-string>
     */
    public function getMorphMap(): array
    {
        return $this->packageConfig('morph_map', [
            'voight-customer' => Customer::class,
            'voight-project' => Project::class,
            'voight-environment' => Environment::class,
            'voight-package' => Package::class,
            'voight-environment-package' => EnvironmentPackage::class,
            'voight-dependency-sync' => DependencySync::class,
            'voight-vulnerability' => Vulnerability::class,
            'voight-vulnerable-package-range' => VulnerablePackageRange::class,
            'voight-audit-run' => AuditRun::class,
            'voight-audit-finding' => AuditFinding::class,
            'voight-alert-setting' => AlertSetting::class,
            'voight-alert-recipient' => AlertRecipient::class,
            'voight-team' => Team::class,
            'voight-tag-type' => TagType::class,
            'voight-tag' => Tag::class,
            'voight-tag-rule' => TagRule::class,
            'voight-board' => Board::class,
            'voight-board-card-comment' => BoardCardComment::class,
            'voight-board-card-move' => BoardCardMove::class,
            'voight-environment-vulnerability' => EnvironmentVulnerability::class,
        ]);
    }

    // -- Allowed lockfile names --

    /**
     * @return array<string>
     */
    public function getAllowedLockfileNames(): array
    {
        return $this->packageConfig('lockfiles.allowed_names', [
            'composer.lock',
            'package-lock.json',
            'yarn.lock',
            'pnpm-lock.yaml',
            'bun.lock',
            'package.json',
            'composer.json',
        ]);
    }

    private function packageConfig(string $configKey, mixed $default = null): mixed
    {
        return config(FilamentVoightPlugin::ID . '.' . $configKey, $default);
    }
}
