@php
    use Statikbe\FilamentVoight\Enums\BoardColumn;
    use Statikbe\FilamentVoight\Enums\VoightIcon;
    use Statikbe\FilamentVoight\Resources\ProjectResource;

    /** @var \Illuminate\Support\Collection<string, \Illuminate\Database\Eloquent\Collection<int, \Statikbe\FilamentVoight\Models\Project>> $cards */
    /** @var list<int>|null $affectedProjectIds */
    /** @var list<int|string>|null $affectedInstallIds */
    /** @var bool $isArchived */
    /** @var bool $showsPackageNames */
@endphp
<x-filament-panels::page>
    @php $total = $cards->sum(fn ($columnCards): int => $columnCards->count()); @endphp
    <p class="-mb-4 text-sm text-gray-500 dark:text-gray-400">
        @if ($affectedProjectIds === null)
            {{ voightTrans('models.board.progress', ['done' => $cards->get(BoardColumn::Done->value)?->count() ?? 0, 'total' => $total]) }}
        @else
            {{ voightTrans('models.board.fixed_summary', ['fixed' => $cards->flatten()->whereNotIn('id', $affectedProjectIds)->count(), 'total' => $total]) }}
        @endif
    </p>

    <div class="grid items-start gap-3 md:grid-cols-3">
        @foreach (BoardColumn::cases() as $column)
            @php $columnCards = $cards->get($column->value, collect()); @endphp
            <section
                wire:key="board-column-{{ $column->value }}"
                aria-label="{{ $column->label() }}"
                class="rounded-lg bg-gray-100 p-2 dark:bg-white/5"
            >
                <h2 class="flex items-baseline justify-between px-1 pb-2 text-xs font-medium text-gray-700 dark:text-gray-300">
                    {{ $column->label() }}
                    <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $columnCards->count() }}</span>
                </h2>

                <div
                    class="flex min-h-10 flex-col gap-2 {{ $columnCards->isEmpty() ? 'rounded-md border border-dashed border-gray-300 dark:border-white/10' : '' }}"
                    data-column="{{ $column->value }}"
                    @unless ($isArchived)
                        x-sortable
                        x-sortable-group="board"
                        x-on:end.stop="
                            if ($event.from !== $event.to || $event.oldDraggableIndex !== $event.newDraggableIndex) {
                                $wire.moveCard(Number($event.item.getAttribute('x-sortable-item')), $event.to.dataset.column, $event.newDraggableIndex)
                            }
                        "
                    @endunless
                >
                    @foreach ($columnCards as $project)
                        @php
                            $projectName = $project->name ?: $project->project_code;
                            $isAffected = $affectedProjectIds === null ? null : in_array($project->id, $affectedProjectIds, true);
                            $installs = $project->environments
                                ->flatMap(fn ($environment) => $environment->environmentPackages->map(fn ($installed): array => [
                                    'environment' => $environment->name,
                                    'package' => $installed->package->name,
                                    'version' => $installed->version,
                                    'sort' => $installed->version_sort,
                                    'isDirect' => $installed->is_direct,
                                    'isFixed' => $affectedInstallIds !== null && ! in_array($installed->id, $affectedInstallIds),
                                ]));
                            $isAllTransitive = $installs->isNotEmpty() && ! $installs->contains('isDirect', true);
                            $isMixedTransitive = ! $isAllTransitive && $installs->contains('isDirect', false);
                        @endphp
                        <article
                            wire:key="board-card-{{ $project->id }}"
                            data-board-card="{{ $project->id }}"
                            class="rounded-md bg-white p-3 text-xs shadow-xs ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 {{ $isArchived ? '' : 'cursor-grab' }}"
                            @unless ($isArchived)
                                x-sortable-item="{{ $project->id }}"
                                x-sortable-handle
                            @endunless
                        >
                            <div class="flex items-center gap-2">
                                {{-- Filled or hollow, so the status does not rely on colour alone. --}}
                                @if ($isAffected !== null)
                                    @php $status = voightTrans($isAffected ? 'models.board.status.affected' : 'models.board.status.fixed'); @endphp
                                    <span
                                        title="{{ $status }}"
                                        class="size-2 shrink-0 rounded-full {{ $isAffected ? 'bg-danger-500' : 'border-2 border-success-500' }}"
                                    >
                                        <span class="sr-only">{{ $status }}</span>
                                    </span>
                                @endif

                                <div class="min-w-0 flex-1 truncate" title="{{ $projectName }}">
                                    @if (ProjectResource::canView($project))
                                        <x-filament::link size="sm" :href="ProjectResource::getUrl('view', ['record' => $project])">{{ $projectName }}</x-filament::link>
                                    @else
                                        <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $projectName }}</span>
                                    @endif
                                </div>

                                {{-- The keyboard and touch alternative for dragging. --}}
                                @unless ($isArchived)
                                    <x-filament::dropdown placement="bottom-end" width="xs" wire:key="board-card-menu-{{ $project->id }}">
                                        <x-slot name="trigger">
                                            <x-filament::icon-button
                                                :icon="VoightIcon::ActionMoveCard->resolve()"
                                                :label="voightTrans('models.board.actions.move', ['project' => $projectName])"
                                                color="gray"
                                                size="xs"
                                            />
                                        </x-slot>

                                        <x-filament::dropdown.list>
                                            @foreach (BoardColumn::cases() as $target)
                                                @continue($target === $column)
                                                <x-filament::dropdown.list.item
                                                    x-on:click="close"
                                                    wire:click="moveCard({{ $project->id }}, '{{ $target->value }}', {{ $cards->get($target->value)?->count() ?? 0 }})"
                                                >
                                                    {{ voightTrans('models.board.actions.move_to', ['column' => $target->label()]) }}
                                                </x-filament::dropdown.list.item>
                                            @endforeach
                                        </x-filament::dropdown.list>
                                    </x-filament::dropdown>
                                @endunless
                            </div>

                            <div class="{{ $isAffected === null ? '' : 'ps-4' }}">
                                @if ($project->customer || $project->team)
                                    @php $owners = collect([$project->customer?->name, $project->team?->name])->filter()->implode(' · '); @endphp
                                    <p class="mt-0.5 truncate text-gray-500 dark:text-gray-400" title="{{ $owners }}">{{ $owners }}</p>
                                @endif

                                @foreach ($installs->sortBy('sort')->groupBy('package') as $package => $packageInstalls)
                                    @if ($showsPackageNames)
                                        <p class="mt-3 font-medium text-gray-700 dark:text-gray-300">{{ $package }}</p>
                                    @endif

                                    <dl class="{{ $showsPackageNames ? 'mt-1' : 'mt-3' }} grid grid-cols-[minmax(4rem,max-content)_1fr] gap-x-3 gap-y-1.5">
                                        @foreach ($packageInstalls->groupBy('version') as $version => $versionInstalls)
                                            @php $isFixed = ! $versionInstalls->contains('isFixed', false); @endphp
                                            <dt class="font-mono {{ $isFixed ? 'text-gray-500 dark:text-gray-400' : 'font-semibold text-gray-950 dark:text-white' }}">
                                                {{ $version }}
                                                @if ($isFixed)
                                                    <span class="sr-only">{{ voightTrans('models.board.status.fixed') }}</span>
                                                @endif
                                            </dt>
                                            <dd class="text-gray-500 dark:text-gray-400">
                                                @foreach ($versionInstalls->groupBy('environment') as $environmentName => $environmentInstalls)
                                                    <span class="whitespace-nowrap">{{ $environmentName }}@if ($isMixedTransitive && ! $environmentInstalls->contains('isDirect', true))<span aria-hidden="true">*</span><span class="sr-only"> ({{ voightTrans('models.board.transitive') }})</span>@endif</span>@unless ($loop->last) · @endunless
                                                @endforeach
                                            </dd>
                                        @endforeach
                                    </dl>
                                @endforeach

                                @if ($isAllTransitive || $isMixedTransitive)
                                    <p class="mt-2 text-gray-500 dark:text-gray-400">
                                        @if ($isMixedTransitive)
                                            <span aria-hidden="true">*</span>
                                        @endif
                                        {{ voightTrans('models.board.transitive') }}
                                    </p>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
</x-filament-panels::page>
