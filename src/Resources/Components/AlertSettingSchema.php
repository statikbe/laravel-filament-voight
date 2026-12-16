<?php

namespace Statikbe\FilamentVoight\Resources\Components;

use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Arr;
use Statikbe\FilamentVoight\Enums\AlertChannel;
use Statikbe\FilamentVoight\Enums\AlertFrequency;
use Statikbe\FilamentVoight\Enums\PackageType;
use Statikbe\FilamentVoight\Enums\Severity;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Models\AlertSetting;
use Statikbe\FilamentVoight\Models\Team;

/**
 * The alert setting form and table columns, shared by the project alert
 * settings and the new-vulnerability alert settings.
 */
class AlertSettingSchema
{
    /**
     * @param  bool  $withFrequency  false for alerts that are always sent immediately
     * @return array<int, Component>
     */
    public static function formComponents(bool $withFrequency = true): array
    {
        $allPackageTypes = array_column(PackageType::cases(), 'value');

        return [
            Select::make('channel')
                ->label(voightTrans('models.alert_setting.fields.channel'))
                ->options(AlertChannel::options())
                ->required()
                ->live(),
            Select::make('severity_threshold')
                ->label(voightTrans('models.alert_setting.fields.severity_threshold'))
                ->options(Arr::except(Severity::options(), Severity::None->value))
                ->helperText(voightTrans('models.alert_setting.severity_threshold_help'))
                ->formatStateUsing(fn (mixed $state): ?string => $state === null ? null : Severity::fromScore((float) $state)->value)
                ->dehydrateStateUsing(fn (string $state): float => Severity::from($state)->minimumScore())
                ->required(),
            CheckboxList::make('package_types')
                ->label(voightTrans('models.alert_setting.fields.package_types'))
                ->options(PackageType::options())
                ->helperText(voightTrans('models.alert_setting.package_types_help'))
                ->default($allPackageTypes)
                ->formatStateUsing(fn (?array $state): array => filled($state) ? $state : $allPackageTypes)
                ->required(),
            Select::make('frequency')
                ->label(voightTrans('models.alert_setting.fields.frequency'))
                ->options(AlertFrequency::options())
                ->required()
                ->visible($withFrequency),
            TextInput::make('slack_channel')
                ->label(voightTrans('models.alert_setting.fields.slack_channel'))
                ->placeholder(fn (): ?string => FilamentVoight::config()->getSlackDefaultChannel()
                    ?? config('services.slack.notifications.channel'))
                ->maxLength(255)
                ->visible(fn (callable $get): bool => $get('channel') === AlertChannel::Slack->value),
            Select::make('recipient_users')
                ->label(voightTrans('models.alert_setting.fields.recipient_users'))
                ->options(fn (): array => FilamentVoight::config()->getUserModel()::query()
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all())
                ->multiple()
                ->searchable()
                ->dehydrated(false)
                ->visible(fn (callable $get): bool => $get('channel') === AlertChannel::Email->value)
                ->loadStateFromRelationshipsUsing(static function (Select $component): void {
                    self::fillRecipientState($component, self::userMorphAlias());
                })
                ->saveRelationshipsUsing(static function (Select $component): void {
                    self::syncRecipientState($component, self::userMorphAlias());
                }),
            Select::make('recipient_teams')
                ->label(voightTrans('models.alert_setting.fields.recipient_teams'))
                ->options(fn (): array => TeamOption::options())
                ->allowHtml()
                ->multiple()
                ->searchable()
                ->dehydrated(false)
                ->visible(fn (callable $get): bool => $get('channel') === AlertChannel::Email->value)
                ->loadStateFromRelationshipsUsing(static function (Select $component): void {
                    self::fillRecipientState($component, self::teamMorphAlias());
                })
                ->saveRelationshipsUsing(static function (Select $component): void {
                    self::syncRecipientState($component, self::teamMorphAlias());
                }),
            Toggle::make('is_enabled')
                ->label(voightTrans('models.alert_setting.fields.is_enabled'))
                ->default(true),
        ];
    }

    /**
     * @return array<int, Column>
     */
    public static function tableColumns(bool $withFrequency = true): array
    {
        return [
            TextColumn::make('channel')
                ->label(voightTrans('models.alert_setting.fields.channel'))
                ->formatStateUsing(fn (AlertChannel $state): string => $state->label()),
            TextColumn::make('severity_threshold')
                ->label(voightTrans('models.alert_setting.fields.severity_threshold'))
                ->state(fn (AlertSetting $record): Severity => Severity::fromScore((float) $record->severity_threshold))
                ->badge()
                ->sortable(),
            TextColumn::make('package_types')
                ->label(voightTrans('models.alert_setting.fields.package_types'))
                ->state(fn (AlertSetting $record): array => $record->selectedPackageTypes())
                ->badge(),
            TextColumn::make('frequency')
                ->label(voightTrans('models.alert_setting.fields.frequency'))
                ->formatStateUsing(fn (AlertFrequency $state): string => $state->label())
                ->visible($withFrequency),
            TextColumn::make('slack_channel')
                ->label(voightTrans('models.alert_setting.fields.slack_channel'))
                ->placeholder('—'),
            TextColumn::make('recipients_count')
                ->label(voightTrans('models.alert_setting.fields.recipients'))
                ->counts('recipients'),
            TextColumn::make('last_sent_at')
                ->label(voightTrans('models.alert_setting.fields.last_sent_at'))
                ->dateTime()
                ->sortable()
                ->placeholder('—'),
            IconColumn::make('is_enabled')
                ->label(voightTrans('models.alert_setting.fields.is_enabled'))
                ->boolean(),
        ];
    }

    private static function fillRecipientState(Select $component, string $morphAlias): void
    {
        /** @var AlertSetting $setting */
        $setting = $component->getRecord();

        $component->state(
            $setting->recipients()
                ->where('recipient_type', $morphAlias)
                ->pluck('recipient_id')
                ->all(),
        );
    }

    private static function syncRecipientState(Select $component, string $morphAlias): void
    {
        /** @var AlertSetting $setting */
        $setting = $component->getRecord();

        /** @var array<int, string> $recipientIds */
        $recipientIds = array_map(strval(...), (array) $component->getState());

        $setting->recipients()
            ->where('recipient_type', $morphAlias)
            ->whereNotIn('recipient_id', $recipientIds)
            ->delete();

        foreach ($recipientIds as $recipientId) {
            $setting->recipients()->firstOrCreate([
                'recipient_type' => $morphAlias,
                'recipient_id' => $recipientId,
            ]);
        }
    }

    private static function userMorphAlias(): string
    {
        return (new (FilamentVoight::config()->getUserModel()))->getMorphClass();
    }

    private static function teamMorphAlias(): string
    {
        return (new Team)->getMorphClass();
    }
}
