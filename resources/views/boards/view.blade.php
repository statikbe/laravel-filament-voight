@php
    use Statikbe\FilamentVoight\Enums\BoardColumn;
    use Statikbe\FilamentVoight\Enums\VoightIcon;
    use Statikbe\FilamentVoight\Resources\AuditRunResource;
    use Statikbe\FilamentVoight\Resources\Components\TagOptions;
    use Statikbe\FilamentVoight\Resources\ProjectResource;

    /** @var \Illuminate\Support\Collection<string, \Illuminate\Database\Eloquent\Collection<int, \Statikbe\FilamentVoight\Models\Project>> $cards */
    /** @var list<int>|null $affectedProjectIds */
    /** @var list<int|string>|null $affectedInstallIds */
    /** @var array<string, string> $columns */
    /** @var bool $canMove */
    /** @var \Illuminate\Support\Collection<int, int> $commentCounts */
    /** @var bool $showsPackageNames */
    /** @var \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Collection<int, \Statikbe\FilamentVoight\Models\BoardCardMove>> $moves */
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

    {{-- Wraps instead of scrolling, so the card menus are not clipped. --}}
    <div class="grid items-start gap-3 md:grid-cols-[repeat(auto-fit,minmax(14rem,1fr))]">
        @foreach ($columns as $column => $columnLabel)
            @php $columnCards = $cards->get($column, collect()); @endphp
            <section
                wire:key="board-column-{{ $column }}"
                aria-label="{{ $columnLabel }}"
                class="rounded-lg bg-gray-100 p-2 dark:bg-white/5"
            >
                <h2 class="flex items-baseline justify-between px-1 pb-2 text-xs font-medium text-gray-700 dark:text-gray-300">
                    {{ $columnLabel }}
                    <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $columnCards->count() }}</span>
                </h2>

                <div
                    class="flex min-h-10 flex-col gap-2 {{ $columnCards->isEmpty() ? 'rounded-md border border-dashed border-gray-300 dark:border-white/10' : '' }}"
                    data-column="{{ $column }}"
                    @if ($canMove)
                        x-sortable
                        x-sortable-group="board"
                        x-on:end.stop="
                            if ($event.from !== $event.to || $event.oldDraggableIndex !== $event.newDraggableIndex) {
                                $wire.moveCard(Number($event.item.getAttribute('x-sortable-item')), $event.to.dataset.column, $event.newDraggableIndex)
                            }
                        "
                    @endif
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
                            class="rounded-md bg-white p-3 text-xs shadow-xs ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 {{ $canMove ? 'cursor-grab' : '' }}"
                            @if ($canMove)
                                x-sortable-item="{{ $project->id }}"
                                x-sortable-handle
                            @endif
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

                                @php $commentCount = (int) $commentCounts->get($project->id, 0); @endphp
                                <x-filament::icon-button
                                    :icon="VoightIcon::ActionCardComments->resolve()"
                                    :label="voightTrans('models.board.comments.button', ['project' => $projectName, 'count' => $commentCount])"
                                    :badge="$commentCount ?: null"
                                    color="gray"
                                    size="xs"
                                    wire:click="mountAction('comments', { project: {{ $project->id }} })"
                                />

                                {{-- The keyboard and touch alternative for dragging. --}}
                                @if ($canMove)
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
                                            @foreach ($columns as $target => $targetLabel)
                                                @continue($target === $column)
                                                <x-filament::dropdown.list.item
                                                    x-on:click="close"
                                                    wire:click="moveCard({{ $project->id }}, '{{ $target }}', {{ $cards->get($target)?->count() ?? 0 }})"
                                                >
                                                    {{ voightTrans('models.board.actions.move_to', ['column' => $targetLabel]) }}
                                                </x-filament::dropdown.list.item>
                                            @endforeach
                                        </x-filament::dropdown.list>
                                    </x-filament::dropdown>
                                @endif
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

                                @if ($project->tags->isNotEmpty())
                                    <ul class="mt-2 flex flex-wrap gap-1">
                                        @foreach (TagOptions::labels($project) as $tagLabel)
                                            <li><x-filament::badge color="gray" size="xs">{{ $tagLabel }}</x-filament::badge></li>
                                        @endforeach
                                    </ul>
                                @endif

                                @if ($moves->has($project->id))
                                    {{-- Open or closed is up to the browser, so a refresh must not reset it. --}}
                                    <details wire:ignore.self class="mt-2 text-gray-500 dark:text-gray-400">
                                        <summary class="cursor-pointer">{{ voightTrans('models.board.history.label') }}</summary>
                                        <ol class="mt-1 space-y-1">
                                            @foreach ($moves->get($project->id)->take(5) as $move)
                                                <li>
                                                    {{ voightTrans('models.board.history.move', ['from' => $this->getRecord()->columnLabel($move->from_column), 'to' => $this->getRecord()->columnLabel($move->to_column)]) }}
                                                    ·
                                                    @if ($move->is_automatic && $move->audit_run_id !== null && AuditRunResource::canViewAny())
                                                        <a class="underline" href="{{ AuditRunResource::getUrl('view', ['record' => $move->audit_run_id]) }}">{{ $move->actorName() }}</a>
                                                    @else
                                                        {{ $move->actorName() }}
                                                    @endif
                                                    ·
                                                    <time datetime="{{ $move->created_at?->toIso8601String() }}">{{ $move->created_at?->format('Y-m-d H:i') }}</time>
                                                </li>
                                            @endforeach
                                        </ol>
                                    </details>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
</x-filament-panels::page>
