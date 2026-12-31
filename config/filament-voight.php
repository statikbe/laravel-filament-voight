<?php

use Statikbe\FilamentVoight\Http\Middleware\AuthenticateProjectToken;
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
use Statikbe\FilamentVoight\Models\Package;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Models\Tag;
use Statikbe\FilamentVoight\Models\TagRule;
use Statikbe\FilamentVoight\Models\TagType;
use Statikbe\FilamentVoight\Models\Team;
use Statikbe\FilamentVoight\Models\Vulnerability;
use Statikbe\FilamentVoight\Models\VulnerablePackageRange;

// config for Statikbe/FilamentVoight
return [
    /*
    |--------------------------------------------------------------------------
    | Panel
    |--------------------------------------------------------------------------
    |
    | Configuration for the standalone Voight panel. To use it, register
    | FilamentVoightPanelProvider in your app's service providers.
    | Alternatively, register FilamentVoightPlugin in your existing panel.
    |
    */
    'panel' => [
        'path' => 'voight',
    ],

    'lockfiles' => [
        'disk' => env('VOIGHT_LOCKFILES_DISK', 'voight-lockfiles'),
        'allowed_names' => [
            'composer.lock',
            'package-lock.json',
            'yarn.lock',
            'pnpm-lock.yaml',
            'bun.lock',
            'package.json',
            'composer.json',
        ],
    ],

    'api' => [
        'middleware' => [AuthenticateProjectToken::class],
    ],

    /*
    | Environment names are matched case-insensitively against these prefixes
    | to colour their badges; the first matching stage wins, anything else is
    | grey. Stages: production, acceptance, staging, feature, local.
    */
    'environments' => [
        'stages' => [
            'production' => ['prod', 'prd', 'live'],
            'acceptance' => ['acc', 'uat'],
            'staging' => ['stag', 'test', 'qa'],
            'feature' => ['feat'],
            'local' => ['local', 'dev'],
        ],
    ],

    /*
    | Team avatars are stored on this disk; it must be publicly reachable.
    */
    'teams' => [
        'avatar_disk' => env('VOIGHT_TEAM_AVATAR_DISK', 'public'),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP server
    |--------------------------------------------------------------------------
    |
    | Lets AI clients (Claude, ChatGPT, Cursor, ...) query Voight. When enabled,
    | a local server is available through `php artisan mcp:start voight` and a
    | remote one at `path`. Remote users sign in with OAuth from the "Set up
    | MCP" page (Settings navigation group): the host installs Passport, defines the `api`
    | guard and calls Mcp::oauthRoutes().
    | `write_tools` exposes the tools that create customers, projects and
    | project tokens, and assign tags.
    |
    */
    'mcp' => [
        'enabled' => (bool) env('VOIGHT_MCP_ENABLED', false),
        'path' => 'mcp/voight',
        'middleware' => ['auth:api', EnsureMcpUserToken::class],
        'write_tools' => (bool) env('VOIGHT_MCP_WRITE_TOOLS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | OSV Scanner Lambda
    |--------------------------------------------------------------------------
    |
    | URL and bearer token for the voight-osv-scanner-lambda endpoint.
    | The voight app calls this on its daily cron and after each sync.
    |
    */
    'scanner' => [
        'url' => env('VOIGHT_SCANNER_URL'),
        'token' => env('VOIGHT_SCANNER_TOKEN'),

        /*
        | Where the scanner posts completion callbacks. Unset uses the package's
        | own route; an empty string disables callbacks (polling still works),
        | e.g. for local development the scanner cannot reach.
        */
        'callback_url' => env('VOIGHT_SCANNER_CALLBACK_URL'),
        'callback_secret' => env('VOIGHT_SCANNER_CALLBACK_SECRET'),

        // Packages per nightly batch: 1..8000 (the scanner's limit); clamped into range.
        'batch_size' => (int) env('VOIGHT_SCANNER_BATCH_SIZE', 5000),
        'poll_interval' => (int) env('VOIGHT_SCANNER_POLL_INTERVAL', 15),
        'max_resubmits' => (int) env('VOIGHT_SCANNER_MAX_RESUBMITS', 2),

        /*
        | The hourly voight:reap-stranded-scans command fails scans still pending
        | or processing after this many minutes, and nightly sweeps still scanning
        | or recording after this many minutes, recording failed audit runs.
        */
        'reap_scans_after_minutes' => (int) env('VOIGHT_SCANNER_REAP_SCANS_AFTER_MINUTES', 120),
        'reap_sweeps_after_minutes' => (int) env('VOIGHT_SCANNER_REAP_SWEEPS_AFTER_MINUTES', 360),

        /*
        | Cron expression for the nightly deduplicated OSV scan. Defaults to
        | midnight daily. Set to any valid cron expression (e.g. '0 2 * * *'
        | for 02:00) or an empty string to disable the automatic schedule.
        */
        'nightly_cron' => env('VOIGHT_SCANNER_NIGHTLY_CRON', '0 0 * * *'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | Configuration for the audit alert notifications (email + Slack). The
    | Slack bot token itself lives in the host app's config/services.php
    | (services.slack.notifications); only the default channel is set here.
    |
    */
    'notifications' => [
        'slack_default_channel' => env('VOIGHT_SLACK_CHANNEL'),
        'mailer' => env('VOIGHT_ALERT_MAILER'),
        'mail_from_address' => env('VOIGHT_ALERT_MAIL_FROM'),
        'mail_from_name' => env('VOIGHT_ALERT_MAIL_FROM_NAME'),
        'panel_id' => 'voight',
        'queue' => env('VOIGHT_ALERTS_QUEUE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Favicons
    |--------------------------------------------------------------------------
    |
    | Projects show their website's favicon in the panel tables. The site URL
    | is sent along with each lockfile sync (APP_URL in voight.sh), and the
    | icon is fetched from a production-stage environment (see
    | `environments.stages`) when one has a URL.
    |
    | That URL is trusted input: whoever holds a project's sync token decides
    | which address the server requests. Only raster images (ICO, PNG, JPEG,
    | GIF, WebP) are stored, so an SVG or any other response is never served.
    |
    | `fallback_drivers` are favicon-fetcher drivers tried when the site
    | itself yields nothing (e.g. 'duck-duck-go', 'google-shared-stuff').
    | These send the domain to a third party, so they are off by default.
    |
    | `basic_auth` credentials are sent to the project's own site only, for
    | sites behind an htaccess login. Leave them empty to send none.
    |
    */
    'favicons' => [
        'enabled' => env('VOIGHT_FAVICONS_ENABLED', true),
        'disk' => env('VOIGHT_FAVICONS_DISK', 'public'),
        'directory' => 'voight/favicons',
        'refresh_after_days' => 30,
        'fallback_drivers' => [],
        'basic_auth' => [
            'username' => env('VOIGHT_FAVICONS_BASIC_AUTH_USERNAME'),
            'password' => env('VOIGHT_FAVICONS_BASIC_AUTH_PASSWORD'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | Override the default models used by the package. This allows host
    | applications to extend the models with custom behavior.
    |
    */
    'models' => [
        // 'customer' => \Statikbe\FilamentVoight\Models\Customer::class,
        // 'project' => \Statikbe\FilamentVoight\Models\Project::class,
        // 'environment' => \Statikbe\FilamentVoight\Models\Environment::class,
        // 'package' => \Statikbe\FilamentVoight\Models\Package::class,
        // 'environment_package' => \Statikbe\FilamentVoight\Models\EnvironmentPackage::class,
        // 'dependency_sync' => \Statikbe\FilamentVoight\Models\DependencySync::class,
        // 'environment_system_detail' => \Statikbe\FilamentVoight\Models\EnvironmentSystemDetail::class,
        // 'vulnerability' => \Statikbe\FilamentVoight\Models\Vulnerability::class,
        // 'vulnerable_package_range' => \Statikbe\FilamentVoight\Models\VulnerablePackageRange::class,
        // 'audit_run' => \Statikbe\FilamentVoight\Models\AuditRun::class,
        // 'audit_finding' => \Statikbe\FilamentVoight\Models\AuditFinding::class,
        // 'osv_scan' => \Statikbe\FilamentVoight\Models\OsvScan::class,
        // 'nightly_sweep' => \Statikbe\FilamentVoight\Models\NightlySweep::class,
        // 'alert_setting' => \Statikbe\FilamentVoight\Models\AlertSetting::class,
        // 'tag_type' => \Statikbe\FilamentVoight\Models\TagType::class,
        // 'tag' => \Statikbe\FilamentVoight\Models\Tag::class,
        // 'tag_rule' => \Statikbe\FilamentVoight\Models\TagRule::class,
        // 'board' => \Statikbe\FilamentVoight\Models\Board::class,
        // 'board_card_comment' => \Statikbe\FilamentVoight\Models\BoardCardComment::class,
        // 'board_card_move' => \Statikbe\FilamentVoight\Models\BoardCardMove::class,
        // 'environment_vulnerability' => \Statikbe\FilamentVoight\Models\EnvironmentVulnerability::class,
        // 'user' => \App\Models\User::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Icons
    |--------------------------------------------------------------------------
    |
    | Override any icon the package renders, keyed by its VoightIcon value
    | (the `voight::` alias without the prefix). Values are an icon name
    | string or a BackedEnum such as \Filament\Support\Icons\Heroicon.
    | Anything not listed keeps its default.
    |
    | You can also use Filament's own alias system from a service provider:
    | FilamentIcon::register(['voight::severity.critical' => ...]). That
    | wins over this config.
    |
    | Run `php artisan voight:icons` (or `--json`) to list every icon with
    | its default, current value and a description of what it represents.
    |
    */
    'icons' => [
        // 'severity.critical' => 'phosphor-fire',
        // 'navigation.projects' => \Filament\Support\Icons\Heroicon::OutlinedFolder,
    ],

    /*
    |--------------------------------------------------------------------------
    | Morph Map
    |--------------------------------------------------------------------------
    |
    | Morph map aliases for the package models. These are registered
    | automatically via Relation::morphMap(). Override to customize
    | the aliases used in polymorphic relationships (e.g. Sanctum tokens).
    |
    */
    'morph_map' => [
        'voight-customer' => Customer::class,
        'voight-project' => Project::class,
        'voight-environment' => Environment::class,
        'voight-package' => Package::class,
        'voight-environment-package' => EnvironmentPackage::class,
        'voight-dependency-sync' => DependencySync::class,
        'voight-environment-system-detail' => EnvironmentSystemDetail::class,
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
    ],
];
