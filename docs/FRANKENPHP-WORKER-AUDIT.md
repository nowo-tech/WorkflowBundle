# FrankenPHP worker mode audit (kernel not reset between requests)

| Field | Value |
|-------|-------|
| Package | `nowo-tech/workflow-bundle` (`symfony-bundle`) |
| Audited revision | `v1.14.1` (first audit `v1.6.8`; re-audited for 1.13.0 and 1.14.0, see the re-audit sections; 1.14.1 boundary fix NF3-2 below) |
| Audit date | 2026-09-25; re-audits 2026-11-10 and 2026-11-12 |
| Method | Manual review of every file under `src/` (services, controllers, subscribers, Twig extension, form types, commands, Doctrine subscriber, DI extension, compiler passes, `Resources/config/services.yaml`); entities and value objects skimmed |
| Remediation (2026-09-23 / release 1.6.8) | W-01 to W-03 resolved: request-scoped workflow memo + `ResetInterface` on `DatabaseWorkflowRegistry`, entity-free `DatabaseMetadataStore`, closed-EntityManager recovery after failed flushes (`Doctrine\ClosedEntityManagerResetter`) in `WorkflowApplicator` and `WorkflowDefinitionController`; regression tests simulate consecutive requests without `reset()` |
| **Verdict** | ✅ **Viable under scenario B** — no bundle-owned state outlives the main request; definitions edited in one worker are seen by every worker on the next request. Since 1.14 the bundle's private entity manager is dropped at every boundary (kernel reset false supported, 1,000-request worker test); clearing the application's own entity managers remains the application's responsibility (see usage recommendations) |

## Table of contents

- [Execution model assumed](#execution-model-assumed)
- [Summary](#summary)
- [Services reviewed](#services-reviewed)
- [Findings](#findings)
  - [W-01 — Workflow registry cache is never reset and is per worker (Medium)](#w-01--workflow-registry-cache-is-never-reset-and-is-per-worker-medium)
  - [W-02 — Cached workflows hold an entity from an earlier request (Low)](#w-02--cached-workflows-hold-an-entity-from-an-earlier-request-low)
  - [W-03 — `WorkflowApplicator` depends on Doctrine's resetter after a failed flush (Medium, scenario B only)](#w-03--workflowapplicator-depends-on-doctrines-resetter-after-a-failed-flush-medium-scenario-b-only)
  - [Re-audit 2026-11-10: workflow event dispatcher (1.13.0)](#re-audit-2026-11-10-workflow-event-dispatcher-1130)
  - [Re-audit 2026-11-12: private entity manager and access VOs (1.14.0)](#re-audit-2026-11-12-private-entity-manager-and-access-vos-1140)
  - [Re-audit 2026-11-12: tenancy, guards, audit event, runtime port (1.15.0)](#re-audit-2026-11-12-tenancy-guards-audit-event-runtime-port-1150)
- [Usage recommendations in worker mode](#usage-recommendations-in-worker-mode)
- [Re-audit triggers](#re-audit-triggers)

## Execution model assumed

FrankenPHP worker mode boots the Symfony kernel once per worker and serves many requests with the same container. This audit assumes the **strict** variant: the kernel is **not** rebooted between requests, so every shared service, static property and PHP global survives from one request to the next. Two scenarios are evaluated:

- **A — kernel not rebooted, `services_resetter` still runs:** services tagged `kernel.reset` (or implementing `ResetInterface`) are reset between requests.
- **B — no reset at all:** nothing is reset; any per-request state kept in a service leaks into the next request.

A bundle that is safe under **B** is safe under **A** and under classic mode / PHP-FPM.

## Summary

| Area | Status | Notes |
|------|--------|-------|
| Mutable state in shared services | ✅ Resolved | `DatabaseWorkflowRegistry` memo is bound to the current main request (`WeakReference`) and dropped on the next one; every other service is stateless |
| Static properties / `static` locals | ✅ | None; only pure static helpers and static closures |
| `ResetInterface` / `kernel.reset` coverage | ✅ | `DatabaseWorkflowRegistry` implements `ResetInterface` (autoconfigured `kernel.reset`) for scenario A; scenario B does not depend on it |
| Request / user / locale captured in services | ✅ | `LocaleManager` reads the session from `RequestStack` on every call; access checker calls `AuthorizationChecker` per request |
| Superglobals, `$_ENV`, `putenv`, `ini_set`, `setlocale`, timezone | ✅ | None used; config is compiled into container parameters |
| Doctrine / EntityManager | ✅ Resolved | Built workflows no longer reference entities; failed flushes in `WorkflowApplicator` / `WorkflowDefinitionController` reset the closed manager via `ManagerRegistry` before rethrowing |
| Output, headers, `exit`, shutdown functions | ✅ | None; controllers return `Response` objects |
| Resources (files, sockets, cURL) held open | ✅ | None |
| Memory growth across requests | ✅ | Registry memo is bounded by the slugs used in one request and released with it |
| Blocking I/O and timeouts | ✅ | Only Doctrine queries; no HTTP or process calls |
| Third-party static state | ✅ | Symfony Workflow objects are built with `null` dispatcher and a stateless `MethodMarkingStore` |
| PHPStan FrankenPHP rulesets | ✅ | `ruleset-classic.neon` + `ruleset-worker.neon` included in `phpstan.neon.dist` (note: `src/Form/*` and `src/Entity/*` are excluded from analysis) |

## Services reviewed

| Service | Shared | Mutable state | Scenario A | Scenario B |
|---------|--------|---------------|------------|------------|
| `Service\DatabaseWorkflowRegistry` | yes | `array $cache` of built workflows scoped to the current main request (`WeakReference` owner); `reset()` clears it | ✅ | ✅ |
| `Service\WorkflowApplicator` | yes | none (`readonly` deps); resets a closed EM after a failed flush | ✅ | ✅ |
| `Actor\SystemActorScope` (2.5) | yes | stack of the system actors of the operations running now; always popped in `finally`, emptied on `kernel.reset` | ✅ | ✅ (empty between requests) |
| `Timer\WorkflowTimerRunner`, `Timer\TimerScheduleSubscriber`, `Timer\WorkflowTimerStore` (2.5) | yes | none (`readonly`); lease owner drawn per run, time from the clock per call; never clears the application's entity manager | ✅ | ✅ |
| `Service\WorkflowResolver` | yes | none | ✅ | ✅ |
| `Service\WorkflowVersionManager` (1.19, aliased as `Contract\WorkflowVersionManagerInterface`) | yes | none (`final readonly`); every reference is resolved against the store per call, and the views it returns are built per call | ✅ | ✅ |
| `Service\WorkflowDefinitionBuilder` | yes | none | ✅ | ✅ |
| `Service\WorkflowGraphPresenter` | yes | none (pure functions over the entity passed in) | ✅ | ✅ |
| `Service\WorkflowLabelTranslator` (1.16) | yes | none (`readonly`; the locale is the translator's, set per request by Symfony) | ✅ | ✅ |
| `Service\LocaleManager` | yes | none; reads session through `RequestStack` per call | ✅ | ✅ |
| `Service\AllowAllWorkflowUiAccessChecker` / `Service\RoleBasedWorkflowUiAccessChecker` | yes | none (`final readonly`, roles from config) | ✅ | ✅ |
| `Service\SchemaSyncService`, `Service\DemoSeedService` | yes | none | ✅ | ✅ |
| `EventListener\LocaleSubscriber`, `EventListener\WorkflowUiAccessSubscriber` | yes | none | ✅ | ✅ |
| `Twig\WorkflowExtension` | yes | none; globals are config values | ✅ | ✅ |
| `Doctrine\TableNamePrefixer`, `Doctrine\TablePrefixSubscriber` | yes | none; only runs on `loadClassMetadata` | ✅ | ✅ |
| `Repository\WorkflowDefinitionRepository` | yes | none beyond `ServiceEntityRepository` | ✅ | ✅ |
| 3 controllers (`DashboardController`, `LocaleController`, `WorkflowDefinitionController`) | yes | none (`readonly` deps); `WorkflowDefinitionController` resets a closed EM after a failed flush | ✅ | ✅ |
| `Doctrine\ClosedEntityManagerResetter` | static helper | none | ✅ | ✅ |
| 6 form types + `PlaceChoiceHelper` | yes | none; listeners are static closures attached per form build | ✅ | ✅ |
| 2 commands (`SyncSchemaCommand`, `SeedDemoCommand`) | CLI only | none | N/A | N/A |

`Service\DatabaseMetadataStore` is not used as a container service: it is created with `new` in `src/Service/WorkflowDefinitionBuilder.php:40` and wraps one `WorkflowDefinition` entity. `Model\WorkflowContext` is a `final readonly` value object.

## Findings

### W-01 — Workflow registry cache is never reset and is per worker (Medium)

- **Where:** `src/Service/DatabaseWorkflowRegistry.php:22-43` (`private array $cache`, filled in `get()`); invalidation only in `invalidate()` (`:56-65`), called from `src/Controller/WorkflowDefinitionController.php:63`, `:131`, `:149-150` and `src/Service/DemoSeedService.php:35`, `:44`. The class does not implement `ResetInterface`.
- **Worker impact:** in classic mode the cache lives for one request. In worker mode (A and B) each worker keeps the built `Workflow` / `StateMachine` for a slug until the process ends. When an admin edits places or transitions, only the worker that handled the edit calls `invalidate()`; every other worker keeps applying the **old** transitions through `WorkflowApplicator::apply*()` / `getEnabledTransitions*()` (`src/Service/WorkflowApplicator.php:94`, `:108`, `:119`). Direct users of `DatabaseWorkflowRegistry::get()` / `has()` (the 1.x `WorkflowRegistryInterface`) also keep getting a workflow that was disabled or deleted afterwards, because the `isEnabled()` check at `:38` runs only on a cache miss. This is stale business data, not a cross-user leak; if transitions are used as an approval / authorization gate, treat it as higher severity.
- **Recommendation:** implement `ResetInterface` on `DatabaseWorkflowRegistry` with `reset(): void { $this->cache = []; }` (fixes A), and for B validate the cached entry against the definition's `updatedAt` (already stored in `src/Entity/WorkflowDefinition.php:93-94`) or drop the cache, since `WorkflowApplicator` already loads the definition from the database on every call.
- **Status:** Resolved — `src/Service/DatabaseWorkflowRegistry.php` implements `ResetInterface` and takes an optional `RequestStack`; the memo is owned by the current main request (held through a `WeakReference`) and dropped as soon as another main request is seen, so each request rebuilds from the database. Sub-requests reuse the main request's memo; outside of an HTTP request nothing is memoized. `updatedAt` was not used as a version key because edits to child places/transitions do not touch it. Tests: `tests/Unit/Service/DatabaseWorkflowRegistryTest.php` (`testSecondRequestWithoutResetSeesDefinitionChangedByAnotherWorker`, `testSecondRequestWithoutResetSeesDefinitionDisabledByAnotherWorker`, sub-request / no-request / `reset()` cases).

### W-02 — Cached workflows hold an entity from an earlier request (Low)

- **Where:** `src/Service/WorkflowDefinitionBuilder.php:40` passes the `WorkflowDefinition` entity to `new DatabaseMetadataStore($definition)`, which keeps it (`src/Service/DatabaseMetadataStore.php:18-21`); the resulting workflow is cached by W-01.
- **Worker impact:** after Doctrine clears the EntityManager between requests (A) the entity is detached, so labels and metadata returned by the metadata store stay frozen at the first build. Collections `places` and `transitions` are already initialized during the build (`getPlaceNames()` and `getTransitions()` in `WorkflowDefinitionBuilder::build()`), so no lazy-loading error is expected. Memory held is one entity graph per slug.
- **Recommendation:** fixed together with W-01. Alternatively copy the needed labels into arrays inside `DatabaseMetadataStore` instead of keeping the entity.
- **Status:** Resolved — besides W-01, `src/Service/DatabaseMetadataStore.php` now copies workflow metadata and place/transition labels into arrays in the constructor and keeps no entity reference (constructor signature unchanged). Test: `DatabaseMetadataStoreTest::testMetadataIsSnapshottedAndDoesNotFollowLaterEntityChanges`.

### W-03 — `WorkflowApplicator` depends on Doctrine's resetter after a failed flush (Medium, scenario B only)

- **Where:** `src/Service/WorkflowApplicator.php:100-101` (`$workflow->apply()` followed by `$this->entityManager->flush()`).
- **Worker impact:** if `flush()` throws (constraint violation, deadlock), the EntityManager is closed. Under A, DoctrineBundle's `doctrine` registry (tagged `kernel.reset`) resets the closed manager before the next request. Under B the closed manager is kept and every later request that touches Doctrine in that worker fails with "EntityManager is closed". This is generic Doctrine behaviour, not specific to this bundle.
- **Recommendation:** keep `services_resetter` enabled (scenario A). No bundle change required.
- **Status:** Resolved — new `src/Doctrine/ClosedEntityManagerResetter.php` resets the closed manager through `ManagerRegistry::resetManager()` (looked up by identity in `getManagers()`); `WorkflowApplicator` (new optional `?ManagerRegistry` argument) calls it when `flush()` throws and rethrows the original exception. The same guard was added to the three `flush()` calls in `src/Controller/WorkflowDefinitionController.php` (e.g. duplicate slug on create — there is no `UniqueEntity` constraint, so the unique index can close the manager). The bundle never calls `clear()` on the application's manager. Tests: `WorkflowApplicatorTest::testFailedFlushResetsClosedEntityManagerSoNextRequestCanFlush`, `WorkflowDefinitionControllerTest::testNewPostResetsClosedEntityManagerWhenFlushFails`, `tests/Unit/Doctrine/ClosedEntityManagerResetterTest.php`.

No other findings. `LocaleManager` does not keep the resolved locale in a property, and the UI access checkers ask the authorization checker on every request, so no user data can leak between requests.

### Re-audit 2026-11-10: workflow event dispatcher (1.13.0)

`DatabaseWorkflowRegistry` now passes the application `event_dispatcher` to every built workflow, and gets the
framework workflow names (a compile-time parameter). The dispatcher is a shared, stateless container service; the
registry registers no listener when it builds a workflow, and keeps no new per-request state (built workflows are still
memoized for the current main request only). So listeners do not accumulate and none is registered twice across
requests. `WorkflowApplicator` gained no property. Result: still worker-safe. Host workflow listeners must be
stateless or have their per-request state cleared between requests: under scenario A they can implement
`ResetInterface` (`services_resetter` calls it); under scenario B the application must reset them itself.

### Re-audit 2026-11-12: private entity manager and access VOs (1.14.0)

**Kernel reset false is supported** (REQ-RUNTIME-002), also when the services resetter does not run.

| Stateful service | State | Cleared at |
|------------------|-------|------------|
| `Doctrine\WorkflowEntityManager` (private manager of the definitions) | the private `EntityManager` (identity map), a `stale` flag set after a rollback on its connection | dropped at every outermost boundary by `EventListener\WorkflowUnitOfWorkSubscriber` (since 1.14.1 `WorkflowEntityManager::reset()` also wraps the final `clear()`: a host `onClear` listener that throws is logged as a warning and no longer aborts the boundary, audit NF3-2): `kernel.request` (main request, priority 4096) and `kernel.terminate`; Messenger `WorkerMessageReceivedEvent` / `WorkerMessageHandledEvent` / `WorkerMessageFailedEvent`; `console.command` / `console.terminate` of the outermost command outside a message (console frames since 1.15, see the next row); plus `kernel.reset`. Recreated when closed by a failed write or when the source connection changed. |
| `EventListener\WorkflowUnitOfWorkSubscriber` | stack of console frames (command + input, saved message / request state), Messenger in-flight flag, main request counter | 1.15 (audit NM): frames pushed at `console.command` and popped (with the frames above) at `console.terminate`, both at `PHP_INT_MAX`, restoring the saved state; a frame whose `console.error` listener threw (no terminate) is dropped at the next main request, message, command or worker stop; `WorkerMessageSkipEvent` ends a message; `kernel.reset` zeroes it. Test: `tests/Integration/Worker/ConsoleBoundaryCounterKernelTest.php` (real in-process console runs: throwing terminate / error listeners, unknown nested command, stopped nested start, self-recursive command; HTTP requests in the same kernel) |
| `Internal\HiddenValues` | static `WeakMap` keyed by the per-request access VOs (`WorkflowUiAccessCheck`, `WorkflowActor`) | each entry disappears with its VO (built per decision, never stored) |
| `DatabaseWorkflowRegistry` | built workflows memoized for the current main request | unchanged (see W-01) |

The bundle never clears, flushes or resets an application entity manager. A host that disables or bypasses the
services resetter must clear its own managers at every boundary (REQ-RUNTIME-002 rule 7); with
`runtime.flush_after_apply: true` (an explicit choice since 2.0; the 1.x default) `WorkflowApplicator` still flushes
the application's default manager and resets it when that flush closed it (never an open one, W-03).

Worker test: `tests/Integration/Worker/WorkerKeptAliveKernelTest.php`: one kernel, requests sent to `http_kernel`
(never `Kernel::handle()`, so the services resetter never runs), N = 1,000 iterations alternating an administrator
(200) and a user (403) on `/workflow/definitions`, definitions renamed in the database every 100 iterations (the next
response must show the new name), a failed definition write that closes the private manager at iteration 500, and a
console + two Messenger boundaries. Memory margin: < 2 MB growth after a 100-iteration warm-up. Igor and the PHPStan
FrankenPHP worker ruleset pass.

### Re-audit 2026-11-12: tenancy, guards, audit event, runtime port (1.15.0)

**Kernel reset false is supported** (REQ-RUNTIME-002), also when the services resetter does not run.

| Service | State | Cleared at |
|---------|-------|------------|
| `Tenancy\TenancyContext`, `Tenancy\WorkflowDefinitionLocator`, `Tenancy\SubjectPinStore`, `Http\WorkflowUiTenancy`, `Service\WorkflowRuntime`, `Service\WorkflowVersioning`, `Service\WorkflowVersionManager` (1.19), guard / isolation / audit subscribers | none (`readonly`): tenant, subject reference, actor and variables are asked to the host ports per call | — |
| `Audit\AfterCommitDispatcher` | audit events held per open transaction (`WeakMap` keyed by the driver connection), committed events, events of markings not persisted yet | committed events are dispatched after the applicator's flush or at the end of request / console command / Messenger message; everything not committed by then is dropped (warning), also when a transaction is still open (audit NO L1); everything on `kernel.reset` |
| `EventListener\WorkflowUiRouteContextSubscriber` | router context parameters of a Workflow UI route prefix (`{uuid}`) and their names | removed at `kernel.finish_request` of the main request and, should it never finish, at the next main request (audit NO L2); `kernel.reset` |
| `Expression\GuardExpression` | parser cursor | a new parser per `parse()` call; never a service |
| `DatabaseWorkflowRegistry` | built workflows also memoized by definition version | same main-request scope as W-01 |

Worker test: `tests/Integration/Tenancy/TenancyWorkerKernelTest.php`: one kernel, requests sent to `http_kernel`
(no services resetter), N = 1,000 rounds alternating two organizations: each round lists the definitions of its
organization (UI, `/organizations/{uuid}/settings/workflow/definitions`) and resolves the workflow of one of its
subjects; organization A never sees B's view and vice versa. Memory margin: < 2 MB growth after a 100-round warm-up.
Igor: 110 services, 0 KO.

## Usage recommendations in worker mode

- Workers no longer need a restart after editing definitions: every request rebuilds workflows from the database.
- Under scenario B, clearing **your** Doctrine identity maps between requests remains the application's responsibility (REQ-RUNTIME-002 rule 7; the bundle clears only its own private manager since 1.14): an entity of yours already loaded by an earlier request in the same worker is returned as-is by `findOneBy()` and would carry stale fields. Keeping `services_resetter` active (scenario A) handles this.
- Custom `WorkflowUiAccessPolicyInterface`, `WorkflowRuntimeInterface` or `WorkflowVersionManagerInterface` implementations and decorators must stay stateless (or implement `ResetInterface`); never cache the current user or request in them.
- The demo (`demo/symfony8`) runs in worker mode by default (`FRANKENPHP_MODE=worker`, `docker/Caddyfile` has a `worker` block); use it to check that an edit is visible from all workers.

## Re-audit triggers

Re-run this audit when a change adds: state to `WorkflowEntityManager` or `WorkflowUnitOfWorkSubscriber`, a new boundary, new properties or caches to `DatabaseWorkflowRegistry`, `WorkflowResolver` or `WorkflowApplicator`, an event dispatcher or listeners attached to built workflows, a custom marking store with state, per-request data stored in `LocaleManager` or the access checkers, or any use of `$_SERVER` / `$_ENV` at runtime.
