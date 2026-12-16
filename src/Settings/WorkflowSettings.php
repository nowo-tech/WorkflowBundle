<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Settings;

/**
 * Declared settings of the bundle (REQ-RUNTIME-004 rule 5), the same list as the table in docs/CONFIGURATION.md: every
 * leaf of the `nowo_workflow` configuration tree (a test keeps the two in step).
 *
 * - `source: port`: runtime settings served by {@see WorkflowConfigProviderInterface}; they may come from the database
 *   (`env_only` false). `key` is the Instance Settings field name (section {@see self::SECTION}); `config` is the
 *   configuration path whose value applies when no override is stored.
 * - `source: config`: env-only settings (`env_only` true), read from the bundle configuration when the container is
 *   built and never from the database. `why` is the REQ-RUNTIME-004 rule 6 class of the exclusion.
 *
 * `config` is the `nowo_workflow` configuration path (`*` is a prototype key; list and map nodes are one setting). The bundle
 * owns no secret a database could hold, so no setting is flagged secret.
 */
final class WorkflowSettings
{
    /** Instance Settings section name of the runtime settings (key prefix `workflow.`). */
    public const SECTION = 'workflow';

    public const LIST_PAGE_SIZE = 'list_page_size';

    /** {@see self::SETTINGS} `source` of the settings served by {@see WorkflowConfigProviderInterface}. */
    public const SOURCE_PORT = 'port';

    /** {@see self::SETTINGS} `source` of the env-only settings. */
    public const SOURCE_CONFIG = 'config';

    /** Plain display or business value: DB-capable. */
    public const WHY_DISPLAY = 'display';

    /** Compile-time wiring: whether a service, listener, route, mapping or class exists, or which one. */
    public const WHY_WIRING = 'wiring';

    /** Security control (access, tenancy, encryption, data integrity or deletion). */
    public const WHY_SECURITY = 'security';

    /** Resource limit, timeout, rate limit or batch size. */
    public const WHY_LIMIT = 'limit';

    /** UI value (labels, classes, templates, icons, locales) kept env-only for now (owner question). */
    public const WHY_UI = 'ui';

    /**
     * Every setting: type, default, secret, env_only, source, configuration path and the class of the setting.
     *
     * @var array<string, array{type: string, default: array<mixed>|bool|int|string|null, secret: bool, env_only: bool, source: string, config: string, why: string}>
     */
    public const SETTINGS = [
        'audit.enabled'                                    => ['type' => 'bool', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'audit.enabled', 'why' => self::WHY_WIRING],
        'connection'                                       => ['type' => 'string', 'default' => 'default', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'connection', 'why' => self::WHY_WIRING],
        'doctrine.entity_manager'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.entity_manager', 'why' => self::WHY_WIRING],
        'doctrine.mapping_type'                            => ['type' => 'enum', 'default' => 'attribute', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.mapping_type', 'why' => self::WHY_WIRING],
        'doctrine.private_entity_manager'                  => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.private_entity_manager', 'why' => self::WHY_WIRING],
        'doctrine.register_mapping'                        => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'doctrine.register_mapping', 'why' => self::WHY_WIRING],
        'guards.max_automatic_transitions'                 => ['type' => 'int', 'default' => 10, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'guards.max_automatic_transitions', 'why' => self::WHY_LIMIT],
        'guards.permission_checker'                        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'guards.permission_checker', 'why' => self::WHY_SECURITY],
        'guards.variables_provider'                        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'guards.variables_provider', 'why' => self::WHY_WIRING],
        'metadata.places.*.editable_when_locked'           => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.editable_when_locked', 'why' => self::WHY_SECURITY],
        'metadata.places.*.item_type'                      => ['type' => 'enum', 'default' => 'string', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.item_type', 'why' => self::WHY_SECURITY],
        'metadata.places.*.label'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.label', 'why' => self::WHY_UI],
        'metadata.places.*.max'                            => ['type' => 'float', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.max', 'why' => self::WHY_SECURITY],
        'metadata.places.*.max_items'                      => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.max_items', 'why' => self::WHY_LIMIT],
        'metadata.places.*.max_length'                     => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.max_length', 'why' => self::WHY_LIMIT],
        'metadata.places.*.min'                            => ['type' => 'float', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.min', 'why' => self::WHY_SECURITY],
        'metadata.places.*.required'                       => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.required', 'why' => self::WHY_SECURITY],
        'metadata.places.*.type'                           => ['type' => 'enum', 'default' => 'string', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.places.*.type', 'why' => self::WHY_SECURITY],
        'metadata.transitions.*.editable_when_locked'      => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.editable_when_locked', 'why' => self::WHY_SECURITY],
        'metadata.transitions.*.item_type'                 => ['type' => 'enum', 'default' => 'string', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.item_type', 'why' => self::WHY_SECURITY],
        'metadata.transitions.*.label'                     => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.label', 'why' => self::WHY_UI],
        'metadata.transitions.*.max'                       => ['type' => 'float', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.max', 'why' => self::WHY_SECURITY],
        'metadata.transitions.*.max_items'                 => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.max_items', 'why' => self::WHY_LIMIT],
        'metadata.transitions.*.max_length'                => ['type' => 'int', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.max_length', 'why' => self::WHY_LIMIT],
        'metadata.transitions.*.min'                       => ['type' => 'float', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.min', 'why' => self::WHY_SECURITY],
        'metadata.transitions.*.required'                  => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.required', 'why' => self::WHY_SECURITY],
        'metadata.transitions.*.type'                      => ['type' => 'enum', 'default' => 'string', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'metadata.transitions.*.type', 'why' => self::WHY_SECURITY],
        'runtime.concurrency.default'                      => ['type' => 'enum', 'default' => 'lock', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime.concurrency.default', 'why' => self::WHY_SECURITY],
        'runtime.concurrency.retry_after'                  => ['type' => 'int', 'default' => 1, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime.concurrency.retry_after', 'why' => self::WHY_LIMIT],
        'runtime.concurrency.workflows'                    => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime.concurrency.workflows', 'why' => self::WHY_SECURITY],
        'runtime.flush_after_apply'                        => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime.flush_after_apply', 'why' => self::WHY_WIRING],
        'search_kit.enabled'                               => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.enabled', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.accept_window_side_channel' => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.accept_window_side_channel', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.archived_field'             => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.archived_field', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.excluded_statuses'          => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.excluded_statuses', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.gate'                       => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.gate', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.group'                      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.group', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.icon'                       => ['type' => 'string', 'default' => 'tabler:checklist', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.icon', 'why' => self::WHY_UI],
        'search_kit.subjects.*.id_field'                   => ['type' => 'string', 'default' => 'id', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.id_field', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.label'                      => ['type' => 'string', 'default' => 'search.group.workflow_requests', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.label', 'why' => self::WHY_UI],
        'search_kit.subjects.*.label_domain'               => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.label_domain', 'why' => self::WHY_UI],
        'search_kit.subjects.*.max_candidates'             => ['type' => 'int', 'default' => 100, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.max_candidates', 'why' => self::WHY_LIMIT],
        'search_kit.subjects.*.min_length'                 => ['type' => 'int', 'default' => 0, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.min_length', 'why' => self::WHY_LIMIT],
        'search_kit.subjects.*.narrower'                   => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.narrower', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.narrower_max_values'        => ['type' => 'int', 'default' => 10000, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.narrower_max_values', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.order_field'                => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.order_field', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.priority'                   => ['type' => 'int', 'default' => 0, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.priority', 'why' => self::WHY_UI],
        'search_kit.subjects.*.route'                      => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.route', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.route_id_parameter'         => ['type' => 'string', 'default' => 'id', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.route_id_parameter', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.route_parameters'           => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.route_parameters', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.search_text_field'          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.search_text_field', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.see_all_parameters'         => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.see_all_parameters', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.see_all_route'              => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.see_all_route', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.sensitive'                  => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.sensitive', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.single_tenant'              => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.single_tenant', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.status_field'               => ['type' => 'string', 'default' => 'status', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.status_field', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.status_label_domain'        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.status_label_domain', 'why' => self::WHY_UI],
        'search_kit.subjects.*.status_label_prefix'        => ['type' => 'string', 'default' => '', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.status_label_prefix', 'why' => self::WHY_UI],
        'search_kit.subjects.*.subject_class'              => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.subject_class', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.tenant_field'               => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.tenant_field', 'why' => self::WHY_SECURITY],
        'search_kit.subjects.*.title_field'                => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.title_field', 'why' => self::WHY_WIRING],
        'search_kit.subjects.*.title_resolver'             => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'search_kit.subjects.*.title_resolver', 'why' => self::WHY_WIRING],
        'security.access_checker'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'security.access_checker', 'why' => self::WHY_SECURITY],
        'security.access_roles'                            => ['type' => 'list', 'default' => ['ROLE_ADMIN'], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'security.access_roles', 'why' => self::WHY_SECURITY],
        'security.allow_unauthenticated'                   => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'security.allow_unauthenticated', 'why' => self::WHY_SECURITY],
        'table_prefix'                                     => ['type' => 'string', 'default' => 'workflow_', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'table_prefix', 'why' => self::WHY_WIRING],
        'tenancy.actor_provider'                           => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.actor_provider', 'why' => self::WHY_SECURITY],
        'tenancy.label_domains'                            => ['type' => 'list', 'default' => ['messages', 'workflows'], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.label_domains', 'why' => self::WHY_SECURITY],
        'tenancy.lock_clone_structure'                     => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.lock_clone_structure', 'why' => self::WHY_SECURITY],
        'tenancy.subject_classes'                          => ['type' => 'list', 'default' => [], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.subject_classes', 'why' => self::WHY_SECURITY],
        'tenancy.subject_reference_resolver'               => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.subject_reference_resolver', 'why' => self::WHY_SECURITY],
        'tenancy.tenant_resolver'                          => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.tenant_resolver', 'why' => self::WHY_SECURITY],
        'tenancy.ui.action_checker'                        => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.ui.action_checker', 'why' => self::WHY_SECURITY],
        'tenancy.ui.tenant_resolver'                       => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'tenancy.ui.tenant_resolver', 'why' => self::WHY_SECURITY],
        'timers.actor'                                     => ['type' => 'string', 'default' => 'workflow_timer', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'timers.actor', 'why' => self::WHY_SECURITY],
        'timers.batch_size'                                => ['type' => 'int', 'default' => 100, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'timers.batch_size', 'why' => self::WHY_LIMIT],
        'timers.enabled'                                   => ['type' => 'bool', 'default' => false, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'timers.enabled', 'why' => self::WHY_WIRING],
        'timers.lease_seconds'                             => ['type' => 'int', 'default' => 300, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'timers.lease_seconds', 'why' => self::WHY_LIMIT],
        'timers.max_attempts'                              => ['type' => 'int', 'default' => 5, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'timers.max_attempts', 'why' => self::WHY_LIMIT],
        'timers.max_overdue_hours'                         => ['type' => 'int', 'default' => 0, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'timers.max_overdue_hours', 'why' => self::WHY_LIMIT],
        'timers.retry_after'                               => ['type' => 'int', 'default' => 60, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'timers.retry_after', 'why' => self::WHY_LIMIT],
        'timers.subject_loader'                            => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'timers.subject_loader', 'why' => self::WHY_WIRING],
        'web_ui.default_locale'                            => ['type' => 'string', 'default' => 'en', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.default_locale', 'why' => self::WHY_UI],
        'web_ui.enabled'                                   => ['type' => 'bool', 'default' => true, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.enabled', 'why' => self::WHY_WIRING],
        'web_ui.layout_template'                           => ['type' => 'string', 'default' => null, 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.layout_template', 'why' => self::WHY_WIRING],
        'list_page_size'                                   => ['type' => 'int', 'default' => 20, 'secret' => false, 'env_only' => false, 'source' => self::SOURCE_PORT, 'config' => 'web_ui.list_page_size', 'why' => self::WHY_DISPLAY],
        'web_ui.locales'                                   => ['type' => 'list', 'default' => ['en', 'es', 'fr', 'it'], 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.locales', 'why' => self::WHY_UI],
        'web_ui.path_prefix'                               => ['type' => 'string', 'default' => '/workflow', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.path_prefix', 'why' => self::WHY_WIRING],
        'web_ui.templates.dashboard'                       => ['type' => 'string', 'default' => '@NowoWorkflowBundle/dashboard/index.html.twig', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.templates.dashboard', 'why' => self::WHY_WIRING],
        'web_ui.templates.edit'                            => ['type' => 'string', 'default' => '@NowoWorkflowBundle/workflow_definition/edit.html.twig', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.templates.edit', 'why' => self::WHY_WIRING],
        'web_ui.templates.flow_detail'                     => ['type' => 'string', 'default' => '@NowoWorkflowBundle/workflow_definition/flow_detail.html.twig', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.templates.flow_detail', 'why' => self::WHY_WIRING],
        'web_ui.templates.index'                           => ['type' => 'string', 'default' => '@NowoWorkflowBundle/workflow_definition/index.html.twig', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.templates.index', 'why' => self::WHY_WIRING],
        'web_ui.templates.new'                             => ['type' => 'string', 'default' => '@NowoWorkflowBundle/workflow_definition/form.html.twig', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.templates.new', 'why' => self::WHY_WIRING],
        'web_ui.templates.show'                            => ['type' => 'string', 'default' => '@NowoWorkflowBundle/workflow_definition/show.html.twig', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'web_ui.templates.show', 'why' => self::WHY_WIRING],
        'runtime_settings.source'                          => ['type' => 'enum', 'default' => 'config', 'secret' => false, 'env_only' => true, 'source' => self::SOURCE_CONFIG, 'config' => 'runtime_settings.source', 'why' => self::WHY_WIRING],
    ];

    /**
     * Every declared setting.
     *
     * @return array<string, array{type: string, default: array<mixed>|bool|int|string|null, secret: bool, env_only: bool, source: string, config: string, why: string}>
     */
    public static function settings(): array
    {
        return self::SETTINGS;
    }

    /**
     * Keys (Instance Settings field names) of the settings the port serves.
     *
     * @return list<string>
     */
    public static function runtimeKeys(): array
    {
        $keys = [];
        foreach (self::SETTINGS as $key => $setting) {
            if ($setting['source'] === self::SOURCE_PORT) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
