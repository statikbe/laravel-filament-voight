# MCP Server

**Date:** 2026-09-30
**Status:** implemented (INTLAR-248)
**Depends on:** `12-dependency-graph.md` (dependency paths for `get_upgrade_plan`)

An MCP server so AI clients (Claude Code, Cursor, claude.ai, …) can query Voight:
vulnerabilities per project, which direct dependency to upgrade, where a package
is used, and statistics such as the most vulnerable projects. It can also onboard
a project: create it and issue its sync token.

Built on `laravel/mcp` (approved dependency).

---

## MCP primitives

| Primitive | Used | Why |
|---|---|---|
| Tools | Yes | Every use case is a parameterized query or action; the only primitive all clients support. |
| Prompts | Yes, 3 | Cheap user-triggered workflows that chain tools. |
| Resources | No | Clients support them unevenly and agents cannot filter them. Tools expose the same data. |
| Sampling, elicitation, roots, subscriptions | No | Not relevant to a query server. |
| MCP Apps (`AppResource`) | No, future | See Future work. |

---

## Servers and transport

Two server classes, so access rules are tied to the transport and never inferred
from a missing user:

- `Statikbe\FilamentVoight\Mcp\VoightServer` — **remote**, over HTTP. Every tool
  requires an authenticated user; no user means an error, never full access.
- `Statikbe\FilamentVoight\Mcp\VoightLocalServer extends VoightServer` —
  **local**, over stdio (`php artisan mcp:start voight`). Runs as the machine's
  operator and sees everything.

Both declare the same tools and prompts and set server `instructions` describing
the domain (projects → environments → installed packages → findings, what
"current findings" means, severity thresholds).

Registered in `FilamentVoightServiceProvider::packageBooted()` when enabled:

```php
Mcp::local('voight', VoightLocalServer::class);
Mcp::web($config->getMcpPath(), VoightServer::class)->middleware($config->getMcpMiddleware());
```

### Config (`filament-voight.mcp`)

| Key | Default | Notes |
|---|---|---|
| `enabled` | `false` | Registers both servers. |
| `path` | `mcp/voight` | Web route. |
| `middleware` | `['auth:api', EnsureMcpUserToken::class]` | `api` is the host's Passport guard. |
| `write_tools` | `true` | Hides the write tools on both servers when `false`. |

Exposed through `FilamentVoightConfig` getters (`getMcpPath()`,
`getMcpMiddleware()`, `mcpWriteToolsEnabled()`), like the existing settings.
`mcpOAuthAvailable()` has no config key: it is true when the route
`mcp.oauth.protected-resource` (or its `.nested` variant) exists, i.e. when the
host called `Mcp::oauthRoutes()`.

---

## Authentication (remote)

OAuth only. A remote user signs in through the host's own login and approves the
client on a consent screen; the client then holds a Passport access token for
that user. There are no personal access tokens: every connection belongs to a
user who signed in, and ends when the host revokes or expires it.

`EnsureMcpUserToken` runs after the auth middleware and rejects with 403
whatever is not a **Passport access token with the `mcp:use` scope** (the scope
`Mcp::oauthRoutes()` registers), listed explicitly: `*` is rejected. Passport's
guard calls `$user->withAccessToken()`, so the middleware reads the token from
`currentAccessToken()`: `Laravel\Passport\AccessToken` (Passport 13+) or
`Laravel\Passport\Token` (older). Passport is not a dependency of the package;
the classes are referenced by name.

`$request->user()` must also be an instance of the configured user model, so a
project (the tokenable of a CI sync token) never gets in, whatever guard the
host configures.

### OAuth (host)

The remote server needs these host steps; the local server does not:

1. Install and configure Laravel Passport, with an `api` guard using the
   `passport` driver.
2. Call `Mcp::oauthRoutes()` in `routes/ai.php` (or a service provider).

Native clients (Cursor, VS Code) register redirect URIs with custom schemes or
loopback addresses; allow them in `config/mcp.php` (`redirect_domains`,
`custom_schemes`).

### Setup page

A Filament page **Set up MCP** (`Pages\McpAccess`, slug `mcp-access`), reached
from a user-menu item registered by `FilamentVoightPlugin` (visible when
`McpAccess::canAccess()`); it is not in the navigation.

- **Connect a client:** one card per client, built by `Support\McpClientSetup`
  (server name `voight`, URL `url(getMcpPath())`):

  | Client | Setup |
  |---|---|
  | Claude (claude.ai, desktop) | Opens Customize > Connectors, copies the URL |
  | ChatGPT | Opens chatgpt.com/plugins, copies the URL |
  | Cursor | `cursor://anysphere.cursor-deeplink/mcp/install` link |
  | VS Code | `vscode:mcp/install` link |
  | Claude Code | `claude mcp add --transport http …`, then `/mcp` |
  | Codex CLI | `codex mcp add voight --url …` |

  No link or command holds a credential: the client signs in when first used.
- When the host has not registered the OAuth routes (`mcpOAuthAvailable()` is
  false), a notice replaces the cards.
- All strings via `voightTrans()`.

---

## Visibility

`Project::scopeVisibleTo(Builder $query, ?Authenticatable $user)`:

- **Local server** or a user for whom the admin callback returns true: no
  constraint.
- Otherwise: projects whose `team` has the user as a member
  (`whereHas('team.users', …)`). Projects without a team are not visible.

Both hooks are registered in code because closures cannot live in cached config:

```php
// Simple case: some users see everything. Default: nobody.
FilamentVoight::resolveMcpAdminUsing(fn (Authenticatable $user): bool => $user->is_admin);

// Hosts whose rules are not team-based (per customer, per role, …).
// When registered, replaces the team rule entirely; the admin callback still applies first.
FilamentVoight::resolveMcpVisibleProjectsUsing(
    fn (Builder $query, Authenticatable $user): Builder => $query->where(/* host rules */),
);
```

Visibility is applied **inside the services**, which receive an `McpAccess`
value object (`user`, `seesEverything`) built once per request by the server.
Tools never build project queries themselves.

**Not found and not visible return the same error**, so project codes do not
leak. The only exception is `create_project`, which must report that a code is
taken.

Applying this scope to Filament is out of scope; the scope is written so it can
be adopted there later.

---

## Authorization (host policies)

Policies live in the host app, not in this package. Visibility decides **which
projects exist** for a user (it has to be a query scope, because
`list_projects` and `get_statistics` aggregate, sort and limit in SQL, which a
per-record policy cannot do). Policies decide **what the user may do**, keeping
MCP consistent with the host's Filament permissions (e.g. Filament Shield).

Every tool on the remote server checks the host's policy for the configured
project model (`FilamentVoightConfig::getProjectModel()`), or customer model for
the customer tools:

| Tool | Ability |
|---|---|
| `list_projects`, `get_statistics`, `find_package_usage`, `get_vulnerability` | `viewAny` on the project model |
| `get_project_vulnerabilities`, `get_upgrade_plan` | `view` on the project |
| `create_project` | `create` on the project model |
| `list_customers` | `viewAny` on the customer model |
| `create_customer` | `create` on the customer model |
| `create_project_token` | `update` on the project (matches the Filament token actions on the project page) |

Rules:

- **Both must pass:** the visibility scope and the policy. A policy can only
  restrict further; it never makes a project visible.
- **No policy registered → the check is skipped**, as Filament does. Laravel's
  `Gate` denies when no policy exists, so the check first calls
  `Gate::getPolicyFor($target)`. Without this, installing the package in an
  app without policies would lock everyone out.
- A denied `view` / `update` on a single project returns the same "not found"
  error as an invisible project. A denied `viewAny` / `create` returns "not
  allowed".
- `VoightLocalServer` skips policy checks: there is no user.
- The check lives in one place (`McpAccess::authorize(string $ability, Project|string $target)`),
  called by the tools before touching a service.

---

## Architecture

```
src/Mcp/
  VoightServer.php, VoightLocalServer.php
  McpAccess.php
  Tools/        one class per tool, thin: validate → service → Response
  Prompts/      TriageProjectPrompt, SecurityDigestPrompt, OnboardProjectPrompt
src/Http/Middleware/EnsureMcpUserToken.php
src/Services/Mcp/
  ProjectQueryService.php        list_projects, get_project_vulnerabilities
  UpgradePlanService.php         get_upgrade_plan (uses DependencyGraphService, spec 12)
  PackageUsageService.php        find_package_usage
  VulnerabilityLookupService.php get_vulnerability
  StatisticsService.php          get_statistics
src/Services/ProjectOnboardingService.php  create project, issue token
src/Pages/McpAccess.php          first standalone panel page; registered in FilamentVoightPlugin
```

- **"Current findings"** = findings of `AuditRun::latestCompletedIdsPerEnvironment()`,
  exactly what the widgets use.
- **Severity** = `Severity::fromScore($vulnerability->vulnerability_score)`;
  `min_severity` filters on the score thresholds of that method.
- `ProjectOnboardingService` becomes the single place that issues project
  tokens. The Filament generate-token actions (`ProjectFormSchema`,
  `ProjectInfoListSchema`) and `CreateProjectTokenCommand` are switched to it.

---

## Tools

Shared conventions:

- Inputs declared with `schema()`; results returned as `Response::structured()`
  with an `outputSchema()`, so clients get both JSON text and structured content.
- List tools (`list_projects`, `get_project_vulnerabilities`,
  `find_package_usage`, `get_statistics`) are paged by offset: they take `limit`
  (default 25, max 100) and `offset` (default 0), and return `total` (rows across
  all pages), `truncated` (more rows follow this page) and `next_offset` (the
  next page's `offset`, `null` on the last page). Offsets rather than cursors:
  the default sorts are on computed values, and data only changes on a CI sync.
  `Services\Mcp\Page` holds the offset and limit and builds these fields; SQL
  tools count and page in the query, tools that filter in PHP slice the result.
- Project arguments are `project_code`; environment arguments are the
  environment `name`.
- Errors use `Response::error()` with a message the model can act on (e.g.
  "Project has environments production, staging; pass `environment`.").

### Read tools — `#[IsReadOnly]`, `#[IsIdempotent]`

**`list_projects`**
- In: `project_codes?` (exact codes, max 100), `package?` (exact name) with
  `package_type?` and `package_version?` (a version constraint, see below): only
  projects with that package installed in a matching version in any
  environment; `search?` (code or name), `team?`,
  `customer?`, `min_severity?`, `has_findings?`, `scanned_before?` (ISO date,
  finds stale scans), `upgrade_status?` = `needs_upgrade` | `current` | `unknown`,
  `sort` = `findings` (default) | `max_score` | `name` | `last_scanned`, `limit`
  (defaults to the number of `project_codes` when those are passed).
- Out: per project: `code`, `name`, `team`, `customer`, `environments[]`
  (`name`, `scanned_at`), current finding counts per severity, `max_score`, and
  `stack`: the representative `environment`, `php_version`, `frameworks[]`
  (`package`, `version`, `latest_major`) and `upgrade_status`. The stack comes
  from `ProjectStackService`, the same code as the Filament project table.
- With `project_codes`, also `missing_codes`: requested codes that match no
  visible project, regardless of the other filters. Unknown and invisible codes
  are reported alike. Use it to reconcile an external project list.

**`get_project_vulnerabilities`**
- In: `project_code`, `environment?`, `min_severity?`, `include_dev` (default
  `true`), `limit`.
- Out: current findings grouped by vulnerability, worst first: `id`
  (source id), `aliases`, `summary`, `score`, `severity`, and per affected
  package: `name`, `type`, `installed_version`, `fixed_version`, `is_direct`,
  `is_dev`, `environments[]`.

**`get_upgrade_plan`**
- In: `project_code`, `environment` (required when the project has more than
  one), `min_severity?`.
- Out: `actions[]`, one per **direct dependency to act on**
  (`DependencyGraphService::introducingDirectDependencies()`), ordered by the
  worst severity they resolve:
  - `package`, `type`, `current_version`, `is_dev`
  - `resolves[]`: vulnerability `id`, `severity`, the vulnerable `package`,
    its `installed_version` and `fixed_version`
  - `paths[]`: each path from `pathsToRoots()`, as
    `[{name, version, constraint, kind}]` root → vulnerable node, where
    `constraint` and `kind` (`dependency` | `optional` | `peer`) describe the edge
    leading into that step (`null` for the root). The tool description explains
    that bumping a `peer` parent does not change the child's installed version.
  - `paths_truncated`: `DependencyPathResult::truncated` for any of its paths
  - A vulnerable package that is itself direct is its own action with a single
    one-node path.
- Findings are mapped to installed nodes with
  `DependencyGraphService::nodesFor()` (package + `installed_version`); a
  version installed at several paths contributes every node's paths.
- `unresolved[]`: findings that could not be filed under a direct dependency, with a
  `reason`: `not_in_dependency_graph` (no installed node for the package version) or
  `no_direct_dependency_found` (the graph walk hit its limits). Never dropped silently.
- No registry lookups: the tool does not determine which version of the direct
  dependency pulls in a fixed transitive version. The constraints and fixed
  versions let the model reason about it (e.g. "`^0.0.8` excludes `1.2.6`, so a
  major bump of the parent is needed"). The tool description says so.

**`find_package_usage`**
- In: `package`, `type?` (`composer` | `npm`), `version?` — a version
  constraint (see below, e.g. `<4.17.21` or `>=7.0 <7.4`); `include_dev`
  (default `true`); `limit`, `offset`.
- Out: per match: `project_code`, `environment`, `version`, `is_direct`,
  `is_dev`.

**Version constraints** (`find_package_usage.version`,
`list_projects.package_version`): one or more comparisons (`<`, `<=`, `>`, `>=`,
`=`; a bare version means `=`), separated by spaces or commas, all of which must
hold. `Support\VersionConstraint` parses and matches them with
`version_compare()` after stripping a leading `v`; the Filament installed-version
range filter uses the same class. Versions cannot be ordered in SQL, so the
installations of the one named package are fetched and matched in PHP, and
`list_projects` restricts its query to the matching project ids — counting and
paging stay in SQL.

**`get_vulnerability`**
- In: `id` — matched on `source_id` or any entry in `aliases` (CVE, GHSA).
- Out: `id`, `aliases`, `summary`, `details`, `score`, `severity`,
  `published_at`, `affected[]` (`package`, `affected_range`, `fixed_version`),
  and the **visible** projects/environments currently affected.

**`get_statistics`**
- In: `group_by` = `project` | `team` | `customer` | `package` |
  `vulnerability`, `min_severity?`, `team?`, `customer?`, `limit`.
- Out: per group, worst first: `key`, `label`, current finding counts per
  severity, `max_score`, `affected_projects` (count). Covers "most vulnerable
  projects", "most widespread vulnerable packages" and "vulnerabilities reaching
  the most projects".
- Only visible projects count towards any group.

**`list_customers`**
- In: `search?` (part of the name or slug), `limit`, `offset`.
- Out: per customer `id`, `name`, `slug`, `tags`, `project_count`; plus the paging
  fields. Ordered by name.
- Customers are shared across teams, so this lists **all** customers, not only
  those of visible projects: otherwise another team's customer or one just
  created would be missing, inviting duplicates. `project_count` counts visible
  projects only. Hosts restrict the tool with the customer policy.

### Write tools

Not read-only, not destructive, not idempotent. Hidden via `shouldRegister()`
when `write_tools` is off.

**`create_project`**
- In: `project_code`, `name`, `repo_url?`, `team` (name; required unless the
  caller sees everything), `customer_id?` (from
  `list_customers` or `create_customer`).
- Remote users may only pick a team they belong to, so they can see what they
  create. Unknown team → error listing the valid options the caller may use.
- Customers are referenced by id only: names are not unique, and a slug changes
  when its customer is renamed. Unknown id → error pointing to `list_customers`
  and `create_customer`; a customer is never created implicitly.
- Fails when `project_code` exists; never returns or modifies the existing
  project.
- Out: the project (`code`, `name`, `team`, `customer`) and a hint to call
  `create_project_token`.

**`create_customer`**
- In: `name`. The slug is generated.
- Fails when a customer with that name exists (ignoring case and surrounding
  spaces), naming the existing customer and its id.
- Out: the customer (`id`, `name`, `slug`, `tags`, `project_count`) and a hint to
  pass its id to `create_project` as `customer_id`.
- Alternatives rejected: a create-if-missing option on `create_project` (typos
  become customers), and a search without creation (a dead end for new customers).
  Editing and deleting customers stay in Filament.

**`create_project_token`**
- In: `project_code` (visible project), `name` (default
  `Project::DEFAULT_API_TOKEN_NAME`).
- Never revokes existing tokens; revoking stays in Filament.
- Out: the **plain-text token** (shown once), the sync endpoint URL
  (`url('api/voight/lock-file')`), the uploader variables (`VOIGHT_API_BASE_URL`,
  `VOIGHT_API_TOKEN`, `PROJECT_CODE`; the script also needs `APP_ENV`), the same variables as paste-ready
  double-quoted `.env` lines (`uploader_env`, INTLAR-274) and an explicit instruction: store the
  token as a CI secret or in an untracked `.env`, never commit it.
- Rationale for returning the secret: the token only allows pushing lockfiles
  for that project, and returning it is what makes agent-driven onboarding work.
  The tool description warns that the value will appear in the conversation.

---

## Prompts

| Prompt | Arguments | Does |
|---|---|---|
| `triage_project` | `project_code` | `get_project_vulnerabilities` → `get_upgrade_plan`; ask for a prioritized fix list (severity, reach, effort of the bump). |
| `security_digest` | `team?` | `get_statistics` (by project and by vulnerability) + `list_projects(scanned_before: 7 days ago)`; a weekly summary including stale scans. |
| `onboard_project` (hidden when `write_tools` is off) | — | Inspect the current repository (lockfiles, CI config), find the customer with `list_customers` (ask before `create_customer`), `create_project`, `create_project_token`, then add the uploader and its variables to CI, storing the token as a secret. |

Prompt texts are written in English only (they are instructions to the model,
not UI).

---

## Testing

Pest, using `laravel/mcp`'s server test helpers
(`VoightServer::actingAs($user)->tool(Tool::class, [...])`).

- **Visibility:** for every read tool, a team member sees only their teams'
  projects; a non-member gets the same "not found" as for an unknown code;
  teamless projects are hidden from non-admins; the admin callback sees all;
  `VoightLocalServer` sees all; `VoightServer` without a user errors.
- **Visibility override:** `resolveMcpVisibleProjectsUsing` replaces the team
  rule; the admin callback still grants everything.
- **Policies:** with no policy registered, tools work; a policy denying
  `viewAny` blocks list tools with "not allowed"; denying `view` on one project
  returns "not found"; denying `create` / `update` blocks the write tools; a
  policy allowing everything does not reveal projects outside the visibility
  scope; the local server ignores policies.
- **Middleware:** an OAuth token passes only with `mcp:use` (a stand-in guard
  and a class aliased to Passport's name); personal access tokens, project
  tokens and session logins are rejected.
- **Per tool:** filters, sorting, `limit` / `truncated`, severity thresholds,
  "current findings" ignore older audit runs, `include_dev`.
- **`get_upgrade_plan`:** transitive vulnerability grouped under its direct
  dependency with path and constraints; a direct vulnerable package; two direct
  dependencies introducing the same vulnerable node; one vulnerable version
  installed at two nested paths; `paths_truncated`.
- **`find_package_usage`:** each comparison operator; `v` prefix.
- **`get_vulnerability`:** lookup by source id, CVE alias, GHSA alias.
- **Write tools:** team restriction for remote users; duplicate code fails
  without touching the existing project; token is a working
  `AuthenticateProjectToken` token for that project; existing tokens survive;
  tools are absent when `write_tools` is off.
- **`ProjectOnboardingService`:** the Filament actions and
  `CreateProjectTokenCommand` still work after switching to it.
- **Setup page:** the user-menu item; the client cards with OAuth (a dummy
  `mcp.oauth.protected-resource` route) and the notice without; nothing about
  tokens.
- **Registration:** nothing is registered when `enabled` is `false`.

---

## Out of scope

- Team scoping in Filament.
- Mutating tools beyond onboarding (muting, triggering audits, revoking tokens).
- MCP resources.

## Future work

- **MCP Apps:** `laravel/mcp` supports `AppResource` and `#[RendersApp]`. An
  interactive upgrade-plan tree or a project × severity matrix rendered inline
  in claude.ai or VS Code would suit this data. Not for authentication: an app
  requires an existing connection and would put credentials in the transcript.
- **Registry lookups** in `get_upgrade_plan` (Packagist / npm) to find the
  lowest parent version that pulls in the fixed version.
- **Outdated packages** tool once `Package::latest_version` is reliably
  populated.
