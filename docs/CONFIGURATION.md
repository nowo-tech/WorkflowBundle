# Configuration

## Table of contents

- [Standard Symfony host](#standard-symfony-host)
- [DDD / hexagonal host](#ddd--hexagonal-host)
- [Flushing after apply: new installs and upgrades](#flushing-after-apply-new-installs-and-upgrades)
- [Doctrine: the private entity manager](#doctrine-the-private-entity-manager)
  - [Keys removed in 2.0](#keys-removed-in-20)
- [Host layout integration (REQ-UI-003)](#host-layout-integration-req-ui-003)
- [Protecting the CRUD UI (REQ-UI-002)](#protecting-the-crud-ui-req-ui-002)
- [Header search (SearchKit, 1.21)](#header-search-searchkit-121)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
  - [Served by the port (may come from the database)](#served-by-the-port-may-come-from-the-database)
  - [Every setting](#every-setting)
  - [Serving it from the database](#serving-it-from-the-database)

```yaml
# config/packages/nowo_workflow.yaml
nowo_workflow:
    connection: default
    table_prefix: workflow_
    runtime:
        flush_after_apply: false    # default since 2.0; true = flush the application's default entity manager after apply*()
        concurrency:                # 1.20, REQ-RUNTIME-003 (docs/CONCURRENCY.md)
            default: lock           # lock (SELECT … FOR UPDATE + expected marking) | optimistic (#[Version]) | none
            workflows: {}           # mode per workflow slug, e.g. { imported_orders: none }
            retry_after: 1          # Retry-After (seconds) of a WorkflowConflictException / 409 answer
    doctrine:
        entity_manager: null        # source manager of the private entity manager (null = the one mapping the entities)
        register_mapping: true      # false = map the bundle entities yourself (DDD host, dedicated manager)
        mapping_type: attribute     # or xml (src/Resources/config/doctrine/*.orm.xml)
    web_ui:
        enabled: true
        path_prefix: '/workflow'
        layout_template: null       # null = UiKit layout (nowo_ui_kit.layouts.admin)
        templates: {}               # per-page overrides: dashboard, index, show, new, edit
        list_page_size: 20          # 0 = load all (not recommended in production)
        default_locale: en
        locales: [en, es, fr, it]
    # Since 1.15, all optional (docs/MULTITENANCY.md). Service ids of host ports.
    tenancy:
        tenant_resolver: null              # WorkflowTenantResolverInterface: turns tenancy on
        subject_reference_resolver: null   # WorkflowSubjectReferenceResolverInterface: version pins, guards, audit
        subject_classes: {}                # {Subject\Class: marking_property} tenants may create workflows for
        actor_provider: null               # WorkflowActorProviderInterface (null = security token user identifier)
        lock_clone_structure: false        # 1.16: tenant clones keep the template's places / transitions
        label_domains: [messages, workflows]  # 1.16: domains the editor accepts for label keys
        ui:
            tenant_resolver: null          # WorkflowUiTenantResolverInterface (required with tenancy + UI)
            action_checker: null           # WorkflowUiActionCheckerInterface (required with tenancy + UI)
    guards:
        permission_checker: null           # WorkflowTransitionPermissionCheckerInterface
        variables_provider: null           # WorkflowSubjectVariablesProviderInterface
        max_automatic_transitions: 10
    audit:
        enabled: null                      # null = on with tenancy (WorkflowTransitionAppliedEvent after commit)
    security:
        access_roles: [ROLE_ADMIN]
        # access_checker: App\Security\WorkflowUiAccessPolicy   # implements WorkflowUiAccessPolicyInterface
        allow_unauthenticated: false  # true only for local demos/tests without SecurityBundle
```

| Option | Default | Description |
|--------|---------|-------------|
| `connection` | `default` | **Entity manager name** used by `nowo:workflow:sync-schema`. The bundle mapping (`NowoWorkflowBundle`) is always prepended to the **default** entity manager; to store workflow tables elsewhere, map `NowoWorkflowBundle` on that entity manager yourself and set this option to its name. |
| `table_prefix` | `workflow_` | Prefix for Doctrine table and constraint names (`workflow_definition` → `{prefix}definition`) |
| `runtime.flush_after_apply` | `false` (since 2.0) | `false`: only the marking is changed; the caller persists the subject (repository, transaction boundary). `true`: `WorkflowApplicator::apply*()` flushes the application's default entity manager after each transition, which commits **every** pending change of its unit of work (the 1.x default, kept as an explicit choice of the application). See [Flushing after apply](#flushing-after-apply-new-installs-and-upgrades). |
| `doctrine.entity_manager` | `null` | Since 1.14. Source manager of the bundle's **private** entity manager (connection, mapping configuration, event manager, SQL filters). `null` = the first manager of `doctrine.orm.entity_managers` that maps the bundle entities (the 1.13 rule, resolved at build time); since 2.0 the build fails when that manager is not the default one (set the option to its name). A configured name must exist and map the bundle entities: the build fails otherwise. The bundle never flushes, clears or resets it. |
| `doctrine.private_entity_manager` | `true` | No effect since 2.0: the private entity manager is the only mode. `true` is accepted with a deprecation (remove the key; it goes in 3.0); `false` fails the build. |
| `doctrine.register_mapping` | `true` | Since 1.14. `false` = the bundle does not prepend its mapping; map `Nowo\WorkflowBundle\Entity` yourself (e.g. only on a dedicated manager, from the shipped XML). |
| `doctrine.mapping_type` | `attribute` | Since 1.14. `xml` = the bundle registers `src/Resources/config/doctrine/*.orm.xml` (same tables, columns, indexes and constraints as the attributes; a test asserts the parity). |
| `web_ui.enabled` | `true` | When `false`, every Workflow UI route (`nowo_workflow_*`) answers 404; UI access checks stay wired (fail-closed). The registry keeps working. |
| `web_ui.path_prefix` | `/workflow` | Base path of the UI routes (use it as Symfony `access_control` path prefix). Since 1.15 it may hold route variables, e.g. `/organizations/{uuid}/settings/workflows`: they are passed to the UI tenant resolver and kept in every bundle link. |
| `web_ui.layout_template` | `null` | Layout the pages extend. `null` = UiKit's `nowo_ui_kit.layouts.admin` (recommended: configure the layout once in UiKit). A custom value must render the UiKit canonical blocks (REQ-UI-003). |
| `web_ui.templates.<page>` | bundle templates | Per-page template (`dashboard`, `index`, `show`, `new`, `edit`); see [TEMPLATES.md](TEMPLATES.md#per-page-overrides) |
| `web_ui.list_page_size` | `20` | Definitions per page on the list (and rows of the dashboard card) (REQ-PERF-001). `0` = load all (not recommended in production). Query param `?page=` Since 2.4 it can be served at runtime, see [Runtime settings](#runtime-settings-req-runtime-004). |
| `web_ui.default_locale` | `en` | Default locale for the UI (applied only to `nowo_workflow_*` routes; host routes keep their locale) |
| `web_ui.locales` | `en`, `es`, `fr`, `it` | Enabled UI locales (`/locale/{_locale}` accepts exactly these values, any other answers 404; Twig global `nowo_workflow_locales`). |
| `tenancy.tenant_resolver` | `null` | Since 1.15. Service id implementing `WorkflowTenantResolverInterface`. Setting it turns tenancy on: tenant-scoped definitions, global templates, drafts and published versions, version pins, the tenant isolation guard. See [MULTITENANCY.md](MULTITENANCY.md). |
| `tenancy.subject_reference_resolver` | `null` | Since 1.15. `WorkflowSubjectReferenceResolverInterface`: a stable id of a subject. Without it nothing is pinned (subjects follow the current version). |
| `tenancy.subject_classes` | `{}` | Since 1.15. `{Subject\Class: marking_property}`: the subject classes a tenant scope may create workflows for (the marking property is forced from here). In a tenant scope the type, subject class and marking property of a definition cannot be changed. Empty = tenants can only clone templates. |
| `tenancy.actor_provider` | `null` | Since 1.15. `WorkflowActorProviderInterface`; `null` = the user identifier of the Symfony security token. |
| `tenancy.label_domains` | `[messages, workflows]` | Since 1.16. Translation domains the editor accepts for the label key of a place or a transition (letters, digits, `_`, `.`, `-`). |
| `tenancy.lock_clone_structure` | `false` | Since 1.16. Tenant clones of a global template keep its places, transitions and initial place: tenants only edit guards (permission, condition, automatic) and the general and match-rule fields. Enforced by the editor (read-only fields, no add / remove), by `WorkflowVersioning::publish()` / `reinstate()` / `cloneTemplate(publish: true)` (the structure must match the template version it was cloned from), and at runtime (a diverged tenant version is not used for new subjects; pinned subjects keep it, with a warning). Applies to every tenant definition whose slug has a global template. See [MULTITENANCY.md](MULTITENANCY.md#locked-clones). |
| `tenancy.ui.tenant_resolver` / `tenancy.ui.action_checker` | `null` | Since 1.15. `WorkflowUiTenantResolverInterface` (scope of a UI request, e.g. the `{uuid}` of `web_ui.path_prefix`) and `WorkflowUiActionCheckerInterface` (view / edit / publish). Both are **required** with tenancy while `web_ui.enabled` is true (the build fails otherwise). The action checker can be set without tenancy too (asked on top of the access policy). |
| `guards.permission_checker` | `null` | Since 1.15. `WorkflowTransitionPermissionCheckerInterface`: enables the "permission" guard field of transitions. A stored permission guard without this port blocks the transition. |
| `guards.variables_provider` | `null` | Since 1.15. `WorkflowSubjectVariablesProviderInterface`: the whitelist of scalar variables of the "condition" field. A stored condition without this port blocks the transition. |
| `guards.max_automatic_transitions` | `10` | Since 1.15. Automatic transitions applied in a row for one subject (0–100); the run also stops when a marking repeats. |
| `audit.enabled` | `null` | Since 1.15. `WorkflowTransitionAppliedEvent` after the commit of each applied transition (DBAL 4 middleware on the connections of the definitions' manager and of the default manager). `null` = on with tenancy, off without. |
| `security.access_roles` | `ROLE_ADMIN` | User must have **at least one** role. An empty list is **rejected** unless `security.access_checker` is set (your checker decides) or `security.allow_unauthenticated: true` (dev/demo only). |
| `security.access_checker` | `null` | Optional service id implementing `WorkflowUiAccessPolicyInterface` (1.14). A service that does not implement it fails the build, and so does a class that still implements the request-based `WorkflowUiAccessCheckerInterface` (removed in 2.0). |
| `security.allow_unauthenticated` | `false` | **DEV/DEMO only.** When `false` (default), SecurityBundle (`security.authorization_checker`) is required. Never `true` in production. Literal `true` or `false`, or a `%parameter%` that holds one: it is read while the container is built, so `%env(bool:NAME)%` is refused. Use `when@dev` or `config/packages/dev/` to set it per environment. |

Shipped translation catalogs: `en`, `es`, `fr`, `it`, `de`, `nl`, `pt`. Add `de`, `nl`, or `pt` to `web_ui.locales` to expose them.

The CSS stack, icon set and row-action display come from UiKit (`nowo_ui_kit.css_framework`, `icon_set`,
`row_actions_display`); the form theme from the host (`twig.form_themes`) and the FormKit `workflow` profile
(seeded with the classes of the UiKit stack when the host does not define it).

Every form type of the bundle (`WorkflowDefinitionFormType`, `WorkflowPlaceType`, `WorkflowTransitionType`,
`WorkflowMatchRuleType` and the embedded `PlaceMultiSelectType`) is a FormKit Type on the profile
`nowo_form_kit.profiles.workflow` (REQ-TWIG-005 rule 11). To change field classes or conventions, define that profile
in the host (the bundle then seeds nothing for it):

```yaml
# config/packages/nowo_form_kit.yaml
nowo_form_kit:
    profiles:
        workflow:
            alias: workflow
            translation_domain: NowoWorkflowBundle
            defaults:
                attr: { class: 'nowo-ui-input nowo-ui-input--full form-control' }
                row_attr: { class: 'mb-3' }
```

The place multiselects keep their own classes (`nowo-ui-input nowo-ui-input--full nowo-place-multiselect`; the
transitions page script enhances `.nowo-place-multiselect`).

## Standard Symfony host

Nothing to add to the recipe: attribute mapping on the default entity manager, definitions written through the
bundle's private entity manager, the role-based UI policy from `security.access_roles`, and
`runtime.flush_after_apply: false` (flush your subject after `apply*()`; see [USAGE.md](USAGE.md#standard-symfony-host)).

## DDD / hexagonal host

Opt-in keys: `doctrine.register_mapping: false` (map the shipped XML yourself, e.g. on a dedicated manager),
`doctrine.entity_manager: <that manager>`, `connection: <that manager>` (schema sync), `runtime.flush_after_apply:
false`, and your own `WorkflowUiAccessPolicyInterface` service aliased to the port. Full example in
[USAGE.md](USAGE.md#ddd--hexagonal-host).

## Flushing after apply: new installs and upgrades

`runtime.flush_after_apply` is `false` by default since 2.0 (REQ-ARCH-001 rule 6: a bundle never flushes the
application's entity manager): `apply*()` only changes the marking and your code flushes or saves the subject.

| Situation | Value used | What happens |
|-----------|------------|--------------|
| Key not set (2.0) | `false` | `apply*()` only changes the marking; your code flushes or saves the subject. |
| `false` (the 1.14 Flex recipe) | `false` | Same. |
| `true` | `true` | `apply*()` flushes the application's default entity manager after each transition (the 1.x default), including every change your code left pending. An explicit choice of the application, supported in 2.x without a notice. |

1.x applications that did not set the key flushed through the bundle: see UPGRADING.md "To 2.0.0" (data-loss
warning). `true` and `false` followed by your own flush leave the same database state (covered by
`PersistenceEquivalenceKernelTest`).

## Doctrine: the private entity manager

The workflow definitions (`WorkflowDefinition`, places, transitions, match rules) are read and written through a
**private entity manager** owned by the bundle (REQ-ARCH-001 rule 6; since 1.14, the only mode since 2.0). It is created on the connection, mapping
configuration and event manager of the source manager (`doctrine.entity_manager`, or the manager that maps the
entities), so the tables, the table prefix and your Doctrine listeners are unchanged. Its unit of work holds only
definition rows:

- saving a definition (admin UI, `nowo:workflow:seed-demo`) never commits a change your application left pending;
- a failed definition save closes only the private manager, which is created again on the next use; the bundle never
  resets one of your managers;
- the SQL filters enabled on the source manager (tenant, soft-delete…) are mirrored on every call;
- in a FrankenPHP worker (kernel reset false, REQ-RUNTIME-002) it is dropped at every outermost unit-of-work
  boundary: main request start and terminate, Messenger message received / handled / failed, outermost console
  command start and end (a nested command or a command inside a message keeps the outer unit); and at `kernel.reset`;
- after a rollback on its connection (doctrine/dbal 4 middleware on that connection only) its identity map is
  replaced at the next use, unless it still has pending changes, which are kept until flushed or the next boundary.
  When a mapping driver chain cannot be inspected at build time, the source is resolved at runtime
  (`getManagerForClass()`) and the middleware is on the connection of every manager that may be picked (1.14.1);
- a Doctrine `onClear` listener that throws while a boundary drops the private manager is logged as a warning and never
  breaks the boundary (1.14.1).

The connection is shared: a transaction your code opens around a bundle call includes the bundle's writes.
Unflushed `save($definition, false)` / `remove($definition, false)` changes kept across a rollback of your transaction
are not supported (flush right away inside your own transactions). Changes still pending when a boundary drops the
private manager are logged as a warning (entity classes and count).
`WorkflowDefinitionRepository` returns entities managed by the private manager: change and persist them through the
bundle (admin UI) or with `$repository->save($definition)` / `remove()` (1.14), not through your own manager. One of
your entities that points at a definition takes `$yourManager->getReference(WorkflowDefinition::class, $id)`, never the
instance a bundle service returned.

The application's subjects (the objects a workflow applies to) are never in the private manager: they stay in your
manager, and `runtime.flush_after_apply` decides who flushes them.

### Keys removed in 2.0

Setting one fails the build with its replacement (deprecated since 1.9; `environments` since 1.8):

| Removed | Use instead |
| --- | --- |
| `enabled` | `web_ui.enabled` |
| `ui.path` | `web_ui.path_prefix` |
| `ui.layout_template` | `web_ui.layout_template` with a layout rendering the canonical blocks, or `nowo_ui_kit.layouts.admin` |
| `ui.css_framework` | `nowo_ui_kit.css_framework` |
| `ui.icon_set` | `nowo_ui_kit.icon_set` |
| `ui.list_page_size`, `ui.default_locale`, `ui.locales` | `web_ui.list_page_size`, `web_ui.default_locale`, `web_ui.locales` |
| `ui.required_roles` | `security.access_roles` |
| `environments` | register the bundle per environment in `config/bundles.php` |
| `doctrine.private_entity_manager: false` | nothing: the private entity manager is the only mode |

The Twig globals `nowo_workflow_layout_template`, `nowo_workflow_css_framework`, `nowo_workflow_icon_set` and
`nowo_workflow_form_themes` were removed as well.

## Host layout integration (REQ-UI-003)

Preferred path — configure UiKit once, **do not** copy Workflow pages:

1. Point `nowo_ui_kit.layouts.admin` at your layout or a one-file bridge that renders the UiKit canonical blocks
   (`nowo_ui_document_title`, `nowo_ui_head`, `nowo_ui_styles`, `nowo_ui_page_header`, `nowo_ui_flashes`,
   `nowo_ui_content`, `nowo_ui_modals`, `nowo_ui_scripts`) and loads UiKit's `nowo-ui.css` / `nowo-ui-confirm.js`.
2. Theme `nowo_ui_kit.theme` (tokens + class map) once for every bundle.
3. Run `php bin/console assets:install` (the pages load `bundles/nowoworkflow/…` through the `nowo_workflow` asset package, see [INSTALLATION.md](INSTALLATION.md#layout-and-assets-uikit-page-contract)).

```yaml
# config/packages/nowo_ui_kit.yaml
nowo_ui_kit:
    css_framework: bootstrap5
    layouts:
        admin: 'layouts/admin.html.twig'
```

```twig
{# templates/layouts/admin.html.twig — bridge into the project base #}
{% extends 'base.html.twig' %}
{% block title %}{% block nowo_ui_document_title %}{% endblock %}{% endblock %}
{% block stylesheets %}
    <link rel="stylesheet" href="{{ asset('css/nowo-ui.css', 'nowo_ui_kit') }}">
    {{ nowo_ui_tokens() }}
    {{ parent() }}
    {% block nowo_ui_head %}{% endblock %}{% block nowo_ui_styles %}{% endblock %}
{% endblock %}
{% block body %}
    <main id="nowo-ui-content"{% if nowo_ui_bundle|default(null) %} data-nowo-ui-bundle="{{ nowo_ui_bundle }}"{% endif %}>
        {% block nowo_ui_page_header %}{% endblock %}
        {% block nowo_ui_flashes %}{{ include(nowo_ui_partial('flashes', nowo_ui_bundle|default(null)), {bundle: nowo_ui_bundle|default(null)}) }}{% endblock %}
        {% block nowo_ui_content %}{% endblock %}
    </main>
    {% block nowo_ui_modals %}{% endblock %}
{% endblock %}
{% block javascripts %}
    {{ parent() }}
    <script src="{{ asset('js/nowo-ui-confirm.js', 'nowo_ui_kit') }}" defer></script>
    {% block nowo_ui_scripts %}{% endblock %}
{% endblock %}
```

The demo (`demo/symfony8/templates/layouts/admin.html.twig`, `config/packages/nowo_ui_kit.yaml`) is a complete
example. Pages, data blocks, view models and assets: [TEMPLATES.md](TEMPLATES.md).

## Protecting the CRUD UI (REQ-UI-002)

Access is **deny-by-default**: with SecurityBundle present, `RoleBasedWorkflowUiAccessChecker` uses `security.access_roles`. Without SecurityBundle, container compilation fails unless `security.allow_unauthenticated: true` (demos/tests only) or a custom `security.access_checker` is set.

Also protect the path prefix with Symfony firewall `access_control`:

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/workflow, roles: ROLE_ADMIN }
```

See [SECURITY.md](SECURITY.md#protecting-the-crud-ui).

## Header search (SearchKit, 1.21)

One SearchKit group per subject ([USAGE](USAGE.md#header-search-the-workflow-requests-searchkit-121)). The groups are
registered only when `enabled` is true **and** SearchKit 1.10 or later is installed (PHP 8.3 or later; composer refuses
an older SearchKit, and the bundle registers nothing without `prepareItems()`). When the container is built, the
options are checked by shape: `*_field` names by pattern (letters, digits, `_`), service ids, routes, group keys (a
lower-case letter first, never `nowo_search_`, unique across subjects), the tenant and side-channel rules. Whether each
field is really a mapped field (not an association) of `subject_class` is checked against the entity metadata at
search time: a wrong name fails the search loudly (SearchKit drops the group and logs it).

```yaml
nowo_workflow:
    search_kit:
        enabled: false                   # true needs at least one subject
        subjects:
            <subject>:                   # key: a lower-case letter, then a-z, 0-9, _ (in the event and the resolver)
                group: ~                 # SearchKit group key (default workflow_<subject>)
                priority: 0              # tag priority among the SearchKit providers
                subject_class: ~         # the request entity (Doctrine ORM), required
                gate: ~                  # service id: WorkflowRequestSearchGateInterface, required
                title_resolver: ~        # service id: WorkflowRequestTitleResolverInterface (or title_field)
                narrower: ~              # service id: WorkflowRequestSearchNarrowerInterface (optional)
                narrower_max_values: 10000  # most values per field over every call (IN lists of 1000; at most 60000; 60000 in all, 32000 on SQLite); more = no group + warning
                id_field: id             # in the URL, the access event, the resolver and recents
                search_text_field: ~     # viewer-neutral text the host maintains (or title_field)
                title_field: ~           # shown without a resolver; searched without a search text
                status_field: status     # a place name or a string-backed enum column (its stored value is matched)
                tenant_field: ~          # compared with the gate's tenant in SQL (required unless single_tenant)
                single_tenant: false     # true: no tenant condition (never with tenant_field)
                archived_field: ~        # nullable: not null = never searched
                order_field: ~           # newest first (null: id_field)
                excluded_statuses: []    # stored statuses never searched (e.g. draft, cancelled; strings or integers)
                route: ~                 # one request, required
                route_id_parameter: id
                route_parameters: {}     # fixed parameters (strings or integers, e.g. {year: 2026})
                see_all_route: ~         # the requests list filtered by ?q= (null: no "see all")
                see_all_parameters: {}
                label: search.group.workflow_requests  # group label key
                label_domain: ~          # null: NowoWorkflowBundle
                status_label_domain: ~   # null: the stored status is shown
                status_label_prefix: ''
                icon: 'tabler:checklist'
                sensitive: true          # off while recents are kept without revalidation; needs a narrower or:
                accept_window_side_channel: false  # true: hidden rows may take places in the window (see below)
                max_candidates: 100      # 1–1000: rows read and checked per search (newest first)
                min_length: 0
```

A subject needs `search_text_field` or `title_field` (what is searched) and `title_resolver` or `title_field` (what is
shown). `search_text_field` must be viewer-neutral and never hold attachments, comments, justification, on-behalf
reasons or any other health or legal data.

A `sensitive` subject (the default) needs a `narrower` that filters in SQL what the viewer may not see, or an explicit
`accept_window_side_channel: true`: rows hidden only by the access event take places in the bounded candidate window,
so a viewer can notice them (fewer results, an inexact total). See
[USAGE](USAGE.md#sensitive-subjects-a-narrower-or-the-side-channel-accepted).

`single_tenant: true` means **every** request of the class is searched for every viewer the gate lets in (the access
event still decides each row): use it only when the application has one tenant.

Switch a group off or reorder it for every provider with SearchKit's own
`nowo_search_kit.groups.<group>: { enabled: false, priority: 60 }`.

## Runtime settings (REQ-RUNTIME-004)

Since 2.4.0 `web_ui.list_page_size` can be served by one port, `Nowo\WorkflowBundle\Settings\WorkflowConfigProviderInterface::current(): WorkflowConfig`. The consumer (`DashboardController` and `WorkflowDefinitionController`) asks it on every request, never when the container is built, so a value saved in the database applies to the next request without a cache clear or a worker restart (FrankenPHP worker mode, no kernel reset). `WorkflowConfig` validates every value: a provider is never trusted. The same list is exposed in code as `WorkflowSettings::SETTINGS` / `settings()`, and `WorkflowSettings::runtimeKeys()` lists the keys the port serves; a test keeps the table below in step with the configuration tree (every key is listed).

**Classification (REQ-RUNTIME-004 rule 6).** Only a plain display or business value is DB-capable: `list_page_size` (definitions per page on the dashboard and the definitions list). Everything else is env-only, read when the container is built and never from the database: resource limits, timeouts, rate limits and batch sizes; security controls (access, tenancy, encryption, data integrity or deletion); compile-time wiring (whether a service, listener, route, mapping or class exists, which class or service is used); and the UI values (labels, classes, templates, icons, locales), kept env-only for now. The bundle owns no secret that a database could hold.

### Served by the port (may come from the database)

| Key | Type and range | Default | Secret | Env-only | An invalid value |
| --- | --- | --- | --- | --- | --- |
| `list_page_size` (Instance Settings field of the `workflow` section; configuration `web_ui.list_page_size`) | int, 1..500 | the configured value | no | no | clamped (a stored `0` becomes `1`, so a stored value can never switch pagination off); a stored non-integer means no override |

An empty field keeps the configured value. A stored value replaces `web_ui.list_page_size` on every request; a configured `0` or a disabled pagination is never re-enabled or disabled by it where that is a separate env-only switch.

### Every setting

`Env-only` = read when the container is built, never from the database.

| Key | Type | Default | Secret | Env-only | Class and why |
| --- | --- | --- | --- | --- | --- |
| `audit.enabled` | bool | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `connection` | string | `default` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `doctrine.entity_manager` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `doctrine.mapping_type` | enum | `attribute` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `doctrine.private_entity_manager` | bool | `true` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `doctrine.register_mapping` | bool | `true` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `guards.max_automatic_transitions` | int | `10` | no | yes | resource limit / timeout / rate limit / batch size |
| `guards.permission_checker` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `guards.variables_provider` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `metadata.places.*.editable_when_locked` | bool | `false` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.places.*.item_type` | enum | `string` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.places.*.label` | string | - | no | yes | UI value kept env-only for now (owner question) |
| `metadata.places.*.max` | float | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.places.*.max_items` | int | - | no | yes | resource limit / timeout / rate limit / batch size |
| `metadata.places.*.max_length` | int | - | no | yes | resource limit / timeout / rate limit / batch size |
| `metadata.places.*.min` | float | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.places.*.required` | bool | `false` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.places.*.type` | enum | `string` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.transitions.*.editable_when_locked` | bool | `false` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.transitions.*.item_type` | enum | `string` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.transitions.*.label` | string | - | no | yes | UI value kept env-only for now (owner question) |
| `metadata.transitions.*.max` | float | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.transitions.*.max_items` | int | - | no | yes | resource limit / timeout / rate limit / batch size |
| `metadata.transitions.*.max_length` | int | - | no | yes | resource limit / timeout / rate limit / batch size |
| `metadata.transitions.*.min` | float | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.transitions.*.required` | bool | `false` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `metadata.transitions.*.type` | enum | `string` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `runtime.concurrency.default` | enum | `lock` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `runtime.concurrency.retry_after` | int | `1` | no | yes | resource limit / timeout / rate limit / batch size |
| `runtime.concurrency.workflows` | list | `[]` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `runtime.flush_after_apply` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.enabled` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.accept_window_side_channel` | bool | `false` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.archived_field` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.excluded_statuses` | list | `[]` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.gate` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.group` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.icon` | string | `tabler:checklist` | no | yes | UI value kept env-only for now (owner question) |
| `search_kit.subjects.*.id_field` | string | `id` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.label` | string | `search.group.workflow_requests` | no | yes | UI value kept env-only for now (owner question) |
| `search_kit.subjects.*.label_domain` | string | - | no | yes | UI value kept env-only for now (owner question) |
| `search_kit.subjects.*.max_candidates` | int | `100` | no | yes | resource limit / timeout / rate limit / batch size |
| `search_kit.subjects.*.min_length` | int | `0` | no | yes | resource limit / timeout / rate limit / batch size |
| `search_kit.subjects.*.narrower` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.narrower_max_values` | int | `10000` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.order_field` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.priority` | int | `0` | no | yes | UI value kept env-only for now (owner question) |
| `search_kit.subjects.*.route` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.route_id_parameter` | string | `id` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.route_parameters` | list | `[]` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.search_text_field` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.see_all_parameters` | list | `[]` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.see_all_route` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.sensitive` | bool | `true` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.single_tenant` | bool | `false` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.status_field` | string | `status` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.status_label_domain` | string | - | no | yes | UI value kept env-only for now (owner question) |
| `search_kit.subjects.*.status_label_prefix` | string | `''` | no | yes | UI value kept env-only for now (owner question) |
| `search_kit.subjects.*.subject_class` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.tenant_field` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `search_kit.subjects.*.title_field` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `search_kit.subjects.*.title_resolver` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `security.access_checker` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `security.access_roles` | list | `["ROLE_ADMIN"]` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `security.allow_unauthenticated` | bool | `false` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `table_prefix` | string | `workflow_` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `tenancy.actor_provider` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `tenancy.label_domains` | list | `["messages", "workflows"]` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `tenancy.lock_clone_structure` | bool | `false` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `tenancy.subject_classes` | list | `[]` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `tenancy.subject_reference_resolver` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `tenancy.tenant_resolver` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `tenancy.ui.action_checker` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `tenancy.ui.tenant_resolver` | string | - | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `timers.actor` | string | `workflow_timer` | no | yes | security control (access, tenancy, encryption, data integrity or deletion) |
| `timers.batch_size` | int | `100` | no | yes | resource limit / timeout / rate limit / batch size |
| `timers.enabled` | bool | `false` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `timers.lease_seconds` | int | `300` | no | yes | resource limit / timeout / rate limit / batch size |
| `timers.max_attempts` | int | `5` | no | yes | resource limit / timeout / rate limit / batch size |
| `timers.max_overdue_hours` | int | `0` | no | yes | resource limit / timeout / rate limit / batch size |
| `timers.retry_after` | int | `60` | no | yes | resource limit / timeout / rate limit / batch size |
| `timers.subject_loader` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.default_locale` | string | `en` | no | yes | UI value kept env-only for now (owner question) |
| `web_ui.enabled` | bool | `true` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.layout_template` | string | - | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.list_page_size` | int | `20` | no | **no** | display / business value (DB-capable) (DB-capable) |
| `web_ui.locales` | list | `["en", "es", "fr", "it"]` | no | yes | UI value kept env-only for now (owner question) |
| `web_ui.path_prefix` | string | `/workflow` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.templates.dashboard` | string | `@NowoWorkflowBundle/dashboard/index.html.twig` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.templates.edit` | string | `@NowoWorkflowBundle/workflow_definition/edit.html.twig` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.templates.flow_detail` | string | `@NowoWorkflowBundle/workflow_definition/flow_detail.html.twig` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.templates.index` | string | `@NowoWorkflowBundle/workflow_definition/index.html.twig` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.templates.new` | string | `@NowoWorkflowBundle/workflow_definition/form.html.twig` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `web_ui.templates.show` | string | `@NowoWorkflowBundle/workflow_definition/show.html.twig` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |
| `runtime_settings.source` | enum | `config` | no | yes | compile-time wiring: whether a service, listener, route, mapping or class exists, or which one |

### Serving it from the database

- **Do nothing**: the configuration serves the value, exactly as before.
- **Instance Settings** (`nowo-tech/instance-settings-bundle` `^1.25` installed and enabled):

  ```yaml
  nowo_workflow:
      runtime_settings:
          source: instance_settings
  ```

  The `workflow` section appears in the settings admin (translated). A field left empty keeps the configured value; a stored value outside 1..500 is clamped and a non-integer is ignored; a store that cannot be read falls back to the configuration (the warning carries the exception class only). Without the bundle the build fails.
- **Your own store**: alias the port to your service (no other override is needed):

  ```yaml
  services:
      Nowo\WorkflowBundle\Settings\WorkflowConfigProviderInterface: '@App\Settings\DbWorkflowConfigProvider'
  ```

  Return a `WorkflowConfig`; it validates the values again. Keep the implementation worker-safe: no memo across requests, or reset it on `kernel.reset`.
