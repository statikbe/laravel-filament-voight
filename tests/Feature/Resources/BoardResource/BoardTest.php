<?php

use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentVoight\Enums\BoardColumn;
use Statikbe\FilamentVoight\Enums\Severity;
use Statikbe\FilamentVoight\Models\AuditRun;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Models\BoardCardComment;
use Statikbe\FilamentVoight\Models\Environment;
use Statikbe\FilamentVoight\Models\EnvironmentPackage;
use Statikbe\FilamentVoight\Models\Package;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Models\Tag;
use Statikbe\FilamentVoight\Models\TagType;
use Statikbe\FilamentVoight\Models\Vulnerability;
use Statikbe\FilamentVoight\Models\VulnerablePackageRange;
use Statikbe\FilamentVoight\Resources\AuditRunResource;
use Statikbe\FilamentVoight\Resources\BoardResource;
use Statikbe\FilamentVoight\Resources\BoardResource\Pages\ListBoards;
use Statikbe\FilamentVoight\Resources\BoardResource\Pages\ViewBoard;
use Statikbe\FilamentVoight\Services\BoardService;

beforeEach(function () {
    $this->owner = mcpUser();
    $this->member = mcpUser();
    $this->outsider = mcpUser();
    $this->projects = collect(['A', 'B', 'C'])->map(fn (string $name): Project => Project::factory()->create(['name' => $name]));
    $this->board = app(BoardService::class)->create($this->owner, 'Upgrade', $this->projects->pluck('id')->all(), [$this->member->id]);
    $this->actingAs($this->owner);
});

function boardPage(Board $board): Testable
{
    return Livewire::test(ViewBoard::class, ['record' => $board->id]);
}

/**
 * Project names per column, in card order.
 *
 * @return array<string, list<string>>
 */
function boardLayout(Board $board): array
{
    return $board->projects()->orderByPivot('position')->get()
        ->groupBy('pivot.column')
        ->map(fn ($cards): array => $cards->pluck('name')->all())
        ->sortKeys()
        ->all();
}

it('shows the cards to the owner and the members', function () {
    foreach ([$this->owner, $this->member] as $user) {
        $this->actingAs($user);

        boardPage($this->board)->assertOk()->assertSeeInOrder(['A', 'B', 'C']);
    }
});

it('moves a card to another column, also at the same index', function () {
    $this->actingAs($this->member);

    boardPage($this->board)
        ->call('moveCard', $this->projects[0]->id, BoardColumn::InProgress->value, 0)
        ->assertOk();

    expect(boardLayout($this->board))->toBe([
        BoardColumn::InProgress->value => ['A'],
        BoardColumn::ToDo->value => ['B', 'C'],
    ]);
});

it('reorders cards in a column', function (int $card, int $index, array $order) {
    boardPage($this->board)->call('moveCard', $this->projects[$card]->id, BoardColumn::ToDo->value, $index);

    expect(boardLayout($this->board))->toBe([BoardColumn::ToDo->value => $order]);
})->with([
    'down one' => [0, 1, ['B', 'A', 'C']],
    'to the end' => [0, 2, ['B', 'C', 'A']],
    'to the top' => [2, 0, ['C', 'A', 'B']],
    'past the end' => [1, 99, ['A', 'C', 'B']],
]);

it('inserts a card between the cards of another column', function () {
    $page = boardPage($this->board);
    $page->call('moveCard', $this->projects[0]->id, BoardColumn::Done->value, 0);
    $page->call('moveCard', $this->projects[1]->id, BoardColumn::Done->value, 1);
    $page->call('moveCard', $this->projects[2]->id, BoardColumn::Done->value, 1);

    expect(boardLayout($this->board))->toBe([BoardColumn::Done->value => ['A', 'C', 'B']]);
});

it('refuses an unknown column and a project that is not on the board', function () {
    $foreign = Project::factory()->create();

    boardPage($this->board)
        ->call('moveCard', $this->projects[0]->id, 'blocked', 0)
        ->assertNotified(voightTrans('models.board.notifications.column_removed'));
    expect(fn () => boardPage($this->board)->call('moveCard', $foreign->id, BoardColumn::Done->value, 0))->toThrow(ModelNotFoundException::class);

    expect(boardLayout($this->board))->toBe([BoardColumn::ToDo->value => ['A', 'B', 'C']])
        ->and(DB::table('voight_board_project')->where('project_id', $foreign->id)->exists())->toBeFalse();
});

it('shows every board read-only to other panel users', function () {
    // Outside "local", Filament refuses every user without a canAccessPanel() method before the page runs.
    config(['app.env' => 'local']);
    $this->actingAs($this->outsider)->get(BoardResource::getUrl('view', ['record' => $this->board]))->assertOk();
    Livewire::test(ListBoards::class)->assertCanSeeTableRecords([$this->board]);

    boardPage($this->board)
        ->assertSeeInOrder(['A', 'B', 'C'])
        ->assertDontSeeHtml('x-sortable')
        ->assertDontSeeHtml('moveCard(')
        ->assertActionHidden(EditAction::class)
        ->assertActionHidden('columns')
        ->assertActionHidden('archive')
        ->assertActionHidden(DeleteAction::class)
        ->call('moveCard', $this->projects[0]->id, BoardColumn::Done->value, 0)
        ->assertForbidden();

    expect(boardLayout($this->board))->toBe([BoardColumn::ToDo->value => ['A', 'B', 'C']]);
});

it('stops a removed member on the next request of an open page', function () {
    $this->actingAs($this->member);
    $page = boardPage($this->board);
    $this->board->members()->detach($this->member);

    $page->call('moveCard', $this->projects[0]->id, BoardColumn::Done->value, 0)->assertForbidden();

    expect(boardLayout($this->board))->toBe([BoardColumn::ToDo->value => ['A', 'B', 'C']]);
});

it('gives members no owner actions', function () {
    $this->actingAs($this->member);

    boardPage($this->board)
        ->assertActionHidden(EditAction::class)
        ->assertActionHidden('columns')
        ->assertActionHidden('archive')
        ->assertActionHidden(DeleteAction::class);

    $this->board->update(['archived_at' => now()]);
    boardPage($this->board)->assertActionHidden('restore');
});

it('lets the owner rename and share the board', function () {
    boardPage($this->board)
        ->mountAction(EditAction::class)
        ->assertSchemaStateSet(['name' => 'Upgrade', 'members' => [$this->member->id]])
        ->fillForm(['name' => 'Renamed', 'members' => [$this->outsider->id]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($this->board->refresh()->name)->toBe('Renamed')
        ->and($this->board->members->modelKeys())->toBe([$this->outsider->id]);
});

it('offers only panel users as new members and keeps members who lost access', function () {
    $blocked = mcpUser();
    $blocked->update(['name' => 'Aaa Blocked', 'email' => 'blocked@blocked.test']);
    // More blocked users than the result limit, sorted before every allowed one.
    foreach (range(1, 50) as $number) {
        mcpUser()->update(['name' => "Aaa {$number}", 'email' => "{$number}@blocked.test"]);
    }
    $this->member->update(['email' => 'member@blocked.test']);

    $page = boardPage($this->board)->mountAction(EditAction::class);
    $members = $page->instance()->getSchema('mountedActionSchema0')->getComponent('members');

    expect(array_keys($members->getSearchResults('')))->toEqualCanonicalizing([$this->outsider->id]);

    $page->fillForm(['name' => 'Renamed', 'members' => [$this->member->id, $blocked->id]])
        ->callMountedAction()
        ->assertHasFormErrors(['members.1']);

    // fillForm() merges arrays by index, so replace the whole list.
    $page->set('mountedActions.0.data.members', [$this->member->id])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($this->board->refresh()->name)->toBe('Renamed')
        ->and($this->board->members->modelKeys())->toBe([$this->member->id]);
});

it('makes an archived board read-only until it is restored', function () {
    $page = boardPage($this->board)
        ->callAction('archive')
        ->assertSee(voightTrans('models.board.archived'))
        ->assertDontSeeHtml('x-sortable')
        ->assertDontSeeHtml('moveCard(')
        ->assertActionHidden(EditAction::class)
        ->assertActionHidden('columns')
        ->call('moveCard', $this->projects[0]->id, BoardColumn::Done->value, 0)
        ->assertNotified(voightTrans('models.board.notifications.archived'));

    expect(boardLayout($this->board))->toBe([BoardColumn::ToDo->value => ['A', 'B', 'C']]);

    $page->callAction('restore')->call('moveCard', $this->projects[0]->id, BoardColumn::Done->value, 0);

    expect(boardLayout($this->board))->toHaveKey(BoardColumn::Done->value, ['A']);
});

it('deletes a board with its cards but keeps the projects', function () {
    boardPage($this->board)->callAction(DeleteAction::class)->assertRedirect(BoardResource::getUrl());

    expect(Board::query()->count())->toBe(0)
        ->and(DB::table('voight_board_project')->count())->toBe(0)
        ->and(DB::table('voight_board_user')->count())->toBe(0)
        ->and(Project::query()->count())->toBe(3);
});

it('lists all boards, split in active and archived', function () {
    $archived = Board::factory()->archived()->create(['created_by' => $this->outsider->id]);
    $foreign = Board::factory()->create(['created_by' => $this->outsider->id]);

    Livewire::test(ListBoards::class)
        ->assertCanSeeTableRecords([$this->board, $foreign])
        ->assertCanNotSeeTableRecords([$archived])
        ->assertSee('0 of 3 done')
        ->set('activeTab', 'archived')
        ->assertCanSeeTableRecords([$archived])
        ->assertCanNotSeeTableRecords([$this->board, $foreign]);
});

it('marks a project fixed only when no environment matches the criteria anymore', function () {
    $package = Package::factory()->create();
    [$affected, $fixed, $removed] = $this->projects;
    $install = fn (Project $project, string $environment, string $version): EnvironmentPackage => EnvironmentPackage::factory()
        ->for(Environment::factory()->for($project)->create(['name' => $environment]))
        ->for($package)
        ->create(['version' => $version]);
    $install($affected, 'production', '1.0.0');
    $install($affected, 'staging', '2.0.0');
    $install($fixed, 'production', '2.0.0');
    $this->board->update(['criteria' => ['package_id' => [$package->id], 'severities' => [], 'min_operator' => '>', 'min_version' => null, 'max_operator' => '<', 'max_version' => '2.0.0']]);

    expect($this->board->affectedProjectIds())->toBe([$affected->id]);

    boardPage($this->board)
        ->assertSeeInOrder([voightTrans('models.board.status.affected'), 'A', '1.0.0', 'production', '2.0.0', voightTrans('models.board.status.fixed'), 'staging'])
        ->assertSeeInOrder([voightTrans('models.board.status.fixed'), 'B', '2.0.0', 'production'])
        ->assertSee($this->board->criteriaSummary())
        ->assertSee('2 of 3 fixed');

    EnvironmentPackage::query()->where('version', '1.0.0')->update(['version' => '2.0.1', 'version_sort' => EnvironmentPackage::query()->where('version', '2.0.0')->value('version_sort')]);

    boardPage($this->board)->assertDontSee(voightTrans('models.board.status.affected'));
});

it('lists each version once and marks transitive installs once per card', function () {
    $package = Package::factory()->create();
    foreach (['acceptance', 'production', 'test'] as $name) {
        EnvironmentPackage::factory()
            ->for(Environment::factory()->for($this->projects[0])->create(['name' => $name]))
            ->for($package)
            ->create(['version' => '3.8.12', 'is_direct' => false]);
    }
    $this->board->update(['criteria' => ['package_id' => [$package->id], 'severities' => [], 'min_operator' => '>', 'min_version' => null, 'max_operator' => '<', 'max_version' => '4.0.0']]);
    $mentions = fn (string $needle): int => substr_count(boardPage($this->board)->html(), $needle);

    boardPage($this->board)->assertSeeInOrder(['3.8.12', 'acceptance', 'production', 'test', voightTrans('models.board.transitive')]);
    expect($mentions('3.8.12'))->toBe(1)
        ->and($mentions(voightTrans('models.board.transitive')))->toBe(1);

    EnvironmentPackage::query()->whereRelation('environment', 'name', 'test')->update(['is_direct' => true]);

    // Mixed: the two transitive environments are marked, plus the legend.
    expect($mentions(voightTrans('models.board.transitive')))->toBe(3);
});

it('follows the severities of the criteria', function () {
    $environments = $this->projects->map(fn (Project $project): Environment => Environment::factory()->for($project)->create());
    mcpFinding($environments[0], Vulnerability::factory()->critical()->create());
    mcpFinding($environments[1], Vulnerability::factory()->low()->create());
    $this->board->update(['criteria' => ['package_id' => [Package::query()->sole()->id], 'severities' => [Severity::Critical->value], 'min_operator' => '>', 'min_version' => null, 'max_operator' => '<', 'max_version' => null]]);

    expect($this->board->affectedProjectIds())->toBe([$this->projects[0]->id]);
});

it('shows the installed versions of the packages a vulnerability covers', function () {
    $vulnerability = Vulnerability::factory()->create();
    [$affected, $patched] = $this->projects;
    mcpFinding($environment = Environment::factory()->for($affected)->create(['name' => 'production']), $vulnerability, version: '1.0.0');
    mcpFinding(Environment::factory()->for($patched)->create(['name' => 'acceptance']), Vulnerability::factory()->create(), package: 'unrelated', version: '7.7.7');
    $package = Package::query()->where('name', 'lodash')->sole();
    VulnerablePackageRange::factory()->for($vulnerability)->for($package)->create();
    $fixed = EnvironmentPackage::factory()
        ->for(Environment::factory()->for($patched)->create(['name' => 'staging']))
        ->for($package)
        ->create(['version' => '2.0.0']);
    $this->board->update(['criteria' => ['vulnerability_id' => $vulnerability->id]]);

    expect($this->board->packageIds())->toBe([$package->id])
        ->and($this->board->affectedInstallIds())->toBe([EnvironmentPackage::query()->where(['environment_id' => $environment->id, 'package_id' => $package->id])->value('id')])
        ->not->toContain($fixed->id);

    boardPage($this->board)
        ->assertSeeInOrder(['A', '1.0.0', 'production', 'B', '2.0.0', voightTrans('models.board.status.fixed'), 'staging'])
        ->assertDontSee('7.7.7');
});

it('shows no badge without criteria', function () {
    boardPage($this->board)
        ->assertDontSee(voightTrans('models.board.status.affected'))
        ->assertDontSee(voightTrans('models.board.status.fixed'));
});

function commentsOn(Project $project): TestAction
{
    return TestAction::make('comments')->arguments(['project' => $project->id]);
}

it('lets the owner and the members comment, and everyone read', function () {
    $this->actingAs($this->member);

    boardPage($this->board)
        ->callAction(commentsOn($this->projects[0]), ['body' => "First line\n<b>second</b>"])
        ->assertHasNoFormErrors()
        ->assertSee(voightTrans('models.board.comments.button', ['project' => 'A', 'count' => 1]));

    expect($this->board->cardComments()->sole())
        ->user_id->toBe($this->member->id)
        ->project_id->toBe($this->projects[0]->id);

    $this->actingAs($this->outsider);

    boardPage($this->board)
        ->mountAction(commentsOn($this->projects[0]))
        ->assertMountedActionModalSee(Filament::getUserName($this->member))
        ->assertMountedActionModalSeeHtml("First line\n&lt;b&gt;second&lt;/b&gt;");
});

it('refuses a comment from an outsider and on an archived board', function () {
    $this->actingAs($this->outsider);

    boardPage($this->board)->callAction(commentsOn($this->projects[0]))->assertForbidden();

    $this->board->update(['archived_at' => now()]);
    $this->actingAs($this->owner);

    boardPage($this->board)->callAction(commentsOn($this->projects[0]))->assertForbidden();

    expect($this->board->cardComments()->count())->toBe(0);
});

it('validates the comment', function (string $body, string $rule) {
    boardPage($this->board)
        ->callAction(commentsOn($this->projects[0]), ['body' => $body])
        ->assertHasFormErrors(['body' => $rule]);

    expect($this->board->cardComments()->count())->toBe(0);
})->with([
    'blank' => ['   ', 'required'],
    'too long' => [str_repeat('a', 2001), 'max'],
]);

it('refuses a project that is not a card of the board', function () {
    $other = Project::factory()->create();

    expect(fn () => boardPage($this->board)->callAction(commentsOn($other), ['body' => 'Nope']))
        ->toThrow(ModelNotFoundException::class);

    expect($this->board->cardComments()->count())->toBe(0);
});

it('renders with the same number of queries for more cards', function () {
    $package = Package::factory()->create();
    $criteria = ['package_id' => [$package->id], 'severities' => [], 'min_operator' => '>', 'min_version' => null, 'max_operator' => '<', 'max_version' => null];
    $countQueries = function (int $cards) use ($package, $criteria): int {
        $projects = Project::factory()->count($cards)->create()->each(fn (Project $project) => EnvironmentPackage::factory()
            ->for(Environment::factory()->for($project)->create())
            ->for($package)
            ->create());
        $board = app(BoardService::class)->create($this->owner, 'Board', $projects->modelKeys(), [], $criteria);
        $tag = Tag::factory()->create();

        foreach ($projects as $project) {
            $project->attachTag($tag);
            app(BoardService::class)->moveCard($board, $project->id, BoardColumn::Done->value, 0, $this->owner);
        }

        $projects->each(fn (Project $project) => BoardCardComment::factory()->create(['board_id' => $board->id, 'project_id' => $project->id]));

        DB::flushQueryLog();
        DB::enableQueryLog();
        boardPage($board)->assertOk();

        return count(DB::getQueryLog());
    };

    // The first page also loads the tag type names, which stay cached in the process.
    $countQueries(1);

    expect($countQueries(8))->toBe($countQueries(2));
});

it('records who moved a card to another column and shows it on the card', function () {
    $page = boardPage($this->board)
        ->call('moveCard', $this->projects[0]->id, BoardColumn::ToDo->value, 2)
        ->assertDontSee(voightTrans('models.board.history.label'))
        ->call('moveCard', $this->projects[0]->id, BoardColumn::Done->value, 0)
        ->assertSee(voightTrans('models.board.history.label'))
        ->assertSee(Filament::getUserName($this->owner));

    $move = $this->board->cardMoves()->sole();
    expect($move->from_column)->toBe(BoardColumn::ToDo->value)
        ->and($move->to_column)->toBe(BoardColumn::Done->value)
        ->and($move->is_automatic)->toBeFalse()
        ->and($move->user_id)->toBe($this->owner->id);

    $auditRun = AuditRun::factory()->create();
    $move->update(['user_id' => null, 'is_automatic' => true, 'audit_run_id' => $auditRun->id]);

    $page->call('$refresh')->assertSeeHtml(AuditRunResource::getUrl('view', ['record' => $auditRun]));
});

it('shows the tags of the project on its card', function () {
    $type = TagType::factory()->create(['name' => 'Security level']);
    $tag = Tag::factory()->create(['type' => $type->key, 'name' => 'High']);
    $this->projects[0]->attachTag($tag);

    boardPage($this->board)->assertSee('Security level: High');
});

/**
 * @param  array<int, array{id?: string, name: string}>  $columns
 * @return list<string> The ids of the custom columns.
 */
function saveColumns(Board $board, array $columns): array
{
    $undoFake = Repeater::fake();
    boardPage($board)->callAction('columns', ['columns' => $columns])->assertHasNoFormErrors();
    $undoFake();

    return array_column($board->refresh()->customColumns(), 'id');
}

it('lets the owner add, rename and order columns between in progress and done', function () {
    [$review, $blocked] = saveColumns($this->board, [['name' => 'Review'], ['name' => 'Blocked']]);

    boardPage($this->board)->assertSeeInOrder([BoardColumn::InProgress->label(), 'Review', 'Blocked', BoardColumn::Done->label()]);

    expect(saveColumns($this->board, [['id' => $blocked, 'name' => 'Waiting'], ['id' => $review, 'name' => 'Review']]))->toBe([$blocked, $review])
        ->and(array_values($this->board->columns()))->toBe([
            BoardColumn::ToDo->label(), BoardColumn::InProgress->label(), 'Waiting', 'Review', BoardColumn::Done->label(),
        ]);
});

it('refuses a column without a name or with a double name', function (array $columns) {
    $undoFake = Repeater::fake();
    boardPage($this->board)->callAction('columns', ['columns' => $columns])->assertHasFormErrors();
    $undoFake();

    expect($this->board->refresh()->customColumns())->toBe([]);
})->with([
    'empty' => [[['name' => '']]],
    'double' => [[['name' => 'Review'], ['name' => 'Review']]],
]);

it('lets a member use a custom column and moves its cards to in progress when the owner removes it', function () {
    [$review] = saveColumns($this->board, [['name' => 'Review']]);
    $this->actingAs($this->member);
    boardPage($this->board)->call('moveCard', $this->projects[0]->id, $review, 0)->assertOk();
    expect(boardLayout($this->board))->toHaveKey($review, ['A']);

    $this->actingAs($this->owner);
    saveColumns($this->board, []);

    expect(boardLayout($this->board))->toBe([
        BoardColumn::InProgress->value => ['A'],
        BoardColumn::ToDo->value => ['B', 'C'],
    ])->and($this->board->cardMoves()->count())->toBe(2);

    boardPage($this->board)
        ->assertSee(voightTrans('models.board.history.move', ['from' => 'Review', 'to' => BoardColumn::InProgress->label()]))
        ->assertDontSeeHtml('data-column="' . $review . '"')
        ->call('moveCard', $this->projects[0]->id, $review, 0)
        ->assertNotified(voightTrans('models.board.notifications.column_removed'));
});
