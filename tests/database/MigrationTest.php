<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Statikbe\FilamentVoight\Enums\PackageType;
use Statikbe\FilamentVoight\Models\AlertSetting;

it('creates all voight tables', function () {
    $tables = [
        'voight_customers',
        'voight_teams',
        'voight_team_user',
        'voight_projects',
        'voight_environments',
        'voight_packages',
        'voight_environment_packages',
        'voight_dependency_syncs',
        'voight_vulnerabilities',
        'voight_vulnerable_package_ranges',
        'voight_audit_runs',
        'voight_audit_findings',
        'voight_alert_settings',
        'voight_alert_recipients',
        'voight_alert_notification_logs',
        'voight_environment_system_details',
        'voight_environment_vulnerabilities',
        'voight_board_card_moves',
        'voight_board_card_comments',
    ];

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue("Table {$table} should exist");
    }
});

it('has expected columns on voight_alert_recipients', function () {
    expect(Schema::hasColumns('voight_alert_recipients', [
        'id', 'alert_setting_id', 'recipient_type', 'recipient_id', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

it('adds slack_channel and last_sent_at columns to voight_alert_settings', function () {
    expect(Schema::hasColumns('voight_alert_settings', [
        'slack_channel', 'last_sent_at', 'package_types',
    ]))->toBeTrue();
});

it('has expected columns on voight_projects', function () {
    expect(Schema::hasColumns('voight_projects', [
        'id', 'project_code', 'name', 'description', 'repo_url',
        'customer_id', 'team_id', 'is_muted', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

it('has expected columns on voight_vulnerabilities', function () {
    expect(Schema::hasColumns('voight_vulnerabilities', [
        'id', 'source', 'source_id', 'aliases', 'summary', 'details',
        'vulnerability_score', 'published_at', 'modified_at', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

it('has expected columns on voight_dependency_syncs', function () {
    expect(Schema::hasColumns('voight_dependency_syncs', [
        'id', 'environment_id', 'lockfile_hash', 'lockfile_paths',
        'package_count', 'status', 'error_message', 'synced_at',
    ]))->toBeTrue();
});

it('adds scan_nightly and trigger via the incremental migrations', function () {
    expect(Schema::hasColumn('voight_environments', 'scan_nightly'))->toBeTrue()
        ->and(Schema::hasColumn('voight_audit_runs', 'trigger'))->toBeTrue();
});

it('adds warnings to voight_dependency_syncs and error_message to voight_audit_runs', function () {
    expect(Schema::hasColumn('voight_dependency_syncs', 'warnings'))->toBeTrue()
        ->and(Schema::hasColumn('voight_audit_runs', 'error_message'))->toBeTrue();
});

it('stores dependency edges between installed packages and drops parent_package_id', function () {
    expect(Schema::hasColumns('voight_environment_package_dependencies', ['parent_id', 'child_id', 'constraint', 'kind']))->toBeTrue()
        ->and(Schema::hasColumn('voight_environment_packages', 'parent_package_id'))->toBeFalse();
});

it('creates the async scan tables', function () {
    expect(Schema::hasTable('voight_nightly_sweeps'))->toBeTrue()
        ->and(Schema::hasColumns('voight_osv_scans', [
            'id', 'scanner_scan_id', 'type', 'status', 'environment_id', 'nightly_sweep_id',
            'trigger', 'meta', 'resubmits', 'input_path', 'error_message', 'created_at', 'updated_at',
        ]))->toBeTrue();
});

it('adds an avatar_path column to voight_teams', function () {
    expect(Schema::hasColumn('voight_teams', 'avatar_path'))->toBeTrue();
});

it('backfills existing alert settings with every package type', function () {
    $setting = AlertSetting::factory()->global()->create();
    $migration = require __DIR__ . '/migrations/0001_01_01_000029_add_package_types_to_voight_alert_settings_table.php';

    $migration->down();
    $migration->up();

    expect(json_decode(DB::table('voight_alert_settings')->where('id', $setting->id)->value('package_types'), true))
        ->toBe(array_column(PackageType::cases(), 'value'));
});

it('indexes audit findings by run and vulnerability, and vulnerabilities by score', function () {
    $indexNames = fn (string $table): array => array_column(Schema::getIndexes($table), 'name');

    expect($indexNames('voight_audit_findings'))->toContain('voight_audit_findings_run_vulnerability_index')
        ->and($indexNames('voight_vulnerabilities'))->toContain('voight_vulnerabilities_score_index');
});

it('keeps every index and foreign key name within MySQL\'s 64 characters', function () {
    $tooLong = collect(Schema::getTableListing())
        ->map(fn (string $table): string => str($table)->afterLast('.')->toString())
        ->filter(fn (string $table): bool => str_starts_with($table, 'voight_'))
        ->flatMap(fn (string $table): array => [
            ...array_column(Schema::getIndexes($table), 'name'),
            ...array_filter(array_column(Schema::getForeignKeys($table), 'name')),
        ])
        ->filter(fn (string $name): bool => strlen($name) > 64)
        ->values()
        ->all();

    expect($tooLong)->toBe([]);
});
