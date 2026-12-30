# NowoWorkflowBundle

[![CI](https://github.com/nowo-tech/WorkflowBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/WorkflowBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/workflow-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/workflow-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/workflow-bundle.svg)](https://packagist.org/packages/nowo-tech/workflow-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/WorkflowBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/WorkflowBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Give it a star on GitHub! It helps us maintain and improve the project.

Define Symfony Workflow state machines and workflows in the database, manage them with a built-in CRUD UI, and execute transitions at runtime through `DatabaseWorkflowRegistry` and `WorkflowApplicator`.

> 📋 **Compatible with Symfony 7.4+ (PHP 8.2+) and 8.x (PHP 8.4+)** — tested on Symfony **7.4**, **8.0**, and **8.1+**.

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**.

<table>
  <tr>
    <td align="center" width="33%">
      <img src="docs/images/demo/definitions.webp" alt="Workflow definitions list in the demo admin: name, slug, match rules (default badge), priority, place and transition counts, view/edit/delete actions" />
      <br /><sub>Definitions list — match rules, priority and row actions</sub>
    </td>
    <td align="center" width="33%">
      <img src="docs/images/demo/flow-diagram.webp" alt="Definition detail page with the flow diagram of a branching state machine, return/loop transitions, definition, runtime binding and match rules cards" />
      <br /><sub>Definition detail — flow diagram of a branching state machine</sub>
    </td>
    <td align="center" width="33%">
      <img src="docs/images/demo/transition-editor.webp" alt="Transitions tab of the definition editor with the Edit transition dialog open: name, label and searchable from / to place selects" />
      <br /><sub>Transitions editor — dialog with searchable from / to places</sub>
    </td>
  </tr>
</table>

## Features

- Persist workflow definitions (places, transitions, subject class, marking property) in Doctrine
- Configurable Doctrine `table_prefix` for table and constraint names
- Built-in admin UI at `/workflow` (configurable path), protected by default via `security.access_roles` / `WorkflowUiAccessPolicyInterface`
- Admin pages on the UiKit 2.1 page contract (REQ-UI-003): list, show, form, settings and dashboard scaffolds themed once by the host (`nowo_ui_kit.layouts` / `nowo_ui_kit.theme`), flow diagram and collection editors on native `<dialog>`s, no CDN assets — see [Templates](docs/TEMPLATES.md)
- Configurable `web_ui.path_prefix`, `web_ui.layout_template`, `web_ui.templates.<page>` and `web_ui.list_page_size`
- UI translations for `en`, `es`, `fr`, `it`, `de`, `nl`, `pt` (enable extra locales in `web_ui.locales`)
- Runtime resolution via `DatabaseWorkflowRegistry` (Symfony Workflow component)
- `WorkflowRuntimeInterface` / `WorkflowApplicator` to apply transitions (your code persists the subject; `runtime.flush_after_apply: true` lets the bundle flush it)
- Optional header search (SearchKit 1.10+, PHP 8.3+): one group per request type finds your workflow requests by a search text and their status, only those your access rules let the viewer see — see [Usage](docs/USAGE.md#header-search-the-workflow-requests-searchkit-121)
- Demo with order approval (state machine) and document review (parallel workflow)
- FrankenPHP worker mode: Supported (including kernel not reset between requests; see [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md) and [Worker audit](docs/FRANKENPHP-WORKER-AUDIT.md))

## Quick start

```bash
composer require nowo-tech/workflow-bundle
```

```yaml
# config/packages/nowo_workflow.yaml
nowo_workflow:
    web_ui:
        path_prefix: '/workflow'
        # layout_template: null → nowo_ui_kit.layouts.admin (your layout / bridge, set once in UiKit)
    security:
        access_roles: [ROLE_ADMIN]
```

```bash
php bin/console nowo:workflow:sync-schema
php bin/console nowo:workflow:seed-demo   # optional sample definitions
```

## Demo

```bash
make -C demo up-symfony8
```

Open http://localhost:8022 — try the CRUD at `/workflow` and playgrounds for orders/documents.

Playwright e2e and the README screenshots (REQ-DEMO-013): `make -C demo/symfony8 test-e2e` and
`make -C demo/symfony8 demo-screenshots` (after `make -C demo/symfony8 reset-demo`).

Smoke check (boot + HTTP 200):

```bash
make demo-smoke
```

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [Usage: standard Symfony host](docs/USAGE.md#standard-symfony-host)
- [Usage: DDD / hexagonal host](docs/USAGE.md#ddd--hexagonal-host)
- [Multitenant workflows](docs/MULTITENANCY.md) (1.15: per-organization definitions, versions, guards, audit)
- [Concurrency](docs/CONCURRENCY.md) (safe concurrent applies, conflict codes, REQ-RUNTIME-003)
- [Architecture](docs/ARCHITECTURE.md) (ports, SPI, events, standard Symfony and DDD hosts, REQ-ARCH-001)
- [Templates (UiKit page contract)](docs/TEMPLATES.md)
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [FrankenPHP worker audit (no kernel reset)](docs/FRANKENPHP-WORKER-AUDIT.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)

## Tests and coverage

| Area | Coverage / status |
|------|-------------------|
| PHP | 100% (statement coverage gate: `make coverage-check` and `composer test-coverage-100` in CI) |
| TS/JS | N/A (the only shipped script, `src/Resources/public/js/nowo-workflow.js`, is hand-written and has no Vitest suite; the admin UI is exercised by the demo Playwright e2e under `demo/symfony8/e2e`) |
| Python | N/A |

Tests summary: PHPUnit unit and integration suites (`tests/Unit`, `tests/Integration`).

```bash
make test
make test-coverage
```

## License

The MIT License (MIT). See [LICENSE](LICENSE).
