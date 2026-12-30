<?php

namespace Statikbe\FilamentVoight\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Statikbe\FilamentVoight\Enums\Severity;
use Statikbe\FilamentVoight\Resources\Components\InstalledVersionRangeOperator;

/**
 * A board's criteria: a package filter, or one vulnerability.
 *
 * Reads the package filter out of a table's query builder state, in the settings shape of ProjectPackageOperator,
 * so a board can re-check it later. Null means the filter does not map to one set of criteria.
 *
 * @phpstan-type PackageCriteria array{package_id: list<string>, severities: list<string>, min_operator: string, min_version: string|null, max_operator: string, max_version: string|null}
 * @phpstan-type VulnerabilityCriteria array{vulnerability_id: string}
 * @phpstan-type Criteria PackageCriteria|VulnerabilityCriteria
 */
class BoardCriteria
{
    /**
     * @param  array<string, mixed>|null  $filterState  State of a projects table's query builder.
     * @return PackageCriteria|null
     */
    public static function fromProjectFilters(?array $filterState): ?array
    {
        $rules = $filterState['rules'] ?? [];

        if (self::countRules($rules, 'installed_package') !== 1) {
            return null;
        }

        $settings = self::topLevelSettings($rules, 'installed_package', 'installed');

        return $settings === null ? null : self::normalize(Arr::wrap($settings['package_id'] ?? []), $settings);
    }

    /**
     * @param  array<string, mixed>|null  $filterState  State of an installations table's query builder.
     * @return PackageCriteria|null
     */
    public static function fromInstallationFilters(string $packageId, ?array $filterState): ?array
    {
        $rules = $filterState['rules'] ?? [];
        $settings = match (self::countRules($rules, 'installed_version')) {
            0 => [],
            1 => self::topLevelSettings($rules, 'installed_version', 'inRange'),
            default => null,
        };

        return $settings === null ? null : self::normalize([$packageId], $settings);
    }

    /**
     * Counts the rules of a type at any depth, so one inside an "or" group is noticed.
     *
     * @param  array<string, mixed>  $rules
     */
    private static function countRules(array $rules, string $type): int
    {
        return collect(Arr::dot($rules))
            ->filter(fn (mixed $value, string $key): bool => $value === $type && Str::endsWith($key, '.type'))
            ->count();
    }

    /**
     * Null when the rule sits in an "or" group or uses another operator, such as the inverse.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>|null
     */
    private static function topLevelSettings(array $rules, string $type, string $operator): ?array
    {
        $rule = Arr::first($rules, fn (array $rule): bool => ($rule['type'] ?? null) === $type);

        return ($rule['data']['operator'] ?? null) === $operator ? ($rule['data']['settings'] ?? []) : null;
    }

    /**
     * The table skips a rule it cannot validate, so invalid settings give no criteria either.
     *
     * @param  array<mixed>  $packageIds
     * @param  array<string, mixed>  $settings
     * @return PackageCriteria|null
     */
    private static function normalize(array $packageIds, array $settings): ?array
    {
        $packageIds = array_values(array_filter($packageIds, is_string(...)));
        $severities = array_map(fn (mixed $value): ?Severity => Severity::tryFrom((string) $value), array_values(Arr::wrap($settings['severities'] ?? [])));
        $versions = [
            'min_version' => filled($settings['min_version'] ?? null) ? (string) $settings['min_version'] : null,
            'max_version' => filled($settings['max_version'] ?? null) ? (string) $settings['max_version'] : null,
        ];

        $hasInvalidVersion = collect($versions)->contains(fn (?string $version): bool => $version !== null && ! InstalledVersionRangeOperator::isValidVersion($version));

        if ($packageIds === [] || in_array(null, $severities, true) || $hasInvalidVersion) {
            return null;
        }

        return [
            'package_id' => $packageIds,
            'severities' => array_column($severities, 'value'),
            'min_operator' => ($settings['min_operator'] ?? null) === '>=' ? '>=' : '>',
            'min_version' => $versions['min_version'],
            'max_operator' => ($settings['max_operator'] ?? null) === '<=' ? '<=' : '<',
            'max_version' => $versions['max_version'],
        ];
    }
}
