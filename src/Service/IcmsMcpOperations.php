<?php

declare(strict_types=1);

namespace Drupal\icms_mcp\Service;

use Drupal\icms_mcp\Catalog\IcmsCatalogBuilder;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * ICMS MCP operations — catalog/validate/import/lookup business logic.
 *
 * Transport-agnostic: the mcp_server #[Tool] plugins
 * (src/Plugin/mcp_server/Tool/) are thin adapters over this service.
 * execute() returns RAW result arrays — the transport applies its own
 * envelope.
 *
 * Configurable site state (\Drupal::state()):
 *   - icms_mcp.source_key_field: defaults to `field_icms_source_key`.
 *   - icms_mcp.layouts_field: defaults to `field_icms_paragraphs`.
 */
final class IcmsMcpOperations {

  /**
   * Default field name on icms_page that stores the agent idempotence_key.
   * Override via state('icms_mcp.source_key_field').
   */
  public const DEFAULT_SOURCE_KEY_FIELD = 'field_icms_source_key';

  /**
   * Default entity_reference_revisions field that holds layout paragraphs.
   * Override via state('icms_mcp.layouts_field').
   */
  public const DEFAULT_LAYOUTS_FIELD = 'field_icms_paragraphs';

  /**
   * ICMS node base field (ICMS-768, unreleased): TRUE when each translation owns its paragraphs.
   *
   * Installed by icms_core_logic (ICMS-768). The default-language import sets
   * it from `node.attributes` like any other field; `writeTranslations`
   * requires it before writing a detached translation.
   */
  public const DETACHED_CONTENT_FLAG = 'icms_detached_content';

  /**
   * URI of a menu item that is a parent only — Drupal's unrouted "<nolink>".
   *
   * Given to an imported parent whose own page is missing on the target, so
   * its children keep their place in the tree.
   */
  protected const PLACEHOLDER_LINK_URI = 'route:<nolink>';

  /**
   * Seconds a per-page import lock is held (a large page with many
   * paragraphs and translations takes a few seconds; this is the ceiling
   * before the lock is considered stale).
   */
  protected const IMPORT_LOCK_TIMEOUT = 120.0;

  /**
   * Assets skipped during the current import, as human-readable warnings.
   *
   * One unusable file must cost that file, not the page: before this, a
   * single mp3 pointed at an image field, or a site-relative URL, aborted
   * the whole node and every other field on it was lost with it.
   */
  protected array $mediaWarnings = [];

  /**
   * Path aliases of the current import that were not kept, as warnings.
   */
  protected array $aliasWarnings = [];

  /**
   * Link values of the current import that were left out, as warnings.
   */
  protected array $linkWarnings = [];

  /**
   * Redirects of the current import that were not written, as warnings.
   */
  protected array $redirectWarnings = [];

  /**
   * Option warnings of the current import (validation's `unknown_option` /
   * `invalid_option_value`): reported with the result, never a refusal.
   */
  protected array $optionWarnings = [];

  /**
   * Layout paragraphs created by the running import, in sequence order:
   * `{sequence, id, revision_id}`. The migrator's post-import pass turns an
   * in-page anchor into `#<paragraph id>`, which only exists after the write.
   */
  protected array $paragraphReport = [];

  /**
   * Media resolved by the running import (default language and translations):
   * `{sourceUrl, mediaId, bundle, fileUrl, fileUrlAbsolute}`, keyed by source
   * URL. `fileUrl` is root-relative; a document link in text is rewritten to
   * it by the post-import pass.
   */
  protected array $mediaReport = [];

  /**
   * Paragraph translations whose published state the handoff set explicitly.
   */
  protected int $paragraphStatusApplied = 0;

  /**
   * Per-language paragraph publication states the target could not apply
   * because `status` is not translatable on the bundle (see
   * translateParagraphRecursive).
   */
  protected int $paragraphStatusSkipped = 0;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected EntityFieldManagerInterface $fieldManager,
    protected Connection $database,
    protected StateInterface $state,
    protected LoggerInterface $logger,
    protected TimeInterface $time,
    protected ClientInterface $httpClient,
    protected FileSystemInterface $fileSystem,
    protected IcmsCatalogBuilder $catalogBuilder,
    protected LockBackendInterface $lock,
    protected ?LanguageManagerInterface $languageManager = NULL,
    protected ?FileUrlGeneratorInterface $fileUrlGenerator = NULL,
    protected ?ModuleHandlerInterface $moduleHandler = NULL,
  ) {}

  /**
   * {@inheritdoc}
   *
   * MCP ToolsCall passes the sanitized tool name (lowercase, underscores)
   * — see McpJsonRpcMethod\ToolsCall::execute(). Accept md5() too in case
   * a future caller follows the older docs at drupalmcp.io.
   */
  public function execute(string $toolId, mixed $arguments): array {
    try {
      if ($toolId === 'get_icms_catalog' || $toolId === md5('get_icms_catalog')) {
        return $this->doGetCatalog();
      }
      if ($toolId === 'get_icms_layout_examples' || $toolId === md5('get_icms_layout_examples')) {
        return \Drupal::service('icms_mcp.layout_example_index')->build(
          $this->layoutsFieldName(),
          is_array($arguments['bundles'] ?? NULL) ? $arguments['bundles'] : [],
          (string) ($arguments['langcode'] ?? ''),
          (int) ($arguments['max_pages'] ?? 60),
        );
      }
      if ($toolId === 'get_frontend_theme_files' || $toolId === md5('get_frontend_theme_files')) {
        return $this->doGetFrontendThemeFiles();
      }
      if ($toolId === 'get_icms_component_contract' || $toolId === md5('get_icms_component_contract')) {
        return $this->catalogBuilder->buildComponentContracts(
          (string) ($arguments['entity_type'] ?? ''),
          is_array($arguments['bundles'] ?? NULL) ? $arguments['bundles'] : [],
          (bool) ($arguments['include_children'] ?? TRUE),
        );
      }
      if ($toolId === 'validate_pivot' || $toolId === md5('validate_pivot')) {
        $pivot = $arguments['pivot'] ?? [];
        $log_uri = $this->logReceivedPivot('validate_pivot', $pivot);
        $result = $this->doValidatePivot($pivot);
        if ($log_uri !== NULL) {
          $result['pivot_log_uri'] = $log_uri;
        }
        return $result;
      }
      if ($toolId === 'import_taxonomy_terms' || $toolId === md5('import_taxonomy_terms')) {
        return $this->doImportTaxonomyTerms(
          (string) ($arguments['vocabulary'] ?? ''),
          is_array($arguments['terms'] ?? NULL) ? $arguments['terms'] : [],
        );
      }
      if ($toolId === 'import_users' || $toolId === md5('import_users')) {
        return $this->doImportUsers(
          is_array($arguments['users'] ?? NULL) ? $arguments['users'] : [],
          is_array($arguments['role_mapping'] ?? NULL) ? $arguments['role_mapping'] : [],
        );
      }
      if ($toolId === 'import_webforms' || $toolId === md5('import_webforms')) {
        return $this->doImportWebforms(
          is_array($arguments['webforms'] ?? NULL) ? $arguments['webforms'] : [],
          (bool) ($arguments['include_submissions'] ?? TRUE),
        );
      }
      if ($toolId === 'import_menu_links' || $toolId === md5('import_menu_links')) {
        return $this->doImportMenuLinks(
          (string) ($arguments['menu'] ?? ''),
          is_array($arguments['links'] ?? NULL) ? $arguments['links'] : [],
          (string) ($arguments['source_base_url'] ?? ''),
        );
      }
      if ($toolId === 'import_pivot' || $toolId === md5('import_pivot')) {
        $pivot = $arguments['pivot'] ?? [];
        $log_uri = $this->logReceivedPivot('import_pivot', $pivot);
        $result = $this->doImportPivot(
          $pivot,
          (bool) ($arguments['dry_run'] ?? FALSE),
          (bool) ($arguments['approve'] ?? FALSE),
        );
        if ($log_uri !== NULL) {
          $result['pivot_log_uri'] = $log_uri;
        }
        return $result;
      }
      if ($toolId === 'lookup_existing_node' || $toolId === md5('lookup_existing_node')) {
        return $this->doLookupExistingNode(
          (string) ($arguments['source_url'] ?? ''),
          (string) ($arguments['path_alias'] ?? ''),
          (string) ($arguments['langcode'] ?? ''),
          (string) ($arguments['bundle'] ?? ''),
          (bool) ($arguments['is_front_page'] ?? FALSE),
        );
      }
      if ($toolId === 'rewrite_node_links' || $toolId === md5('rewrite_node_links')) {
        return $this->doRewriteNodeLinks(
          (int) ($arguments['nid'] ?? 0),
          is_array($arguments['replacements'] ?? NULL) ? $arguments['replacements'] : [],
        );
      }
      if ($toolId === 'set_front_page' || $toolId === md5('set_front_page')) {
        return $this->doSetFrontPage((int) ($arguments['nid'] ?? 0));
      }
      if ($toolId === 'delete_preview_pages' || $toolId === md5('delete_preview_pages')) {
        return $this->doDeletePreviewPages(
          (string) ($arguments['scope'] ?? ''),
          (bool) ($arguments['dry_run'] ?? FALSE),
        );
      }
      if ($toolId === 'update_node_references' || $toolId === md5('update_node_references')) {
        return $this->doUpdateNodeReferences(
          (int) ($arguments['nid'] ?? 0),
          is_array($arguments['updates'] ?? NULL) ? $arguments['updates'] : [],
        );
      }
      if ($toolId === 'read_node' || $toolId === md5('read_node')) {
        return $this->doReadNode(
          (int) ($arguments['nid'] ?? 0),
          is_array($arguments['langcodes'] ?? NULL) ? $arguments['langcodes'] : [],
          is_array($arguments['fields'] ?? NULL) ? $arguments['fields'] : [],
          (bool) ($arguments['include_paragraphs'] ?? TRUE),
        );
      }
    }
    catch (\Throwable $e) {
      // Never let an uncaught throwable reach the MCP transport — it would
      // surface to the agent as a connection error rather than a structured
      // tool result the LLM can reason about.
      $this->logger->error('icms_mcp tool error: @msg', ['@msg' => $e->getMessage()]);
      return [
        'status' => 'error',
        'error' => $e->getMessage(),
        'tool_id' => $toolId,
      ];
    }
    throw new \InvalidArgumentException('icms_mcp: unknown tool id ' . $toolId);
  }

  // ---- Tool: get_icms_catalog ----------------------------------------------

  /** Return the compact normalized live catalog v2 manifest. */
  protected function doGetCatalog(): array {
    $manifest = $this->catalogBuilder->buildManifest(
      $this->sourceKeyFieldName(),
      $this->layoutsFieldName(),
      $this->identityFields(),
    );
    // Additive to v3, and outside `catalogHash` on purpose: whether the site
    // declares a showcase of its components (see get_icms_layout_examples)
    // is not part of the content model.
    $manifest['examples'] = [
      'configured' => \Drupal::hasService('icms_mcp.layout_example_index')
        && \Drupal::service('icms_mcp.layout_example_index')->configured(),
      'tool' => 'get_icms_layout_examples',
    ];
    return $manifest;
  }

  // ---- Tool: get_frontend_theme_files --------------------------------------

  /**
   * The theme files the frontend carries right now, read-only.
   *
   * The ICMS project layout puts the Nuxt app at `<repo>/frontend` beside
   * `<repo>/drupal/docroot`; `ICMS_MCP_FRONTEND_DIR` overrides the root. Each
   * file comes back with its content (up to 256 KiB) or `exists: false`, so
   * a design handoff can be diffed against what the project already themes
   * instead of overwriting it blind.
   */
  protected function doGetFrontendThemeFiles(): array {
    $root = getenv('ICMS_MCP_FRONTEND_DIR') ?: dirname(DRUPAL_ROOT, 2) . '/frontend';
    $root = rtrim($root, '/');
    $paths = [
      'app/app.config.ts',
      'app/assets/css/tailwind.css',
      'app/assets/css/theme/theme.css',
      'app/assets/css/theme/colors.css',
      'app/assets/css/base/typography.css',
      'app/assets/css/base/fonts.css',
      'app/assets/css/utilities/utilities.css',
      'app/assets/css/project/ck-content.css',
      'app/assets/css/ckeditor.css',
      'nuxt.config.ts',
      'package.json',
    ];
    foreach (glob($root . '/app/assets/css/theme/color-*.css') ?: [] as $ramp) {
      $paths[] = substr($ramp, strlen($root) + 1);
    }
    $files = [];
    foreach ($paths as $path) {
      $absolute = $root . '/' . $path;
      $real = realpath($absolute);
      if ($real === FALSE || !str_starts_with($real, realpath($root) ?: $root) || !is_file($real)) {
        $files[] = ['path' => $path, 'exists' => FALSE];
        continue;
      }
      $bytes = (int) filesize($real);
      $entry = ['path' => $path, 'exists' => TRUE, 'bytes' => $bytes];
      if ($bytes <= 262144) {
        $entry['content'] = (string) @file_get_contents($real);
      }
      $files[] = $entry;
    }
    $package = NULL;
    $package_json = $root . '/package.json';
    if (is_file($package_json)) {
      $decoded = json_decode((string) @file_get_contents($package_json), TRUE);
      $package = is_array($decoded) ? [
        'nuxtIcms' => (string) ($decoded['dependencies']['@iqual/nuxt-icms'] ?? $decoded['devDependencies']['@iqual/nuxt-icms'] ?? ''),
        'hasStylesCkeditor' => isset($decoded['scripts']['styles:ckeditor']),
      ] : NULL;
    }
    return [
      'status' => is_dir($root) ? 'ok' : 'error',
      'reason' => is_dir($root) ? NULL : 'frontend directory not found; set ICMS_MCP_FRONTEND_DIR',
      'frontendDir' => $root,
      'package' => $package,
      'files' => $files,
    ];
  }

  // ---- Tool: validate_pivot ------------------------------------------------

  /**
   * Validate an icms-drupal-import-handoff-v1 contract against live site state.
   */
  protected function doValidatePivot(array $pivot): array {
    $issues = [];
    $warnings = [];

    if (($pivot['format'] ?? '') !== 'icms-drupal-import-handoff-v1') {
      $issues[] = ['path' => '/format', 'code' => 'unsupported_format', 'message' => 'Expected icms-drupal-import-handoff-v1.'];
    }

    $metadata = $pivot['metadata'] ?? [];
    if (empty($metadata['idempotence_key'])) {
      $issues[] = ['path' => '/metadata/idempotence_key', 'code' => 'missing', 'message' => 'idempotence_key is required.'];
    }
    $strategy = $metadata['strategy'] ?? 'skip-or-update';
    if (!in_array($strategy, ['skip', 'update', 'skip-or-update', 'fail-if-exists'], TRUE)) {
      $issues[] = ['path' => '/metadata/strategy', 'code' => 'invalid_strategy', 'message' => "Unknown strategy '{$strategy}'."];
    }

    $import = $pivot['drupal_import'] ?? [];
    $node = $import['node'] ?? [];
    $node_type_raw = $node['type'] ?? '';
    $node_bundle = $this->stripJsonApiPrefix($node_type_raw);
    if (!$node_bundle) {
      $issues[] = ['path' => '/drupal_import/node/type', 'code' => 'missing', 'message' => 'node.type is required.'];
    }
    elseif (!isset($this->bundleInfo->getBundleInfo('node')[$node_bundle])) {
      $issues[] = ['path' => '/drupal_import/node/type', 'code' => 'unknown_bundle', 'message' => "Node bundle '{$node_bundle}' does not exist on this site."];
    }

    $node_attrs = $node['attributes'] ?? [];
    $para_bundles = $this->entityTypeManager->hasDefinition('paragraph')
      ? $this->bundleInfo->getBundleInfo('paragraph')
      : [];
    if (empty($node_attrs['title'])) {
      $issues[] = ['path' => '/drupal_import/node/attributes/title', 'code' => 'missing', 'message' => 'title is required.'];
    }

    if ($node_bundle) {
      $node_defs = $this->fieldManager->getFieldDefinitions('node', $node_bundle);
      foreach ($node_attrs as $name => $value) {
        if ($name === 'title' || $name === 'langcode' || $name === 'status' || $name === 'body') {
          continue;
        }
        // `owner` names a PERSON, not a field: it resolves to the node's uid
        // by e-mail. Validating it against the bundle's field list rejected
        // every node that carried one ("Field 'owner' does not exist on
        // node:icms_event").
        if ($name === 'owner') {
          if (!is_array($value) || (trim((string) ($value['email'] ?? '')) === '' && trim((string) ($value['name'] ?? '')) === '')) {
            $issues[] = ['path' => '/drupal_import/node/attributes/owner', 'code' => 'invalid_owner', 'message' => 'owner must be an object with an email or a name.'];
          }
          continue;
        }
        if (!isset($node_defs[$name])) {
          $issues[] = ['path' => "/drupal_import/node/attributes/{$name}", 'code' => 'unknown_field', 'message' => "Field '{$name}' does not exist on node:{$node_bundle}."];
          continue;
        }
        $this->validateStructuredField($node_defs[$name], $value, "/drupal_import/node/attributes/{$name}", $para_bundles, $issues);
      }
    }

    $paragraphs = $import['paragraphs'] ?? [];
    foreach ($paragraphs as $i => $para) {
      $type_raw = $para['type'] ?? '';
      $bundle = $this->stripJsonApiPrefix($type_raw);
      if (!$bundle) {
        $issues[] = ['path' => "/drupal_import/paragraphs/{$i}/type", 'code' => 'missing', 'message' => 'paragraph type is required.'];
        continue;
      }
      if (!isset($para_bundles[$bundle])) {
        $issues[] = ['path' => "/drupal_import/paragraphs/{$i}/type", 'code' => 'unknown_bundle', 'message' => "Paragraph bundle '{$bundle}' does not exist."];
        continue;
      }
      $defs = $this->fieldManager->getFieldDefinitions('paragraph', $bundle);
      if (isset($para['options']) && !is_array($para['options'])) {
        $issues[] = ['path' => "/drupal_import/paragraphs/{$i}/options", 'code' => 'invalid_options', 'message' => 'Blökkli options must be an object.'];
      }
      elseif (!empty($para['options'])) {
        // Options the bundle does not declare, or values it does not accept,
        // are WARNINGS, not issues: blökkli tolerates an extra behavior
        // setting (it is simply never read), so refusing the whole page for
        // one stray option would lose content over presentation. The report
        // names them so the migration can fix its vocabulary.
        foreach ($this->optionWarnings($bundle, $para['options'], "/drupal_import/paragraphs/{$i}/options") as $warning) {
          $warnings[] = $warning;
        }
      }
      foreach (($para['attributes'] ?? []) as $name => $value) {
        if (!isset($defs[$name])) {
          $issues[] = ['path' => "/drupal_import/paragraphs/{$i}/attributes/{$name}", 'code' => 'unknown_field', 'message' => "Field '{$name}' does not exist on paragraph:{$bundle}."];
          continue;
        }
        $this->validateStructuredField(
          $defs[$name],
          $value,
          "/drupal_import/paragraphs/{$i}/attributes/{$name}",
          $para_bundles,
          $issues,
        );
      }
    }

    // Verify the layouts field is present on the target node bundle when
    // paragraphs are being imported — otherwise we have nothing to attach to.
    if ($node_bundle && $paragraphs) {
      $layouts_field = $this->layoutsFieldName();
      $defs = $this->fieldManager->getFieldDefinitions('node', $node_bundle);
      if (!isset($defs[$layouts_field])) {
        $issues[] = [
          'path' => '/site',
          'code' => 'missing_layouts_field',
          'message' => "Configured layouts field '{$layouts_field}' is not present on node:{$node_bundle}. Set state('icms_mcp.layouts_field') to the correct field machine name.",
        ];
      }
    }

    // Verify the idempotency field is present on the target node bundle.
    if ($node_bundle) {
      $source_field = $this->sourceKeyFieldName();
      $defs = $this->fieldManager->getFieldDefinitions('node', $node_bundle);
      if (!isset($defs[$source_field])) {
        $issues[] = [
          'path' => '/site',
          'code' => 'missing_source_key_field',
          'message' => "Configured source-key field '{$source_field}' is not present on node:{$node_bundle}. Run the icms_mcp database updates (drush updb) to create it everywhere, or add a plain string field (max 512) and store its machine name in state('icms_mcp.source_key_field').",
        ];
      }
    }

    return [
      'status' => $issues ? 'invalid' : 'ok',
      'issues' => $issues,
      'warnings' => $warnings,
    ];
  }

  /**
   * Option keys/values a bundle's blökkli schema does not know, as warnings.
   *
   * Reads the same schema the catalog publishes (`optionDefinitions`), so the
   * migration's contract and this check agree. Without a schema on the site
   * nothing can be said and nothing is warned.
   */
  protected function optionWarnings(string $bundle, array $options, string $path): array {
    $definitions = $this->catalogBuilder->optionDefinitionsForBundle($bundle);
    if ($definitions === NULL) {
      return [];
    }
    $warnings = [];
    foreach ($options as $name => $value) {
      $name = (string) $name;
      if (!isset($definitions[$name])) {
        $warnings[] = [
          'path' => "{$path}/{$name}",
          'code' => 'unknown_option',
          'message' => "Blökkli option '{$name}' is not declared for paragraph:{$bundle}; it is stored but never rendered.",
        ];
        continue;
      }
      $allowed = $definitions[$name]['values'] ?? [];
      if ($allowed === [] || is_array($value)) {
        continue;
      }
      $needle = is_bool($value) ? ($value ? 'true' : 'false') : mb_strtolower((string) $value);
      // blökkli stores a checkbox as "1" or "0".
      if (($definitions[$name]['type'] ?? '') === 'checkbox' && in_array($needle, ['1', '0'], TRUE)) {
        $needle = $needle === '1' ? 'true' : 'false';
      }
      $accepted = array_map(
        static fn ($candidate): string => is_bool($candidate) ? ($candidate ? 'true' : 'false') : mb_strtolower((string) $candidate),
        $allowed,
      );
      if (!in_array($needle, $accepted, TRUE)) {
        $warnings[] = [
          'path' => "{$path}/{$name}",
          'code' => 'invalid_option_value',
          'message' => "Blökkli option '{$name}' on paragraph:{$bundle} does not accept '" . (is_scalar($value) ? (string) $value : gettype($value)) . "' (accepts: " . implode(', ', array_map('strval', $allowed)) . ').',
        ];
      }
    }
    return $warnings;
  }

  // ---- Tool: import_pivot --------------------------------------------------

  /**
   * Transactionally import a pivot document.
   */
  protected function doImportPivot(array $pivot, bool $dry_run, bool $approve): array {
    // 0. Self-heal the source-key field before validating: it is this
    //    module's own idempotency infrastructure, so a real import recreates
    //    it (a config import may have dropped it, or the bundle may postdate
    //    the update hook) instead of failing. Dry runs stay read-only.
    $node_bundle = $this->stripJsonApiPrefix($pivot['drupal_import']['node']['type'] ?? '');
    if (!$dry_run && $node_bundle !== '') {
      $defs = $this->fieldManager->getFieldDefinitions('node', $node_bundle);
      if (!isset($defs[$this->sourceKeyFieldName()])) {
        icms_mcp_ensure_source_key_field($node_bundle);
      }
    }

    // 1. Always validate first — refuse to write a contract we already know
    //    is broken.
    $validation = $this->doValidatePivot($pivot);
    if ($validation['status'] !== 'ok') {
      return [
        'status' => 'invalid',
        'issues' => $validation['issues'],
        'warnings' => $validation['warnings'] ?? [],
        'dry_run' => $dry_run,
      ];
    }
    $this->optionWarnings = $validation['warnings'] ?? [];

    $metadata = $pivot['metadata'] ?? [];
    $idempotence_key = (string) ($metadata['idempotence_key'] ?? '');
    $strategy = (string) ($metadata['strategy'] ?? 'skip-or-update');
    $review_decision = (string) ($metadata['review_decision'] ?? 'auto_approve');
    $batch_id = (string) ($metadata['batch_id'] ?? '');
    $run_id = (string) ($metadata['run_id'] ?? '');

    // 2. HITL gate. If the agent assessed review_required, refuse to proceed
    //    until the caller passes approve=true (which the orchestrator only
    //    sends after a human says OK).
    if ($review_decision === 'review_required' && !$approve) {
      return [
        'status' => 'pending_review',
        'reason' => 'metadata.review_decision = review_required; re-call with approve=true after human approval.',
        'idempotence_key' => $idempotence_key,
        'dry_run' => $dry_run,
      ];
    }
    if ($review_decision === 'blocked') {
      return [
        'status' => 'blocked',
        'reason' => 'metadata.review_decision = blocked.',
        'idempotence_key' => $idempotence_key,
        'dry_run' => $dry_run,
      ];
    }

    // 3. Idempotency: find existing node by source URL prefix on the
    //    source-key field. We deliberately match by URL (not by exact
    //    idempotence_key) so a second import of the same page with updated
    //    content can `update` the existing node rather than creating a
    //    duplicate.
    $source_field = $this->sourceKeyFieldName();
    $source_url = $this->extractSourceUrl($idempotence_key);

    // Serialize per source page. The lookup below and the write that follows
    // are a check-then-act, and each request commits in its own transaction,
    // so two overlapping imports of the SAME page both see "nothing there"
    // and both create a node. That is not hypothetical: one migration run
    // whose import tool was invoked twice in parallel left 17 duplicate
    // nodes on the target. The lock makes the decision atomic no matter how
    // many clients (or retried tool calls) arrive at once.
    $lock_name = 'icms_mcp:import:' . hash('sha256', $source_url !== '' ? $source_url : $idempotence_key);
    $have_lock = $this->lock->acquire($lock_name, self::IMPORT_LOCK_TIMEOUT);
    if (!$have_lock) {
      // Someone else is importing this page: wait for them, then re-try once.
      // If it still is not free we continue anyway — by then the holder has
      // almost certainly committed, so our lookup sees their node and we
      // update it instead of creating a twin.
      $this->lock->wait($lock_name, (int) self::IMPORT_LOCK_TIMEOUT);
      $have_lock = $this->lock->acquire($lock_name, self::IMPORT_LOCK_TIMEOUT);
    }
    try {
      return $this->importPivotWithLock(
        $pivot,
        $dry_run,
        $node_bundle,
        $source_field,
        $source_url,
        $idempotence_key,
        $strategy,
        $batch_id,
        $run_id,
        (string) ($metadata['on_unmanaged'] ?? ''),
      );
    }
    finally {
      if ($have_lock) {
        $this->lock->release($lock_name);
      }
    }
  }

  /**
   * The import decision + write, executed while holding the per-page lock.
   *
   * Split out of doImportPivot() only so the lock has a single release point;
   * never call it directly.
   */
  protected function importPivotWithLock(
    array $pivot,
    bool $dry_run,
    string $node_bundle,
    string $source_field,
    string $source_url,
    string $idempotence_key,
    string $strategy,
    string $batch_id,
    string $run_id,
    string $on_unmanaged = '',
  ): array {
    $import = $pivot['drupal_import'] ?? [];
    $node_attrs = $import['node']['attributes'] ?? [];
    $path_alias = (string) ($import['node']['path_alias'] ?? '');
    $paragraphs = $import['paragraphs'] ?? [];
    $existing_nid = $this->findNodeBySourceUrl($node_bundle, $source_field, $source_url);
    $matched_by = $existing_nid !== NULL ? 'source_key' : NULL;
    $identity_warning = NULL;
    if ($existing_nid === NULL) {
      // A bundle whose nodes exist BEFORE the migration (ERP products from
      // a feed) is matched by its identity field when the page carries the
      // same value: the migration then adds its content to that node and
      // stamps the source key, so later runs match by key as usual.
      [$existing_nid, $identity_warning] = $this->findNodeByIdentity($node_bundle, $node_attrs);
      if ($existing_nid !== NULL) {
        $matched_by = 'identity';
      }
    }

    // A page this migration never wrote but that already sits at the same
    // path — built by hand on the target before the migration ran. Creating
    // a second node would leave two pages fighting over one URL, and writing
    // into the first without being told to would destroy somebody's work, so
    // the match is reported and the caller decides (`metadata.on_unmanaged`).
    // A page kept that way carries the source key from then on and stays
    // "adopted": a later run still has to say what happens to it.
    $unmanaged_conflict = NULL;
    if ($existing_nid !== NULL && $matched_by === 'source_key' && $this->isAdoptedNode($existing_nid)) {
      $matched_by = 'adopted';
    }
    if ($existing_nid === NULL) {
      [$unmanaged_nid, $unmanaged_by, $unmanaged_conflict] = $this->findUnmanagedNode(
        $node_bundle,
        $path_alias,
        (string) ($node_attrs['langcode'] ?? ''),
        ($pivot['pivot']['target']['isFrontPage'] ?? FALSE) === TRUE,
      );
      if ($unmanaged_nid !== NULL) {
        $existing_nid = $unmanaged_nid;
        $matched_by = $unmanaged_by;
      }
    }
    if ($unmanaged_conflict !== NULL) {
      return $this->journal('conflict', [
        'code' => 'existing_unmanaged_node_other_bundle',
        'idempotence_key' => $idempotence_key,
        'existing' => $unmanaged_conflict,
        'existing_nid' => $unmanaged_conflict['nid'],
        'strategy' => $strategy,
        'batch_id' => $batch_id,
        'run_id' => $run_id,
        'dry_run' => $dry_run,
        'reason' => "A '" . $unmanaged_conflict['bundle'] . "' page that this migration did not write already sits at this path (nid " . $unmanaged_conflict['nid'] . "); this page is mapped to '{$node_bundle}'. Delete or move the existing page, or map the page to its bundle.",
      ]);
    }
    $unmanaged = self::unmanagedDecision($matched_by, $on_unmanaged);
    if ($unmanaged === 'conflict') {
      return $this->journal('conflict', [
        'code' => 'existing_unmanaged_node',
        'idempotence_key' => $idempotence_key,
        'existing' => $this->nodeSummary((int) $existing_nid),
        'existing_nid' => $existing_nid,
        'matched_by' => $matched_by,
        'strategy' => $strategy,
        'batch_id' => $batch_id,
        'run_id' => $run_id,
        'dry_run' => $dry_run,
        'reason' => 'A page this migration did not write already exists at this path. Set metadata.on_unmanaged to "keep" (leave it as it is and link to it) or "overwrite" (replace its content).',
      ]);
    }
    if ($unmanaged === 'keep') {
      if (!$dry_run) {
        $this->adoptNode((int) $existing_nid, $idempotence_key, $source_url);
      }
      return $this->journal('adopted', [
        'status' => $dry_run ? 'dry_run_ok' : 'ok',
        'plan' => 'keep',
        'kept' => TRUE,
        'nid' => $existing_nid,
        'existing_nid' => $existing_nid,
        'existing' => $this->nodeSummary((int) $existing_nid),
        'matched_by' => $matched_by,
        'idempotence_key' => $idempotence_key,
        'strategy' => $strategy,
        'batch_id' => $batch_id,
        'run_id' => $run_id,
        'dry_run' => $dry_run,
      ]);
    }
    if ($unmanaged === 'overwrite') {
      // An explicit decision about this one page outranks the run's general
      // strategy: "fail if it exists" was never meant for a page the
      // reviewer just chose to replace.
      $strategy = 'update';
    }

    // The idempotency lookup is bundle-scoped, so a page re-imported under a
    // corrected bundle (news instead of page) creates a NEW node and the old
    // one silently remains. Surface the cross-bundle twin so the caller can
    // delete or keep it deliberately.
    $bundle_conflict = NULL;
    if ($existing_nid === NULL) {
      $other_nid = $this->findNodeBySourceUrl(NULL, $source_field, $source_url);
      if ($other_nid !== NULL) {
        $other = $this->entityTypeManager->getStorage('node')->load($other_nid);
        $bundle_conflict = [
          'nid' => $other_nid,
          'bundle' => $other?->bundle(),
          'warning' => "A node with the same source key already exists as '" . ($other?->bundle() ?? '?') . "' (nid {$other_nid}). This import creates a separate '{$node_bundle}' node — delete the old one if the bundle mapping changed.",
        ];
      }
    }

    // 4. Apply strategy.
    if ($existing_nid !== NULL) {
      switch ($strategy) {
        case 'skip':
          return $this->journal('skipped', [
            'idempotence_key' => $idempotence_key,
            'nid' => $existing_nid,
            'strategy' => $strategy,
            'batch_id' => $batch_id,
            'run_id' => $run_id,
            'dry_run' => $dry_run,
          ]);

        case 'fail-if-exists':
          return $this->journal('conflict', [
            'idempotence_key' => $idempotence_key,
            'existing_nid' => $existing_nid,
            'strategy' => $strategy,
            'batch_id' => $batch_id,
            'run_id' => $run_id,
            'dry_run' => $dry_run,
            'reason' => 'Node already exists with this idempotence_key.',
          ]);

        case 'update':
        case 'skip-or-update':
        default:
          // Fall through to update path.
          break;
      }
    }

    if ($dry_run) {
      return [
        'status' => 'dry_run_ok',
        'plan' => $existing_nid === NULL ? 'create' : 'update',
        'existing_nid' => $existing_nid,
        'matched_by' => $matched_by,
        ...($identity_warning !== NULL ? ['warnings' => [$identity_warning]] : []),
        'idempotence_key' => $idempotence_key,
        'node_bundle' => $node_bundle,
        'paragraph_count' => count($paragraphs),
      ];
    }

    // 5. Real write — wrap in a transaction so a paragraph failure rolls back
    //    the parent node create. We re-throw on error so the transaction's
    //    `__destruct` rolls back rather than committing.
    $this->paragraphReport = [];
    $this->mediaReport = [];
    $this->paragraphStatusApplied = 0;
    $this->paragraphStatusSkipped = 0;
    $transaction = $this->database->startTransaction('icms_mcp_import');
    try {
      $result = $this->writeNodeAndParagraphs(
        $node_bundle,
        $node_attrs,
        $paragraphs,
        $idempotence_key,
        $existing_nid,
        $path_alias,
        is_array($import['node']['redirects'] ?? NULL) ? $import['node']['redirects'] : [],
      );
      $translations_spec = is_array($import['translations'] ?? NULL) ? $import['translations'] : [];
      if ($translations_spec) {
        $result['translations'] = $this->writeTranslations((int) $result['nid'], $translations_spec);
        // Translations run after the node result was assembled and can skip
        // assets of their own.
        if ($this->mediaWarnings || $this->aliasWarnings || $this->linkWarnings) {
          $result['warnings'] = $this->importWarnings();
          $result['media_skipped_count'] = count($this->mediaWarnings);
        }
        // A translation that renders without its sections is said at the
        // top level too, first: a migrator reading only `warnings` must not
        // take the page for a clean import.
        $translation_warnings = self::translationErrorWarnings($result['translations']);
        if ($translation_warnings) {
          $result['warnings'] = array_merge($translation_warnings, $result['warnings'] ?? []);
        }
      }
      // Documents linked from text but placed in no field: created as media
      // now so the post-import pass can point the links at their files.
      $linked = $pivot['pivot']['target']['linkedDocuments'] ?? [];
      $linked_warnings = is_array($linked) ? $this->importLinkedDocuments($linked) : [];
      if ($linked_warnings) {
        $result['warnings'] = array_merge($result['warnings'] ?? [], $linked_warnings);
      }
      // What this import created, for the post-import link pass.
      $result['paragraphs'] = array_values($this->paragraphReport);
      $result['media'] = array_values($this->mediaReport);
      if ($this->paragraphStatusApplied > 0) {
        $result['paragraph_status_applied'] = $this->paragraphStatusApplied;
      }
      if ($this->paragraphStatusSkipped > 0) {
        $result['paragraph_status_skipped'] = $this->paragraphStatusSkipped;
      }
      $result['idempotence_key'] = $idempotence_key;
      $result['strategy'] = $strategy;
      $result['action'] = $existing_nid === NULL ? 'created' : 'updated';
      if ($matched_by !== NULL) {
        $result['matched_by'] = $matched_by;
      }
      if ($unmanaged === 'overwrite') {
        // Replaced on purpose: from here on it is an imported page like any
        // other and later runs update it by source key.
        $this->forgetAdoptedNode((int) $result['nid']);
        $result['overwrote_unmanaged'] = TRUE;
      }
      if ($identity_warning !== NULL) {
        $result['warnings'] = array_merge($result['warnings'] ?? [], [$identity_warning]);
      }
      if ($bundle_conflict !== NULL) {
        $result['bundle_conflict'] = $bundle_conflict;
        $result['warnings'] = array_merge($result['warnings'] ?? [], [$bundle_conflict['warning']]);
      }
      return $this->journal($result['action'], array_merge($result, [
        'batch_id' => $batch_id,
        'run_id' => $run_id,
        'dry_run' => FALSE,
      ]));
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->logger->error('icms_mcp:import_pivot rolled back: @msg', ['@msg' => $e->getMessage()]);
      return $this->journal('error', [
        'idempotence_key' => $idempotence_key,
        'batch_id' => $batch_id,
        'run_id' => $run_id,
        'error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Inner writer — runs inside a DB transaction. Re-throws on any error so
   * the caller's transaction handle rolls back.
   */
  protected function writeNodeAndParagraphs(
    string $node_bundle,
    array $node_attrs,
    array $paragraphs,
    string $idempotence_key,
    ?int $existing_nid,
    string $path_alias = '',
    array $redirects = [],
  ): array {
    $this->mediaWarnings = [];
    $this->aliasWarnings = [];
    $this->linkWarnings = [];
    $this->redirectWarnings = [];
    $node_storage = $this->entityTypeManager->getStorage('node');
    $paragraph_storage = $this->entityTypeManager->hasDefinition('paragraph')
      ? $this->entityTypeManager->getStorage('paragraph')
      : NULL;
    if ($paragraphs && $paragraph_storage === NULL) {
      throw new \RuntimeException('Paragraphs requested but paragraphs module is not installed.');
    }

    if ($existing_nid !== NULL) {
      // Avoid a stale entity from Drupal's static cache when another request
      // has just created a new node revision.
      $node_storage->resetCache([$existing_nid]);
      /** @var \Drupal\node\NodeInterface $node */
      $node = $node_storage->load($existing_nid);
      if ($node === NULL) {
        throw new \RuntimeException("Existing node {$existing_nid} disappeared between lookup and write.");
      }
      // Detach + delete the previous paragraph children so we don't leave
      // orphans behind on update. Paragraphs aren't deleted on detach alone.
      $layouts_field = $this->layoutsFieldName();
      $old_ref_ids = [];
      if ($node->hasField($layouts_field)) {
        foreach ($node->get($layouts_field) as $item) {
          // Do not access `$item->entity`: entity_reference_revisions would
          // load target_revision_id and abort the whole update when a stale
          // paragraph revision is referenced. The stable paragraph entity ID
          // is sufficient for best-effort cleanup after the node is saved.
          $target_id = (int) ($item->target_id ?? 0);
          if ($target_id > 0) {
            $old_ref_ids[$target_id] = $target_id;
          }
        }
        $node->set($layouts_field, []);
      }
    }
    else {
      $node = $node_storage->create(['type' => $node_bundle]);
      $old_ref_ids = [];
    }

    $created_paragraphs = [];
    $child_paragraph_count = 0;
    $media_count = 0;
    $this->applyNodeAttributes(
      $node,
      $node_attrs,
      $media_count,
      $paragraph_storage,
      $old_ref_ids,
      $child_paragraph_count,
    );
    $this->applyPathAlias($node, $path_alias);
    $source_key_field = $this->sourceKeyFieldName();
    $node->set(
      $source_key_field,
      $this->normalizeFieldValue($node->getFieldDefinition($source_key_field), $idempotence_key),
    );
    if ($paragraphs && $paragraph_storage !== NULL) {
      $sorted = self::closeOpenSpacingEdges(
        $this->sortParagraphsBySequence($paragraphs),
        fn (string $bundle): ?array => $this->catalogBuilder->optionDefinitionsForBundle($bundle),
      );
      $paragraph_langcode = $node->language()->getId();
      foreach ($sorted as $index => $para) {
        $entity = $this->createParagraphFromSpec(
          [
            'type' => $para['type'] ?? '',
            'fields' => $para['attributes'] ?? [],
            'options' => $para['options'] ?? [],
            'status' => $para['status'] ?? NULL,
          ],
          $paragraph_storage,
          $child_paragraph_count,
          $media_count,
          0,
          $paragraph_langcode,
        );
        $this->copyFieldsFromPage($entity, $node);
        $created_paragraphs[] = [
          'target_id' => $entity->id(),
          'target_revision_id' => $entity->getRevisionId(),
        ];
        $this->paragraphReport[] = [
          'sequence' => (int) ($para['sequence'] ?? $index),
          'id' => (int) $entity->id(),
          'revision_id' => (int) $entity->getRevisionId(),
          ...(isset($para['spacingAdjusted']) ? ['spacingAdjusted' => $para['spacingAdjusted']] : []),
          // What the paragraph actually holds, per child field: lets the
          // migrator name a child the target dropped instead of losing the
          // whole translation over an unexplained count mismatch.
          'children' => $this->paragraphChildCounts($entity),
        ];
      }
      $node->set($this->layoutsFieldName(), $created_paragraphs);
    }

    $node->save();

    // Delete the old paragraphs we detached, AFTER the node save committed
    // the new layout list — so a partial failure leaves the old node intact.
    $old_refs = $paragraph_storage !== NULL && $old_ref_ids
      ? $paragraph_storage->loadMultiple(array_values($old_ref_ids))
      : [];
    foreach ($old_refs as $old) {
      try { $old->delete(); }
      catch (\Throwable $e) { /* best effort */ }
    }

    [$redirect_count, $this->redirectWarnings] = $this->applyRedirects($node, $redirects, $path_alias);

    $result = [
      'status' => 'ok',
      'nid' => (int) $node->id(),
      'vid' => (int) $node->getRevisionId(),
      'revision_id' => (int) $node->getRevisionId(),
      'paragraph_count' => count($created_paragraphs),
      'child_paragraph_count' => $child_paragraph_count,
      'media_count' => $media_count,
    ];
    if ($redirects) {
      $result['redirect_count'] = $redirect_count;
    }
    $warnings = $this->importWarnings();
    if ($warnings) {
      $result['warnings'] = $warnings;
    }
    if ($this->mediaWarnings) {
      $result['media_skipped_count'] = count($this->mediaWarnings);
    }
    return $result;
  }

  /**
   * Point the source's old paths at the imported node.
   *
   * The handoff lists `{source, langcode, statusCode}` per node: the source
   * site's redirect entities to that page, plus its own former path when the
   * alias had to change. Without them every bookmarked and externally linked
   * URL of the old site 404s after the switch. One redirect entity per source
   * path and language, updated in place on re-import so a second run does not
   * duplicate it; a path equal to the node's own alias is skipped (it would
   * loop). Without the redirect module the list is reported, not written.
   *
   * @return array{0: int, 1: string[]}
   *   Redirects written, and warnings for those that were not.
   */
  protected function applyRedirects(\Drupal\node\NodeInterface $node, array $redirects, string $path_alias): array {
    if (!$redirects) {
      return [0, []];
    }
    if (!$this->entityTypeManager->hasDefinition('redirect')) {
      return [0, [sprintf('redirects: %d source redirect(s) not written — the redirect module is not installed on the target.', count($redirects))]];
    }
    $storage = $this->entityTypeManager->getStorage('redirect');
    $alias = ltrim(trim($path_alias), '/');
    $written = 0;
    $warnings = [];
    $seen = [];
    foreach ($redirects as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $source = trim((string) ($spec['source'] ?? ''));
      $source = ltrim(strtok($source, '?') ?: '', '/');
      $langcode = trim((string) ($spec['langcode'] ?? '')) ?: 'und';
      $status = (int) ($spec['statusCode'] ?? $spec['status_code'] ?? 301) ?: 301;
      if ($source === '' || $source === $alias || isset($seen[$langcode . ':' . $source])) {
        continue;
      }
      if (self::isSystemPath('/' . $source)) {
        $warnings[] = sprintf("redirects: '/%s' (%s) not written: it is a system path and would capture this site's entity with that id.", $source, $langcode);
        continue;
      }
      $seen[$langcode . ':' . $source] = TRUE;
      try {
        $existing = $storage->loadByProperties(['redirect_source__path' => $source, 'language' => $langcode]);
        /** @var \Drupal\redirect\Entity\Redirect $redirect */
        $redirect = $existing ? reset($existing) : $storage->create(['language' => $langcode]);
        $redirect->setSource($source);
        $redirect->setRedirect('/node/' . $node->id());
        $redirect->setStatusCode($status);
        $redirect->setLanguage($langcode);
        $redirect->save();
        $written++;
      }
      catch (\Throwable $e) {
        $warnings[] = sprintf("redirects: '/%s' (%s) not written: %s", $source, $langcode, $e->getMessage());
      }
    }
    return [$written, $warnings];
  }

  /**
   * Upsert taxonomy terms for one vocabulary, preserving hierarchy.
   */
  protected function doImportTaxonomyTerms(string $vocabulary, array $terms): array {
    if ($vocabulary === '' || !$this->entityTypeManager->hasDefinition('taxonomy_term')) {
      return ['status' => 'error', 'reason' => 'vocabulary is required and taxonomy must be installed.'];
    }
    $vocabulary_storage = $this->entityTypeManager->getStorage('taxonomy_vocabulary');
    if ($vocabulary_storage->load($vocabulary) === NULL) {
      return [
        'status' => 'error',
        'reason' => "Vocabulary '{$vocabulary}' does not exist on this site; create it first (target setup).",
      ];
    }
    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');

    $results = [];
    $source_to_target = [];
    foreach ($terms as $spec) {
      if (!is_array($spec) || trim((string) ($spec['name'] ?? '')) === '') {
        continue;
      }
      $name = trim((string) $spec['name']);
      $uuid = (string) ($spec['uuid'] ?? '');
      $existing = NULL;
      if ($uuid !== '') {
        $matches = $term_storage->loadByProperties(['uuid' => $uuid]);
        $existing = $matches ? reset($matches) : NULL;
      }
      if ($existing === NULL) {
        $matches = $term_storage->loadByProperties(['vid' => $vocabulary, 'name' => $name]);
        $existing = $matches ? reset($matches) : NULL;
      }

      $parent_source = (int) ($spec['parent'] ?? 0);
      $parent_target = $parent_source > 0 ? ($source_to_target[$parent_source] ?? 0) : 0;

      if ($existing === NULL) {
        $values = [
          'vid' => $vocabulary,
          'name' => $name,
          'weight' => (int) ($spec['weight'] ?? 0),
          'parent' => $parent_target,
        ];
        if ($uuid !== '') {
          $values['uuid'] = $uuid;
        }
        if (!empty($spec['description'])) {
          $values['description'] = ['value' => (string) $spec['description'], 'format' => 'basic_html'];
        }
        $term = $term_storage->create($values);
        $action = 'created';
      }
      else {
        $term = $existing;
        $term->set('name', $name);
        $term->set('weight', (int) ($spec['weight'] ?? $term->getWeight()));
        $term->set('parent', $parent_target);
        $action = 'updated';
      }

      $labels = is_array($spec['labels'] ?? NULL) ? $spec['labels'] : [];
      foreach ($labels as $langcode => $label) {
        if ($langcode === $term->language()->getId() || trim((string) $label) === '') {
          continue;
        }
        try {
          $translation = $term->hasTranslation($langcode)
            ? $term->getTranslation($langcode)
            : $term->addTranslation($langcode, []);
          $translation->set('name', trim((string) $label));
        }
        catch (\InvalidArgumentException $e) {
          // Language not enabled — skip silently, the term itself imports.
        }
      }
      $term->save();
      $source_to_target[(int) ($spec['tid'] ?? 0)] = (int) $term->id();
      $results[] = ['name' => $name, 'tid' => (int) $term->id(), 'action' => $action];
    }

    return [
      'status' => 'ok',
      'vocabulary' => $vocabulary,
      'term_count' => count($results),
      'terms' => $results,
    ];
  }

  /**
   * Upsert the source's accounts so imported nodes can be owned by a person.
   *
   * Matched by e-mail: it is the only identifier that survives a migration —
   * uids are per-site and usernames collide. An account with no e-mail cannot
   * be matched and is reported rather than guessed at; its pages stay with the
   * importing account.
   *
   * An account is created as the source has it: active when it is active
   * there, blocked otherwise — a blocked account is hidden from visitors, and
   * with it the author of every page it owns. It is created without a
   * password, so being active gives no access by itself: its owner gets in
   * only through a password reset. No notification mail is ever sent — a
   * migration must not e-mail a customer's editors.
   *
   * What a site shows of an author travels along: `first_name` / `last_name`
   * fill the account's fields named that way, `picture` fills `user_picture`.
   * Only empty fields are filled; a field the target lacks is skipped.
   *
   * @param array $users
   *   Source accounts: {uid, uuid, name, mail, status, roles, created,
   *   first_name?, last_name?, picture?: {url, alt?}}.
   * @param array $role_mapping
   *   Source role id → target role id, as confirmed at the migration's role
   *   gate. A source role absent from the mapping, or mapped to a role this
   *   site does not have, is reported as `pending_target_setup`.
   */
  protected function doImportUsers(array $users, array $role_mapping): array {
    if (!$this->entityTypeManager->hasDefinition('user')) {
      return ['status' => 'error', 'reason' => 'the user entity type is not available on this site.'];
    }
    $user_storage = $this->entityTypeManager->getStorage('user');

    $existing_roles = [];
    if ($this->entityTypeManager->hasDefinition('user_role')) {
      $existing_roles = array_keys($this->entityTypeManager->getStorage('user_role')->loadMultiple());
    }

    $results = [];
    $pending_roles = [];
    $by_source_uid = [];
    foreach ($users as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $mail = trim((string) ($spec['mail'] ?? ''));
      $name = trim((string) ($spec['name'] ?? ''));
      $source_uid = (int) ($spec['uid'] ?? 0);
      $source_active = !empty($spec['status']);
      $activated = FALSE;
      // The account this person already has here: by e-mail, else by
      // username. A username is unique on a site, and a second account for
      // the same login ("name-2") is a duplicate nobody asked for.
      $account = $this->findAccount($mail, $name);
      $matched_by = $account === NULL ? '' : self::accountMatchedBy($mail, (string) $account->getEmail());
      if ($account === NULL && $mail === '') {
        $results[] = [
          'uid' => $source_uid,
          'name' => $name,
          'action' => 'skipped',
          'reason' => 'owner_email_missing',
        ];
        continue;
      }

      // Roles first: an unmapped role is reported, never invented.
      $target_roles = [];
      foreach ((array) ($spec['roles'] ?? []) as $source_role) {
        $source_role = (string) $source_role;
        if ($source_role === '' || $source_role === 'authenticated') {
          continue;
        }
        $mapped = (string) ($role_mapping[$source_role] ?? '');
        if ($mapped === '' || !in_array($mapped, $existing_roles, TRUE)) {
          $pending_roles[$source_role] = TRUE;
          continue;
        }
        $target_roles[] = $mapped;
      }

      if ($account === NULL) {
        $values = [
          'name' => $this->availableUserName($name !== '' ? $name : $mail, $user_storage),
          'mail' => $mail,
          'status' => $source_active ? 1 : 0,
        ];
        if ((int) ($spec['created'] ?? 0) > 0) {
          $values['created'] = (int) $spec['created'];
        }
        if (!empty($spec['uuid'])) {
          $values['uuid'] = (string) $spec['uuid'];
        }
        $account = $user_storage->create($values);
        $action = 'created';
      }
      else {
        // An account that already exists on the target is the customer's, not
        // the migration's: never rename it, never change its e-mail and never
        // change whether it can log in. Only the roles this migration is
        // responsible for are added.
        $action = 'matched';
        // The one exception is an account an earlier import made: it has no
        // password and nobody ever logged in with it. It follows the source,
        // like a new one would.
        if ($source_active && !$account->isActive() && self::isImportMadeAccount((string) $account->getPassword(), (int) $account->getLastLoginTime())) {
          $account->activate();
          $activated = TRUE;
        }
      }
      $profile = $this->fillAuthorProfile($account, $spec);
      foreach ($target_roles as $role_id) {
        if (!$account->hasRole($role_id)) {
          $account->addRole($role_id);
        }
      }
      $account->save();

      $by_source_uid[$source_uid] = (int) $account->id();
      $results[] = [
        'uid' => $source_uid,
        'targetUid' => (int) $account->id(),
        'name' => $account->getAccountName(),
        'mail' => $mail,
        'roles' => $target_roles,
        'action' => $action,
        'active' => $account->isActive(),
      ] + ($matched_by !== '' ? ['matchedBy' => $matched_by] : [])
        + ($activated ? ['activated' => TRUE] : []) + ($profile ? ['profile' => $profile] : []);
    }

    $created = 0;
    $skipped = 0;
    foreach ($results as $row) {
      if ($row['action'] === 'created') {
        $created++;
      }
      elseif ($row['action'] === 'skipped') {
        $skipped++;
      }
    }
    return [
      'status' => 'ok',
      'user_count' => count($results),
      'created_count' => $created,
      'matched_count' => count($results) - $created - $skipped,
      'skipped_count' => $skipped,
      'pending_target_setup' => array_keys($pending_roles),
      'source_uid_map' => $by_source_uid,
      'users' => $results,
    ];
  }

  /**
   * Whether an account was made by an earlier import and never used.
   *
   * Such an account has no password and no login. Anything else is the
   * customer's account and keeps its status.
   */
  public static function isImportMadeAccount(string $password, int $last_login): bool {
    return $password === '' && $last_login === 0;
  }

  /**
   * The account field that holds one part of a person's name.
   *
   * Sites name it differently (`field_user_first_name`, `field_firstname`),
   * so it is found by how the field name ends.
   *
   * @param string[] $field_names
   *   The account's field names.
   * @param string $part
   *   `first` or `last`.
   */
  public static function nameFieldFor(array $field_names, string $part): ?string {
    foreach ($field_names as $field_name) {
      if (preg_match('/(^|_)' . preg_quote($part, '/') . '_?name$/', (string) $field_name)) {
        return (string) $field_name;
      }
    }
    return NULL;
  }

  /**
   * Fill what the site shows of an author: name parts and portrait.
   *
   * Only empty fields are filled, so a value an editor set on the target
   * stays. Returns the names of the fields it filled.
   */
  protected function fillAuthorProfile($account, array $spec): array {
    $filled = [];
    $text_fields = [];
    foreach ($account->getFieldDefinitions() as $field_name => $definition) {
      if (in_array($definition->getType(), ['string', 'text'], TRUE)) {
        $text_fields[] = $field_name;
      }
    }
    foreach (['first' => 'first_name', 'last' => 'last_name'] as $part => $key) {
      $value = trim((string) ($spec[$key] ?? ''));
      $field_name = $value !== '' ? self::nameFieldFor($text_fields, $part) : NULL;
      if ($field_name !== NULL && $account->get($field_name)->isEmpty()) {
        $account->set($field_name, $value);
        $filled[] = $field_name;
      }
    }
    $picture = is_array($spec['picture'] ?? NULL) ? $spec['picture'] : [];
    $url = trim((string) ($picture['url'] ?? ''));
    if ($url !== '' && $account->hasField('user_picture') && $account->get('user_picture')->isEmpty()) {
      try {
        $file = $this->downloadRemoteFile($url);
        $account->set('user_picture', ['target_id' => $file->id(), 'alt' => (string) ($picture['alt'] ?? '')]);
        $filled[] = 'user_picture';
      }
      catch (\Throwable $e) {
        // A portrait that cannot be fetched must not cost the account: the
        // pages still need their owner.
        $this->logger->warning('User picture @url was not imported: @message', ['@url' => $url, '@message' => $e->getMessage()]);
      }
    }
    return $filled;
  }

  /**
   * Which form of this site a source form is, and what the import does.
   *
   * A form is the same form when it has the source's uuid, whatever its id:
   * an earlier import made it. A form that only shares the id is another
   * form (a demo "contact" where the source has its own "contact"): a clash,
   * decided by `$on_clash`. `new_id` creates the source form under a free id,
   * `replace` puts it in the other form's place, anything else keeps the
   * site's form. Without a source uuid the id is all there is to go by.
   *
   * @param string $id
   *   The source form's id.
   * @param string $source_uuid
   *   The source form's uuid, '' when the export does not carry it.
   * @param string|null $id_holder_uuid
   *   The uuid of this site's form with that id, NULL when there is none.
   * @param string|null $uuid_holder_id
   *   The id of this site's form with the source uuid, NULL when none.
   * @param string $on_clash
   *   `new_id`, `replace` or `keep`.
   * @param callable $id_taken
   *   `fn(string $id): bool`, whether a form has this id.
   *
   * @return array{0: string, 1: string, 2: bool}
   *   `[matched|created|replaced, target id, clash]`.
   */
  public static function resolveWebformTarget(string $id, string $source_uuid, ?string $id_holder_uuid, ?string $uuid_holder_id, string $on_clash, callable $id_taken): array {
    if ($uuid_holder_id !== NULL) {
      return ['matched', $uuid_holder_id, FALSE];
    }
    if ($id_holder_uuid === NULL) {
      return ['created', $id, FALSE];
    }
    if ($source_uuid === '' || $source_uuid === $id_holder_uuid) {
      return ['matched', $id, FALSE];
    }
    if ($on_clash === 'replace') {
      return ['replaced', $id, TRUE];
    }
    if ($on_clash === 'new_id') {
      for ($n = 2; $n < 100; $n++) {
        $suffix = '_' . $n;
        $candidate = substr($id, 0, 32 - strlen($suffix)) . $suffix;
        if (!$id_taken($candidate)) {
          return ['created', $candidate, TRUE];
        }
      }
    }
    return ['matched', $id, TRUE];
  }

  /**
   * Import the source's webforms: config as exported, submissions idempotently.
   *
   * A form the target does not have is created from the exported config array
   * (handlers and recipients included, third-party settings of modules this
   * site lacks dropped — see withoutForeignThirdPartySettings()) plus its config translations for
   * the languages this site has enabled. A form the target already has (the
   * source's uuid, under any id) is matched and its config left alone — only
   * submissions are added. A different form under the same id is a clash,
   * reported on the row and settled by the form's `on_clash` (see
   * resolveWebformTarget()); the row's `target_id` names the form the source
   * form became when that is not its own id. Submissions are idempotent by uuid, so a
   * retried slice costs nothing, and their submitter is re-linked by e-mail
   * (anonymous when the address is empty or unknown here); the source entity a
   * submission was made on is dropped — a source nid means nothing here.
   *
   * @param array $webforms
   *   `[{id, uuid?, label, status?, langcode?, config, configTranslations?,
   *   on_clash?: new_id|replace|keep, submissions?: [{uuid, created, completed, changed, in_draft, langcode,
   *   remote_addr, uid, mail, sticky, locked, notes, data}]}]`.
   * @param bool $include_submissions
   *   Whether the `submissions` lists are to be written at all.
   */
  protected function doImportWebforms(array $webforms, bool $include_submissions): array {
    if (!$this->entityTypeManager->hasDefinition('webform')) {
      return ['status' => 'error', 'reason' => 'the webform module is not installed on this site.'];
    }
    $webform_storage = $this->entityTypeManager->getStorage('webform');
    $submission_storage = $this->entityTypeManager->hasDefinition('webform_submission')
      ? $this->entityTypeManager->getStorage('webform_submission')
      : NULL;
    $enabled_languages = $this->languageManager ? array_keys($this->languageManager->getLanguages()) : [];

    $results = [];
    $created = 0;
    $submissions_created = 0;
    $submissions_skipped = 0;
    foreach ($webforms as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $webform_id = trim((string) ($spec['id'] ?? ''));
      if ($webform_id === '' || !preg_match('/^[a-z0-9_]{1,32}$/', $webform_id)) {
        $results[] = ['id' => $webform_id, 'action' => 'error', 'reason' => 'webform id missing or not a machine name'];
        continue;
      }
      $row = ['id' => $webform_id, 'submissionsCreated' => 0, 'submissionsSkipped' => 0];
      $config = is_array($spec['config'] ?? NULL) ? $spec['config'] : [];
      $source_uuid = trim((string) ($spec['uuid'] ?? $config['uuid'] ?? ''));
      $id_holder = $webform_storage->load($webform_id);
      $uuid_holders = $source_uuid !== '' ? $webform_storage->loadByProperties(['uuid' => $source_uuid]) : [];
      $uuid_holder = $uuid_holders ? reset($uuid_holders) : NULL;
      [$mode, $target_id, $clash] = static::resolveWebformTarget(
        $webform_id,
        $source_uuid,
        $id_holder ? (string) $id_holder->uuid() : NULL,
        $uuid_holder ? (string) $uuid_holder->id() : NULL,
        (string) ($spec['on_clash'] ?? ''),
        static fn (string $candidate): bool => $webform_storage->load($candidate) !== NULL,
      );
      if ($clash) {
        $row['clash'] = TRUE;
      }
      if ($target_id !== $webform_id) {
        $row['target_id'] = $target_id;
      }
      if ($mode === 'matched') {
        $webform = $uuid_holder ?? $id_holder;
        $row['action'] = 'matched';
      }
      else {
        unset($config['_core']);
        $config['id'] = $target_id;
        if (!isset($config['title']) || trim((string) $config['title']) === '') {
          $config['title'] = (string) ($spec['label'] ?? $webform_id);
        }
        [$config, $dropped_modules] = static::withoutForeignThirdPartySettings($config, $this->isModuleInstalled(...));
        if ($dropped_modules) {
          $row['droppedThirdPartySettings'] = $dropped_modules;
          $this->logger->notice('icms_mcp: webform @id imported without the settings of modules this site does not have: @modules', ['@id' => $webform_id, '@modules' => implode(', ', $dropped_modules)]);
        }
        try {
          if ($mode === 'replaced' && $id_holder !== NULL) {
            // The reviewer chose the source form over the one this site had
            // under the id. Its submissions go with it.
            $this->logger->notice('icms_mcp: webform @id replaced by the source form of the same id.', ['@id' => $webform_id]);
            $id_holder->delete();
          }
          // The source uuid is how a later import finds this form again,
          // whatever id it ended up under.
          if ($source_uuid !== '') {
            $config['uuid'] = $source_uuid;
          }
          if (isset($config['uuid']) && $this->uuidTaken('webform', (string) $config['uuid'])) {
            unset($config['uuid']);
          }
          $webform = $webform_storage->create($config);
          $webform->save();
        }
        catch (\Throwable $e) {
          $this->logger->error('icms_mcp: webform @id could not be created: @msg', ['@id' => $webform_id, '@msg' => $e->getMessage()]);
          $results[] = $row + ['action' => 'error', 'reason' => 'create failed: ' . $e->getMessage()];
          continue;
        }
        $created++;
        $row['action'] = $mode;
        $this->writeWebformTranslations($target_id, is_array($spec['configTranslations'] ?? NULL) ? $spec['configTranslations'] : [], $enabled_languages);
      }

      if ($include_submissions && $submission_storage !== NULL) {
        foreach ((array) ($spec['submissions'] ?? []) as $submission_spec) {
          if (!is_array($submission_spec)) {
            continue;
          }
          $uuid = trim((string) ($submission_spec['uuid'] ?? ''));
          if ($uuid !== '' && $submission_storage->loadByProperties(['uuid' => $uuid])) {
            $row['submissionsSkipped']++;
            continue;
          }
          $values = [
            'webform_id' => $target_id,
            'data' => is_array($submission_spec['data'] ?? NULL) ? $submission_spec['data'] : [],
            'uid' => $this->resolveOwnerUid(['mail' => (string) ($submission_spec['mail'] ?? '')]) ?? 0,
            'in_draft' => (int) (bool) ($submission_spec['in_draft'] ?? FALSE),
            'sticky' => (int) (bool) ($submission_spec['sticky'] ?? FALSE),
            'locked' => (int) (bool) ($submission_spec['locked'] ?? FALSE),
            'notes' => (string) ($submission_spec['notes'] ?? ''),
            'remote_addr' => (string) ($submission_spec['remote_addr'] ?? ''),
          ];
          if ($uuid !== '') {
            $values['uuid'] = $uuid;
          }
          foreach (['created', 'completed', 'changed'] as $stamp) {
            if ((int) ($submission_spec[$stamp] ?? 0) > 0) {
              $values[$stamp] = (int) $submission_spec[$stamp];
            }
          }
          $langcode = (string) ($submission_spec['langcode'] ?? '');
          if ($langcode !== '' && ($enabled_languages === [] || in_array($langcode, $enabled_languages, TRUE))) {
            $values['langcode'] = $langcode;
          }
          try {
            $submission = $submission_storage->create($values);
            $submission->save();
            $row['submissionsCreated']++;
          }
          catch (\Throwable $e) {
            $this->logger->warning('icms_mcp: submission @uuid on @id skipped: @msg', ['@uuid' => $uuid, '@id' => $target_id, '@msg' => $e->getMessage()]);
            $row['submissionsSkipped']++;
            $row['submissionErrors'] = ($row['submissionErrors'] ?? 0) + 1;
          }
        }
      }
      $submissions_created += $row['submissionsCreated'];
      $submissions_skipped += $row['submissionsSkipped'];
      $results[] = $row;
    }

    $errors = count(array_filter($results, static fn (array $row): bool => ($row['action'] ?? '') === 'error'));
    return [
      'status' => 'ok',
      'webform_count' => count($results),
      'created_count' => $created,
      'matched_count' => count($results) - $created - $errors,
      'clash_count' => count(array_filter($results, static fn (array $row): bool => !empty($row['clash']))),
      'error_count' => $errors,
      'submissions_created' => $submissions_created,
      'submissions_skipped' => $submissions_skipped,
      'webforms' => $results,
    ];
  }

  /**
   * Whether a module is installed here; without a module handler, assume yes.
   */
  protected function isModuleInstalled(string $module): bool {
    return $this->moduleHandler === NULL || $this->moduleHandler->moduleExists($module);
  }

  /**
   * A config array without the third-party settings of modules absent here.
   *
   * Exported config carries `third_party_settings` keyed by module (antibot,
   * honeypot, …) and a `dependencies.module` list naming them. Saved as-is on
   * a site without those modules, the entity validates fine but every later
   * `drush deploy` fails config validation ("depends on module X, which will
   * not be installed after import"), and the site silently stays on stale
   * config. Settings of modules this site has are kept; the dependency list
   * is dropped so Drupal recomputes it on save.
   *
   * @param array $config
   *   The exported config entity array.
   * @param callable $module_installed
   *   `fn (string $module): bool`.
   *
   * @return array{0: array, 1: string[]}
   *   The config and the sorted module names whose settings were dropped.
   */
  public static function withoutForeignThirdPartySettings(array $config, callable $module_installed): array {
    $dropped = [];
    $settings = $config['third_party_settings'] ?? NULL;
    if (is_array($settings)) {
      foreach (array_keys($settings) as $module) {
        if (!$module_installed((string) $module)) {
          unset($settings[$module]);
          $dropped[] = (string) $module;
        }
      }
      if ($settings === []) {
        unset($config['third_party_settings']);
      }
      else {
        $config['third_party_settings'] = $settings;
      }
    }
    $dependencies = $config['dependencies'] ?? NULL;
    if (is_array($dependencies)) {
      // Keep what the source enforced; the rest is derived from the config
      // itself and recalculated on save.
      $enforced = $dependencies['enforced'] ?? NULL;
      unset($config['dependencies']);
      if (is_array($enforced) && $enforced !== []) {
        $config['dependencies'] = ['enforced' => $enforced];
      }
    }
    sort($dropped);
    return [$config, $dropped];
  }

  /**
   * Write a webform's config translations for the languages this site has.
   */
  protected function writeWebformTranslations(string $webform_id, array $translations, array $enabled_languages): void {
    if (!$translations || !($this->languageManager instanceof ConfigurableLanguageManagerInterface)) {
      return;
    }
    foreach ($translations as $langcode => $data) {
      $langcode = (string) $langcode;
      if (!is_array($data) || !$data || !in_array($langcode, $enabled_languages, TRUE)) {
        continue;
      }
      try {
        $override = $this->languageManager->getLanguageConfigOverride($langcode, 'webform.webform.' . $webform_id);
        $override->setData($data)->save();
      }
      catch (\Throwable $e) {
        $this->logger->warning('icms_mcp: webform @id translation @lc skipped: @msg', ['@id' => $webform_id, '@lc' => $langcode, '@msg' => $e->getMessage()]);
      }
    }
  }

  /**
   * Whether an entity of the type already carries the uuid.
   */
  protected function uuidTaken(string $entity_type_id, string $uuid): bool {
    if ($uuid === '') {
      return FALSE;
    }
    return (bool) $this->entityTypeManager->getStorage($entity_type_id)->loadByProperties(['uuid' => $uuid]);
  }

  /**
   * The target uid for a `{email, username, name}` owner, or NULL.
   *
   * By e-mail, else by username (`username`, or `name` when the caller sends
   * no username): the account the person has on this site owns the content,
   * whatever uid it had on the source. A username is unique on a site; a
   * display name is not, which is why `username` is preferred when sent.
   * When an owner cannot be resolved the node keeps the importing account:
   * authorship missing, not authorship wrong.
   */
  protected function resolveOwnerUid(array $owner): ?int {
    if (!$this->entityTypeManager->hasDefinition('user')) {
      return NULL;
    }
    $account = $this->findAccount(
      trim((string) ($owner['email'] ?? $owner['mail'] ?? '')),
      trim((string) ($owner['username'] ?? $owner['name'] ?? '')),
    );
    return $account === NULL ? NULL : (int) $account->id();
  }

  /**
   * The account with this e-mail, else the one with this username.
   *
   * The anonymous account (uid 0) is never an answer.
   */
  protected function findAccount(string $mail, string $name): ?\Drupal\user\UserInterface {
    $storage = $this->entityTypeManager->getStorage('user');
    foreach (['mail' => $mail, 'name' => $name] as $property => $value) {
      if ($value === '') {
        continue;
      }
      foreach ($storage->loadByProperties([$property => $value]) as $account) {
        if ((int) $account->id() > 0) {
          return $account;
        }
      }
    }
    return NULL;
  }

  /**
   * How a found account was recognised: `mail`, or `name` when the e-mails differ.
   */
  public static function accountMatchedBy(string $source_mail, string $account_mail): string {
    $source_mail = mb_strtolower(trim($source_mail));
    return $source_mail !== '' && $source_mail === mb_strtolower(trim($account_mail)) ? 'mail' : 'name';
  }

  /**
   * A username nobody else holds — the source's, suffixed only when taken.
   *
   * Usernames are unique per site and two sites can disagree; the e-mail is
   * what identifies the person, so a collision must not stop the import.
   */
  protected function availableUserName(string $preferred, $user_storage): string {
    $preferred = trim($preferred) !== '' ? trim($preferred) : 'imported-user';
    $candidate = $preferred;
    $suffix = 1;
    while ($user_storage->loadByProperties(['name' => $candidate])) {
      $suffix++;
      $candidate = $preferred . '-' . $suffix;
    }
    return $candidate;
  }

  /**
   * Upsert menu links, resolving node targets through the source key.
   *
   * Links are written parents first (see ::orderLinksParentsFirst): a child
   * saved before its parent exists has no plugin id to point at and Drupal
   * silently mounts it at the root, which is how a whole menu arrived flat.
   */
  protected function doImportMenuLinks(string $menu, array $links, string $source_base_url): array {
    if ($menu === '' || !$this->entityTypeManager->hasDefinition('menu_link_content')) {
      return ['status' => 'error', 'reason' => 'menu is required and menu_link_content must be installed.'];
    }
    if ($this->entityTypeManager->getStorage('menu')->load($menu) === NULL) {
      return [
        'status' => 'error',
        'reason' => "Menu '{$menu}' does not exist on this site; create it first (target setup).",
      ];
    }
    $link_storage = $this->entityTypeManager->getStorage('menu_link_content');
    $source_field = $this->sourceKeyFieldName();

    $ordered = $this->orderLinksParentsFirst($links);
    $parent_uuids = $this->parentUuids($ordered);

    $results = [];
    $uuid_to_plugin = [];
    // Links of the target this call has written or taken over, so two source
    // links never settle on the same target link.
    $claimed = [];
    foreach ($ordered as $spec) {
      if (!is_array($spec) || trim((string) ($spec['title'] ?? '')) === '') {
        continue;
      }
      $title = trim((string) $spec['title']);
      $uuid = (string) ($spec['uuid'] ?? '');
      $source_uri = (string) ($spec['uri'] ?? '');

      // Resolve the target: internal node links go through the migration
      // source key so they point at the IMPORTED node.
      //
      // The migrator sends the source URL it actually imported the node under
      // ("source_url"), because only it knows that: nodes are keyed by their
      // ALIASED source URL (".../ueber-uns"), while a menu link names the node
      // by id ("entity:node/87"). Reconstructing ".../node/87" here therefore
      // matched nothing — a run imported 62 pages and every one of its 70
      // links came back unresolved. The reconstruction stays as the fallback
      // for a migrator that does not send it, and for sources whose keys are
      // unaliased.
      $resolved_uri = '';
      $unresolved_reason = '';
      $explicit_source_url = trim((string) ($spec['source_url'] ?? ''));
      if ($explicit_source_url !== '' && preg_match('#^(?:entity:node/|internal:/node/)\\d+$#', $source_uri)) {
        $nid = $this->findNodeBySourceUrl(NULL, $source_field, $explicit_source_url);
        if ($nid !== NULL) {
          $resolved_uri = 'entity:node/' . $nid;
        }
        else {
          $unresolved_reason = "No imported node found for source {$explicit_source_url}.";
        }
      }
      elseif (preg_match('#^(?:entity:node/|internal:/node/)(\\d+)$#', $source_uri, $m)) {
        $source_url = rtrim($source_base_url, '/') . '/node/' . $m[1];
        $nid = $this->findNodeBySourceUrl(NULL, $source_field, $source_url);
        if ($nid !== NULL) {
          $resolved_uri = 'entity:node/' . $nid;
        }
        else {
          $unresolved_reason = "No imported node found for source {$source_url}.";
        }
      }
      elseif ($source_uri !== '') {
        // Stored as a link field stores it: a bare path gets `internal:`,
        // `mailto:` and other schemes stay, and what Url::fromUri() rejects
        // is not written (reported as unresolved, or kept as a placeholder
        // parent).
        $resolved_uri = (string) LinkRewriter::linkFieldUri($source_uri);
        if ($resolved_uri === '') {
          $unresolved_reason = "Link '{$source_uri}' is " . LinkRewriter::invalidUriReason($source_uri) . '.';
        }
      }

      // A link whose target was not migrated — most often a page left
      // unpublished on the source — is dropped, but dropping a PARENT takes
      // its whole subtree to the root with it. So a parent is kept as a
      // disabled "<nolink>" item: the children keep their place, and nothing
      // shows up in the site's navigation. A re-run after the page is
      // imported turns the same link (matched by uuid) back into a real,
      // enabled one. A childless link is still simply reported.
      $is_placeholder = FALSE;
      if ($resolved_uri === '') {
        if ($uuid === '' || !isset($parent_uuids[$uuid])) {
          $results[] = [
            'title' => $title,
            'status' => 'unresolved',
            'reason' => $unresolved_reason ?: 'No usable link target.',
          ];
          continue;
        }
        $is_placeholder = TRUE;
        $resolved_uri = self::PLACEHOLDER_LINK_URI;
      }

      $existing = NULL;
      if ($uuid !== '') {
        $matches = $link_storage->loadByProperties(['uuid' => $uuid]);
        $existing = $matches ? reset($matches) : NULL;
      }
      // Source parents arrive as "menu_link_content:<uuid>" plugin ids; the
      // uuid is preserved on import, so the target's plugin id is the same
      // string. A parent already on the target (an earlier run, or a link
      // this batch has not reached) is looked up in storage — the in-memory
      // map alone only knows what this call has written so far.
      $parent_uuid = (string) ($spec['parent'] ?? '');
      $parent_plugin = '';
      $parent_reason = '';
      if ($parent_uuid !== '' && !str_starts_with($parent_uuid, 'menu_link_content:')) {
        // A module- or view-provided parent ("standard.front_page"): its
        // plugin id is site config, not content, so pass it through and let
        // the target decide whether it knows it.
        $parent_plugin = $parent_uuid;
      }
      elseif ($parent_uuid !== '') {
        $parent_uuid_clean = substr($parent_uuid, strlen('menu_link_content:'));
        if (isset($uuid_to_plugin[$parent_uuid_clean])) {
          $parent_plugin = $uuid_to_plugin[$parent_uuid_clean];
        }
        elseif ($parent_uuid_clean !== '' && $link_storage->loadByProperties(['uuid' => $parent_uuid_clean])) {
          $parent_plugin = 'menu_link_content:' . $parent_uuid_clean;
          $uuid_to_plugin[$parent_uuid_clean] = $parent_plugin;
        }
        else {
          $parent_reason = "Parent link {$parent_uuid_clean} is neither in this import nor on the target; placed at the root.";
        }
      }

      // A link the target already has under another uuid (built by hand, or
      // by the project's setup) is the same menu item, not a second one: it
      // is taken over as it stands, and only its target is put right.
      $adopted = FALSE;
      if ($existing === NULL) {
        $existing = $this->findEquivalentMenuLink($link_storage, $menu, $parent_plugin, $title, $is_placeholder ? '' : $resolved_uri, $claimed);
        $adopted = $existing !== NULL;
      }
      if ($adopted) {
        $current_uri = (string) ($existing->link->uri ?? '');
        $relinked = !$is_placeholder
          && $this->menuLinkTargetKey($current_uri) !== $this->menuLinkTargetKey($resolved_uri);
        if ($relinked) {
          $existing->set('link', ['uri' => $resolved_uri]);
          $existing->save();
        }
        $claimed[(int) $existing->id()] = TRUE;
        if ($uuid !== '') {
          // Children name their parent by the SOURCE uuid.
          $uuid_to_plugin[$uuid] = 'menu_link_content:' . $existing->uuid();
        }
        $results[] = [
          'title' => $title,
          'status' => 'ok',
          'action' => $relinked ? 'relinked' : 'matched',
          'uri' => $relinked ? $resolved_uri : $current_uri,
          'parent' => $parent_plugin,
        ]
          + ($relinked ? ['previous_uri' => $current_uri] : [])
          + ($parent_reason !== '' ? ['warning' => $parent_reason] : []);
        continue;
      }

      $was_placeholder = $existing !== NULL
        && (string) ($existing->link->uri ?? '') === self::PLACEHOLDER_LINK_URI;

      if ($existing === NULL) {
        $values = [
          'menu_name' => $menu,
          'title' => $title,
          'link' => ['uri' => $resolved_uri],
          'weight' => (int) ($spec['weight'] ?? 0),
          'enabled' => !$is_placeholder && (bool) ($spec['enabled'] ?? TRUE),
          'expanded' => (bool) ($spec['expanded'] ?? FALSE),
        ];
        if ($uuid !== '') {
          $values['uuid'] = $uuid;
        }
        if ($parent_plugin !== '') {
          $values['parent'] = $parent_plugin;
        }
        $link = $link_storage->create($values);
        $action = 'created';
      }
      else {
        $link = $existing;
        $link->set('title', $title);
        $link->set('link', ['uri' => $resolved_uri]);
        $link->set('weight', (int) ($spec['weight'] ?? $link->getWeight()));
        if ($is_placeholder) {
          $link->set('enabled', FALSE);
        }
        elseif ($was_placeholder) {
          // The page exists now: the standing placeholder becomes the link
          // the source describes.
          $link->set('enabled', (bool) ($spec['enabled'] ?? TRUE));
        }
        // Re-running an import repairs the hierarchy, including flattening a
        // link the source keeps at the root. Only a parent we could not
        // resolve leaves the existing placement alone, rather than moving a
        // correctly nested link to the root on a partial re-run.
        if ($parent_reason === '') {
          $link->set('parent', $parent_plugin);
        }
        $action = 'updated';
      }

      $titles = is_array($spec['titles'] ?? NULL) ? $spec['titles'] : [];
      foreach ($titles as $langcode => $label) {
        if ($langcode === $link->language()->getId() || trim((string) $label) === '') {
          continue;
        }
        try {
          $translation = $link->hasTranslation($langcode)
            ? $link->getTranslation($langcode)
            : $link->addTranslation($langcode, []);
          $translation->set('title', trim((string) $label));
        }
        catch (\InvalidArgumentException $e) {
          // Language not enabled — skip.
        }
      }
      $link->save();
      $claimed[(int) $link->id()] = TRUE;
      $uuid_to_plugin[$link->uuid()] = 'menu_link_content:' . $link->uuid();
      $results[] = [
        'title' => $title,
        'status' => $is_placeholder ? 'placeholder' : 'ok',
        'action' => $action,
        'uri' => $resolved_uri,
        'parent' => $parent_plugin,
      ]
        + ($is_placeholder ? ['reason' => $unresolved_reason ?: 'No usable link target.'] : [])
        + ($parent_reason !== '' ? ['warning' => $parent_reason] : []);
    }

    return [
      'status' => 'ok',
      'menu' => $menu,
      'link_count' => count($results),
      'unresolved_count' => count(array_filter($results, static fn (array $row) => ($row['status'] ?? '') === 'unresolved')),
      'placeholder_count' => count(array_filter($results, static fn (array $row) => ($row['status'] ?? '') === 'placeholder')),
      'orphaned_count' => count(array_filter($results, static fn (array $row) => isset($row['warning']))),
      'matched_count' => count(array_filter($results, static fn (array $row) => in_array($row['action'] ?? '', ['matched', 'relinked'], TRUE))),
      'relinked_count' => count(array_filter($results, static fn (array $row) => ($row['action'] ?? '') === 'relinked')),
      'links' => $results,
    ];
  }

  /**
   * The link of this menu that already is the item a source link describes.
   *
   * Looked for among the links under the same parent only, so "Contact" in
   * the footer column is never taken for "Contact" in the main navigation's
   * sub-menu. Links this call has already written or taken over are left out.
   */
  protected function findEquivalentMenuLink($link_storage, string $menu, string $parent_plugin, string $title, string $uri, array $claimed): ?\Drupal\menu_link_content\MenuLinkContentInterface {
    $query = $link_storage->getQuery()->accessCheck(FALSE)->condition('menu_name', $menu);
    if ($parent_plugin === '') {
      $root = $query->orConditionGroup()->notExists('parent')->condition('parent', '');
      $query->condition($root);
    }
    else {
      $query->condition('parent', $parent_plugin);
    }
    $ids = array_diff(array_map('intval', $query->execute()), array_keys($claimed));
    if (!$ids) {
      return NULL;
    }
    $links = $link_storage->loadMultiple($ids);
    $candidates = [];
    foreach ($links as $id => $link) {
      $titles = [];
      foreach (array_keys($link->getTranslationLanguages()) as $langcode) {
        $titles[] = (string) $link->getTranslation($langcode)->getTitle();
      }
      $candidates[$id] = [
        'titles' => $titles,
        'target' => $this->menuLinkTargetKey((string) ($link->link->uri ?? '')),
      ];
    }
    $match = self::pickEquivalentMenuLink($candidates, $title, $uri === '' ? '' : $this->menuLinkTargetKey($uri));
    return $match === NULL ? NULL : $links[$match];
  }

  /**
   * Which candidate is the same menu item: same target first, then same title.
   *
   * A link to the same page is the same item whatever it is called; a link
   * with the same title under the same parent is the same item pointing
   * somewhere else (the caller then corrects its target). A link to nothing
   * (`<nolink>`, a placeholder) never matches by target. With several
   * candidates the first by id wins.
   *
   * @param array<int, array{titles: string[], target: string}> $candidates
   */
  public static function pickEquivalentMenuLink(array $candidates, string $title, string $target): ?int {
    ksort($candidates);
    if ($target !== '' && !str_starts_with($target, 'route:')) {
      foreach ($candidates as $id => $candidate) {
        if ($candidate['target'] === $target) {
          return (int) $id;
        }
      }
    }
    $wanted = mb_strtolower(trim($title));
    if ($wanted === '') {
      return NULL;
    }
    foreach ($candidates as $id => $candidate) {
      foreach ($candidate['titles'] as $candidate_title) {
        if (mb_strtolower(trim((string) $candidate_title)) === $wanted) {
          return (int) $id;
        }
      }
    }
    return NULL;
  }

  /**
   * A link uri in the one spelling two links to the same place share.
   *
   * `entity:node/5`, `internal:/node/5` and `internal:/about-us` (when that
   * is the alias of node 5) are the same target.
   */
  protected function menuLinkTargetKey(string $uri): string {
    return self::normalizeMenuLinkTarget(
      $uri,
      static fn (string $path): string => \Drupal::service('path_alias.manager')->getPathByAlias($path),
    );
  }

  /**
   * @param callable(string): string $alias_to_path
   *   Resolves an alias to its system path (returns the input when none).
   */
  public static function normalizeMenuLinkTarget(string $uri, callable $alias_to_path): string {
    $uri = trim($uri);
    if (preg_match('#^entity:([a-z_]+)/(\d+)$#', $uri, $m)) {
      return '/' . ($m[1] === 'taxonomy_term' ? 'taxonomy/term' : $m[1]) . '/' . $m[2];
    }
    if (str_starts_with($uri, 'internal:')) {
      $path = substr($uri, strlen('internal:'));
      $suffix = '';
      if (preg_match('/[?#]/', $path, $m, PREG_OFFSET_CAPTURE)) {
        $suffix = substr($path, $m[0][1]);
        $path = substr($path, 0, $m[0][1]);
      }
      $path = '/' . trim($path, '/');
      return ($path === '/' ? '/' : $alias_to_path($path)) . $suffix;
    }
    if (preg_match('#^https?://#i', $uri)) {
      return rtrim($uri, '/');
    }
    return $uri;
  }

  /**
   * The uuids other links in this batch hang under.
   *
   * A link named here is a parent, so it has to exist on the target even
   * when its own target page does not (::doImportMenuLinks keeps it as a
   * disabled placeholder); anything else can be dropped alone.
   */
  protected function parentUuids(array $links): array {
    $parents = [];
    foreach ($links as $spec) {
      $parent = (string) ($spec['parent'] ?? '');
      if (str_starts_with($parent, 'menu_link_content:')) {
        $parent = substr($parent, strlen('menu_link_content:'));
      }
      if ($parent !== '') {
        $parents[$parent] = TRUE;
      }
    }
    return $parents;
  }

  /**
   * The links, ordered so a parent is always written before its children.
   *
   * A source exports its links in whatever order it queries them (the
   * PageDesigner export sorts by weight), so a child routinely arrives
   * first. Its parent plugin id does not exist yet at that moment, the
   * `parent` value is dropped, and Drupal mounts the link at the root — the
   * import then reports every link as imported while the menu is flat.
   *
   * Links whose parent is outside this set (a module-provided link, an
   * already-imported one, or a broken reference) are roots for the purpose
   * of ordering; a parent cycle stops the walk, so those links keep their
   * input order instead of hanging the import.
   */
  protected function orderLinksParentsFirst(array $links): array {
    $links = array_values(array_filter($links, 'is_array'));
    $index_by_uuid = [];
    foreach ($links as $index => $spec) {
      $uuid = trim((string) ($spec['uuid'] ?? ''));
      if ($uuid !== '' && !isset($index_by_uuid[$uuid])) {
        $index_by_uuid[$uuid] = $index;
      }
    }

    $ordered = [];
    $seen = [];
    $emit = function (int $index) use (&$emit, &$ordered, &$seen, $links, $index_by_uuid): void {
      // Set before recursing: a cycle revisiting this link stops here.
      if (isset($seen[$index])) {
        return;
      }
      $seen[$index] = TRUE;
      $parent = (string) ($links[$index]['parent'] ?? '');
      if (str_starts_with($parent, 'menu_link_content:')) {
        $parent = substr($parent, strlen('menu_link_content:'));
      }
      if ($parent !== '' && isset($index_by_uuid[$parent]) && $index_by_uuid[$parent] !== $index) {
        $emit($index_by_uuid[$parent]);
      }
      $ordered[] = $links[$index];
    };
    foreach (array_keys($links) as $index) {
      $emit($index);
    }
    return $ordered;
  }

  /**
   * Create/update node translations: symmetric by default, detached on demand.
   *
   * ICMS shares one paragraph set across languages by default. A translation
   * whose paragraph structure matches the default language's
   * (`structureMatch: true`, stamped by the agent and re-verified here) is
   * written INTO translations of the shared paragraph entities, matched by
   * position. A mismatched language (`structureMatch: false`, shipped
   * without paragraphs) gets scalar node fields only, with the reason in the
   * summary — shared paragraphs are never silently replaced per language.
   *
   * A translation shipped with `mode: "detached"` owns its paragraph tree
   * (ICMS "detached content"): its paragraphs are created as
   * single-language entities in that language and set on the translation's
   * own field rows. That needs the layouts field translatable and the node
   * flagged `icms_detached_content` by the default-language import — the
   * ICMS presave hook mirrors the original's list over every translation of
   * an attached node, so without the flag the per-language set would not
   * survive the next save. The mode is chosen by the spec and the node's
   * flag, never by the field's translatability alone: on a target with
   * detached content the field is translatable for every page, and attached
   * pages must still translate in place.
   *
   * On a node that IS flagged, a structure-matched (`structureMatch: true`)
   * translation is written the detached way too, built from the same specs:
   * each translation renders its own list there, so text written into the
   * original's shared paragraphs would never reach it — and a new
   * translation would be saved with no sections at all (the ICMS presave
   * hook clones the new translation's own, empty, list). Summary:
   * `paragraphs_mode: detached` with a `note`. A language's own tree that
   * fails to build rolls back to a savepoint and costs that language's
   * sections only (summary `reason`), never the page. Any translation of a
   * flagged node that would be saved with no sections of its own (no
   * specs, mismatched, unstamped, or a failed tree) gets the original's
   * list, which the hook clones into its language (`paragraphs_mode:
   * cloned`, with a `note`). One that still ends up empty while the
   * original's list is not empty is reported with `status: error` (and in
   * the import's `warnings`), never as a success.
   *
   * @param int $nid
   *   The saved default-language node ID.
   * @param array $translations
   *   Translation specs
   *   ({langcode, node.attributes, paragraphs, mode?, structureMatch?,
   *   structureReason?}).
   *
   * @return array
   *   One summary entry per requested translation.
   */
  protected function writeTranslations(int $nid, array $translations): array {
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node_storage->resetCache([$nid]);
    /** @var \Drupal\node\NodeInterface $node */
    $node = $node_storage->load($nid);
    if ($node === NULL) {
      throw new \RuntimeException("Node {$nid} disappeared before translation write.");
    }
    $paragraph_storage = $this->entityTypeManager->hasDefinition('paragraph')
      ? $this->entityTypeManager->getStorage('paragraph')
      : NULL;
    $layouts_field = $this->layoutsFieldName();
    // A node flagged as detached content (by the default-language import)
    // gives every translation its own paragraph tree: the ICMS presave hook
    // stops mirroring the original's list and clones it only into a NEW
    // translation — from whatever that translation's field holds.
    $node_detached = self::isDetachedNode($node, $layouts_field);

    $summary = [];
    foreach ($translations as $translation_spec) {
      if (!is_array($translation_spec)) {
        continue;
      }
      $langcode = (string) ($translation_spec['langcode'] ?? '');
      if ($langcode === '' || $langcode === $node->language()->getId()) {
        continue;
      }

      $exists = $node->hasTranslation($langcode);
      try {
        $translation = $exists
          ? $node->getTranslation($langcode)
          : $node->addTranslation($langcode, []);
      }
      catch (\InvalidArgumentException $e) {
        $summary[] = [
          'langcode' => $langcode,
          'status' => 'skipped',
          'reason' => 'Language is not enabled on the target site.',
        ];
        continue;
      }

      $attrs = is_array($translation_spec['node']['attributes'] ?? NULL)
        ? $translation_spec['node']['attributes']
        : [];
      unset($attrs['langcode']);
      $media_count = 0;
      $this->applyNodeAttributes($translation, $attrs, $media_count);
      // Aliases are per language: the French page keeps the French path.
      $this->applyPathAlias($translation, (string) ($translation_spec['node']['path_alias'] ?? ''));

      $paragraph_specs = is_array($translation_spec['paragraphs'] ?? NULL)
        ? $translation_spec['paragraphs']
        : [];
      $paragraphs_translated = FALSE;
      $paragraphs_mode = 'shared';
      $paragraphs_note = NULL;
      $own_tree_reason = NULL;
      $symmetric_reason = NULL;
      $structure_partial = [];
      $untranslated_fields = [];
      $old_ref_ids = [];
      $status_applied_before = $this->paragraphStatusApplied;
      $status_skipped_before = $this->paragraphStatusSkipped;
      $field_definition = $translation->hasField($layouts_field)
        ? $translation->getFieldDefinition($layouts_field)
        : NULL;

      $mode = self::translationParagraphMode(
        $translation_spec,
        $field_definition !== NULL && $field_definition->isTranslatable(),
        $node_detached,
      );
      $detached_reason = NULL;
      if ($mode === 'detached_unsupported') {
        $detached_reason = "Field {$layouts_field} is not translatable on this target; the translation's own sections cannot be stored. Make the field translatable (ICMS detached content) and re-import.";
      }
      elseif ($mode === 'detached' && !$node->hasField(self::DETACHED_CONTENT_FLAG)) {
        $mode = 'detached_unsupported';
        $detached_reason = 'This target has no detached-content support (icms_core_logic with the ' . self::DETACHED_CONTENT_FLAG . ' flag); the per-language sections would be mirrored over on the next save. Update ICMS and re-import.';
      }
      elseif ($mode === 'detached' && !(bool) $node->get(self::DETACHED_CONTENT_FLAG)->value) {
        $mode = 'detached_unsupported';
        $detached_reason = 'The node is not flagged ' . self::DETACHED_CONTENT_FLAG . '; the default-language import must set it before a translation can own its sections.';
      }

      if ($mode === 'detached' && $paragraph_specs && $paragraph_storage !== NULL) {
        // One language's tree that the target cannot hold (an unknown field,
        // a bad bundle, too deep) costs that language's sections only, never
        // the page: its half-built paragraphs (and their media) roll back to
        // this savepoint and the translation is reported with the reason.
        $report_before = [$this->mediaReport, $this->mediaWarnings, $this->linkWarnings, $media_count];
        // Autogenerated savepoint name: a language code such as pt-br is not
        // a valid SQL identifier.
        $savepoint = $this->database->startTransaction();
        try {
          $old_ref_ids = $this->writeOwnParagraphTree(
            $node,
            $translation,
            $exists,
            $layouts_field,
            $paragraph_specs,
            $paragraph_storage,
            $media_count,
          );
          unset($savepoint);
          $paragraphs_translated = TRUE;
          $paragraphs_mode = 'detached';
          if (($translation_spec['mode'] ?? NULL) !== 'detached') {
            // Structure-matched, but the node is detached content: writing
            // into the original's shared paragraphs would never reach this
            // language's own list. Built from the same specs instead.
            $paragraphs_note = 'Structure matches the default language; written as this language\'s own sections because the node is detached content (' . self::DETACHED_CONTENT_FLAG . ').';
          }
        }
        catch (\Throwable $e) {
          $savepoint->rollBack();
          unset($savepoint);
          [$this->mediaReport, $this->mediaWarnings, $this->linkWarnings, $media_count] = $report_before;
          $old_ref_ids = [];
          foreach (['paragraph', 'media', 'file'] as $entity_type_id) {
            if ($this->entityTypeManager->hasDefinition($entity_type_id)) {
              $this->entityTypeManager->getStorage($entity_type_id)->resetCache();
            }
          }
          $own_tree_reason = $e->getMessage();
          $this->logger->warning('icms_mcp: sections of translation @langcode of node @nid not written: @msg', [
            '@langcode' => $langcode,
            '@nid' => $nid,
            '@msg' => $own_tree_reason,
          ]);
        }
      }
      elseif (
        $mode === 'symmetric'
        && $paragraph_specs
        && $paragraph_storage !== NULL
        && $field_definition !== NULL
      ) {
        // Symmetric model: the layouts field is shared across languages, and
        // the agent verified this language's paragraph structure matches the
        // default language's. Write its content into translations of the
        // shared paragraph entities, matched by position — after our own
        // verification pass, so a drifted target never gets half-translated.
        try {
          $shared = $this->loadSharedParagraphs($node, $layouts_field);
          $specs = $this->sortParagraphsBySequence($paragraph_specs);
          $symmetric_reason = $this->verifySharedParagraphStructure($shared, $specs, 0, $structure_partial);
          if ($symmetric_reason === NULL) {
            foreach ($specs as $index => $para) {
              $para_fields = $para['attributes'] ?? $para['fields'] ?? [];
              $this->translateParagraphRecursive(
                $shared[$index],
                is_array($para_fields) ? $para_fields : [],
                $langcode,
                $media_count,
                $untranslated_fields,
                0,
                array_key_exists('status', $para) && $para['status'] !== NULL ? (bool) $para['status'] : NULL,
              );
            }
            $paragraphs_translated = TRUE;
            $paragraphs_mode = 'symmetric';
          }
        }
        catch (\Throwable $e) {
          $symmetric_reason = 'symmetric translation failed: ' . $e->getMessage();
        }
      }

      // Safety net for a detached node: a translation about to be saved with
      // no sections of its own (no specs, a structure mismatch, an unstamped
      // spec, or an own tree that failed above) gets the original's list.
      // The ICMS presave hook then clones it into this language — a new
      // translation because it is new, an existing one because it shares
      // paragraphs — so the page shows the default language's sections
      // instead of none.
      // Only a detached node has the layouts field for certain: a scalar-only
      // import may target a bundle without it.
      $original_layouts = $node_detached ? $node->getUntranslated()->get($layouts_field) : NULL;
      if (
        $node_detached
        && $original_layouts !== NULL
        && $translation->get($layouts_field)->isEmpty()
        && !$original_layouts->isEmpty()
      ) {
        $translation->set($layouts_field, $original_layouts->getValue());
        $paragraphs_mode = 'cloned';
        $paragraphs_note = 'The node is detached content and this language brought no sections of its own; the default language\'s sections were cloned for it (untranslated text). Translate them on the target or re-import with paragraphs.';
      }

      $translation->save();

      // A translation of a detached node renders only its own list: saved
      // empty while the original has sections, the page shows nothing in
      // this language. Never a success, whatever was written before.
      $sections_missing = $node_detached
        && $original_layouts !== NULL
        && $translation->get($layouts_field)->isEmpty()
        && !$original_layouts->isEmpty();
      if ($sections_missing) {
        $paragraphs_translated = FALSE;
        $this->logger->error('icms_mcp: translation @langcode of node @nid was saved without sections on a detached node.', [
          '@langcode' => $langcode,
          '@nid' => $nid,
        ]);
      }

      // Best-effort cleanup of this language's previous paragraph set,
      // after the translation save committed the new references.
      if ($old_ref_ids && $paragraph_storage !== NULL) {
        foreach ($paragraph_storage->loadMultiple(array_values($old_ref_ids)) as $old) {
          try {
            $old->delete();
          }
          catch (\Throwable $e) {
            // Best effort.
          }
        }
      }

      $entry = [
        'langcode' => $langcode,
        'status' => 'ok',
        'action' => $exists ? 'updated' : 'created',
        'paragraph_count' => count($paragraph_specs),
        'paragraphs_translated' => $paragraphs_translated,
        'paragraphs_mode' => $paragraphs_mode,
        'media_count' => $media_count,
      ];
      if ($paragraphs_note !== NULL) {
        $entry['note'] = $paragraphs_note;
      }
      if ($sections_missing) {
        $entry['status'] = 'error';
        $entry['error'] = 'The node is detached content and this translation was saved without sections: the page renders empty in this language. Re-import the page.';
      }
      // What the language shows instead of its own sections: on a detached
      // node a clone of the default language's, otherwise the shared ones.
      $instead = $paragraphs_mode === 'cloned'
        ? 'the default language\'s sections were cloned for it'
        : 'paragraphs stay shared';
      if ($detached_reason !== NULL) {
        $entry['reason'] = $detached_reason;
      }
      elseif ($own_tree_reason !== NULL) {
        $entry['reason'] = "This language's own sections could not be written ({$own_tree_reason}); scalar fields were translated, {$instead}.";
      }
      elseif (($translation_spec['structureMatch'] ?? NULL) === FALSE) {
        $entry['reason'] = (string) ($translation_spec['structureReason']
          ?? 'paragraph structure differs from the default language; sections not imported.');
      }
      elseif ($paragraph_specs && !$paragraphs_translated) {
        $entry['reason'] = $symmetric_reason !== NULL
          ? "Symmetric translation aborted ({$symmetric_reason}); scalar fields were translated, {$instead}."
          : "The translation is neither structure-matched nor detached; scalar fields were translated, {$instead}.";
      }
      if ($untranslated_fields) {
        // Fields whose target config keeps them shared across languages —
        // step-2 setup work (mark them translatable), not a migration error.
        $entry['untranslated_fields'] = array_values(array_unique($untranslated_fields));
      }
      if ($structure_partial) {
        // Child paragraphs the translation named but the target does not
        // hold (or the reverse): translated by position as far as both go,
        // the difference reported here rather than withholding the language.
        $entry['structure_partial'] = $structure_partial;
      }
      // Per language, so the migrator can say which translation's paragraph
      // states landed and which the target could not keep apart.
      $status_applied = $this->paragraphStatusApplied - $status_applied_before;
      $status_skipped = $this->paragraphStatusSkipped - $status_skipped_before;
      if ($status_applied > 0) {
        $entry['paragraph_status_applied'] = $status_applied;
      }
      if ($status_skipped > 0) {
        $entry['paragraph_status_skipped'] = $status_skipped;
      }
      $summary[] = $entry;
    }

    return $summary;
  }

  /**
   * Import-level warnings for translation summary entries that failed.
   *
   * @param array $summary
   *   The writeTranslations() summary.
   *
   * @return string[]
   *   One line per entry with `status: error`, naming its language.
   */
  public static function translationErrorWarnings(array $summary): array {
    $warnings = [];
    foreach ($summary as $entry) {
      if (is_array($entry) && ($entry['status'] ?? NULL) === 'error') {
        $warnings[] = sprintf("translation '%s': %s", $entry['langcode'] ?? '?', $entry['error'] ?? 'not written');
      }
    }
    return $warnings;
  }

  /**
   * Which paragraph write a translation spec asks for.
   *
   * - `detached`: the spec says `mode: "detached"` and the layouts field is
   *   translatable — the translation gets its own single-language tree.
   * - `detached_unsupported`: the spec asks for it but the field cannot hold
   *   per-language rows — scalar fields only, with the reason reported.
   * - `symmetric`: `structureMatch: true` on an attached node — written into
   *   translations of the shared paragraphs by position, whether or not the
   *   field is translatable.
   * - `detached` as well for `structureMatch: true` on a node flagged
   *   `icms_detached_content` with a translatable field: there every
   *   translation renders its own list, so writing into the original's
   *   shared paragraphs would never reach this language. The matched specs
   *   have the same shape and build the language's own tree.
   * - `shared`: nothing is written to paragraphs.
   *
   * The field's translatability alone never selects a per-language set: on a
   * target with detached content every page's field is translatable and
   * attached pages are mirrored from the original on save, so a per-language
   * set written without the detached flag would be replaced by the next
   * editorial save. Only the node's flag (`$node_detached`) does.
   */
  public static function translationParagraphMode(array $spec, bool $field_translatable, bool $node_detached = FALSE): string {
    if (($spec['mode'] ?? NULL) === 'detached') {
      return $field_translatable ? 'detached' : 'detached_unsupported';
    }
    if (($spec['structureMatch'] ?? NULL) === TRUE) {
      return $node_detached && $field_translatable ? 'detached' : 'symmetric';
    }
    return 'shared';
  }

  /**
   * Whether the node's translations own their paragraph lists.
   *
   * TRUE when the node carries the ICMS detached-content flag set to TRUE
   * and its layouts field is translatable — the two conditions under which
   * the ICMS presave hook keeps a per-language list instead of mirroring
   * the original's.
   */
  protected static function isDetachedNode(NodeInterface $node, string $layouts_field): bool {
    return $node->hasField(self::DETACHED_CONTENT_FLAG)
      && (bool) $node->get(self::DETACHED_CONTENT_FLAG)->value
      && $node->hasField($layouts_field)
      && $node->getFieldDefinition($layouts_field)->isTranslatable();
  }

  /**
   * Give a translation of a detached node its own paragraph tree.
   *
   * The paragraphs are created as single-language entities in the
   * translation's language and set on the translation's own field rows. They
   * are all created before the translation is touched, so a spec the target
   * cannot hold throws while the node is unchanged in memory (the caller
   * rolls the created entities back). The translation is not saved here
   * (except the empty first save of a new translation, see below); the
   * caller saves it and then deletes the returned previous paragraphs.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The default-language node.
   * @param \Drupal\node\NodeInterface $translation
   *   The translation that gets the tree.
   * @param bool $exists
   *   Whether the translation existed before this import.
   * @param string $layouts_field
   *   The layouts field name.
   * @param array $paragraph_specs
   *   The translation's top-level paragraph specs.
   * @param \Drupal\Core\Entity\EntityStorageInterface $paragraph_storage
   *   The paragraph storage.
   * @param int $media_count
   *   Media counter, incremented for media the paragraphs reference.
   *
   * @return int[]
   *   IDs of the translation's previous paragraphs, to delete after the save.
   *   Paragraphs the default language references are never included.
   */
  protected function writeOwnParagraphTree(
    NodeInterface $node,
    NodeInterface $translation,
    bool $exists,
    string $layouts_field,
    array $paragraph_specs,
    EntityStorageInterface $paragraph_storage,
    int &$media_count,
  ): array {
    $langcode = $translation->language()->getId();
    $created = [];
    $child_paragraph_count = 0;
    $detached_specs = self::closeOpenSpacingEdges(
      $this->sortParagraphsBySequence($paragraph_specs),
      fn (string $bundle): ?array => $this->catalogBuilder->optionDefinitionsForBundle($bundle),
    );
    foreach ($detached_specs as $para) {
      // Born in the translation's language, nested children included.
      $entity = $this->createParagraphFromSpec(
        [
          'type' => $para['type'] ?? '',
          'fields' => $para['attributes'] ?? $para['fields'] ?? [],
          'options' => $para['options'] ?? [],
          'status' => $para['status'] ?? NULL,
        ],
        $paragraph_storage,
        $child_paragraph_count,
        $media_count,
        0,
        $langcode,
      );
      // As on the default-language page: fields the project fills from the
      // page, here from this language's page.
      $this->copyFieldsFromPage($entity, $translation);
      $created[] = [
        'target_id' => $entity->id(),
        'target_revision_id' => $entity->getRevisionId(),
      ];
    }
    // A translation added in this call is saved once empty first: the ICMS
    // presave hook clones the original's tree into every NEW translation of
    // a detached node, and it would clone — and orphan — the paragraphs
    // created above if they were already on the field. Saved with no rows,
    // the hook finds nothing to clone; the caller's save then keeps the
    // imported list (not new, shares nothing).
    if (!$exists) {
      $translation->set($layouts_field, []);
      $translation->save();
    }
    // The translation's previous rows are replaced and deleted after the
    // save — unless they are the default language's own paragraphs (a
    // translation that still shares the original's list): deleting those
    // would empty the original.
    $shared_ids = [];
    foreach ($node->getUntranslated()->get($layouts_field) as $item) {
      $target_id = (int) ($item->target_id ?? 0);
      if ($target_id > 0) {
        $shared_ids[$target_id] = $target_id;
      }
    }
    $old_ref_ids = [];
    foreach ($translation->get($layouts_field) as $item) {
      $target_id = (int) ($item->target_id ?? 0);
      if ($target_id > 0 && !isset($shared_ids[$target_id])) {
        $old_ref_ids[$target_id] = $target_id;
      }
    }
    $translation->set($layouts_field, $created);
    return $old_ref_ids;
  }

  /**
   * Ordered shared paragraph entities referenced by the default language.
   */
  protected function loadSharedParagraphs(\Drupal\node\NodeInterface $node, string $layouts_field): array {
    $entities = [];
    if (!$node->hasField($layouts_field)) {
      return $entities;
    }
    foreach ($node->get($layouts_field) as $item) {
      $entity = $item->entity ?? NULL;
      if ($entity instanceof \Drupal\paragraphs\ParagraphInterface) {
        $entities[] = $entity;
      }
    }
    return $entities;
  }

  /**
   * Verify translation specs align with the shared paragraphs positionally.
   *
   * Checks counts and bundles at every nesting level BEFORE any write, so a
   * target that drifted from the pivot (manual edits, partial earlier import)
   * never ends up with answers attached to the wrong questions. Returns NULL
   * on a full match, otherwise a human-readable mismatch description.
   */
  protected function verifySharedParagraphStructure(array $entities, array $specs, int $depth = 0, array &$partial = []): ?string {
    if ($depth > 8) {
      return 'paragraph nesting exceeds the supported depth of 8';
    }
    if (count($entities) !== count($specs)) {
      if ($depth === 0) {
        return sprintf('%d paragraphs on the target, %d in the translation', count($entities), count($specs));
      }
      // Child level: a media the target could not resolve, an item an editor
      // removed — the paragraphs that exist on both sides still pair by
      // position. Recorded, not fatal: refusing here kept whole pages in the
      // default language over one missing logo.
      $partial[] = [
        'depth' => $depth,
        'target_count' => count($entities),
        'translation_count' => count($specs),
      ];
    }
    foreach (array_values($specs) as $index => $spec) {
      if (!is_array($spec)) {
        return sprintf('position %d: translation paragraph is not an object', $index);
      }
      if (!isset($entities[$index])) {
        break;
      }
      $entity = $entities[$index];
      $bundle = $this->stripJsonApiPrefix((string) ($spec['type'] ?? ''));
      if ($bundle !== '' && $bundle !== $entity->bundle()) {
        return sprintf("position %d: bundle '%s' on the target, '%s' in the translation", $index, $entity->bundle(), $bundle);
      }
      $fields = $spec['attributes'] ?? $spec['fields'] ?? [];
      if (!is_array($fields)) {
        continue;
      }
      foreach ($fields as $name => $value) {
        if (!$entity->hasField($name)) {
          continue;
        }
        $definition = $entity->getFieldDefinition($name);
        if ($definition->getType() !== 'entity_reference_revisions' || (string) ($definition->getSetting('target_type') ?? '') !== 'paragraph') {
          continue;
        }
        $child_entities = [];
        foreach ($entity->get($name) as $item) {
          if (($item->entity ?? NULL) instanceof \Drupal\paragraphs\ParagraphInterface) {
            $child_entities[] = $item->entity;
          }
        }
        $child_partial = [];
        $mismatch = $this->verifySharedParagraphStructure($child_entities, $this->normalizeList($value), $depth + 1, $child_partial);
        if ($mismatch !== NULL) {
          return sprintf('position %d, field %s: %s', $index, $name, $mismatch);
        }
        foreach ($child_partial as $item) {
          $partial[] = $item + ['position' => $index, 'field' => $name];
        }
      }
    }
    return NULL;
  }

  /**
   * Write one language's content into translations of a shared paragraph.
   *
   * Symmetric model: only translatable fields are written — a
   * non-translatable field keeps its shared value and is reported in
   * `untranslated_fields` (making it translatable is target setup, not a
   * migration error). Child paragraph references recurse positionally; the
   * structure was verified up front. Blökkli behavior settings are
   * entity-level, so they stay shared.
   */
  protected function translateParagraphRecursive(
    \Drupal\paragraphs\ParagraphInterface $paragraph,
    array $fields,
    string $langcode,
    int &$media_count,
    array &$untranslated_fields,
    int $depth = 0,
    ?bool $status = NULL,
  ): void {
    if ($depth > 8) {
      throw new \RuntimeException('Paragraph nesting exceeds the supported depth of 8.');
    }
    $translation = $paragraph->hasTranslation($langcode)
      ? $paragraph->getTranslation($langcode)
      : $paragraph->addTranslation($langcode, []);
    // Publication state is per language on a translatable paragraph: Drupal
    // keeps no per-field fallback once the translation exists, so an element
    // the source left unpublished in French only has to be sent as such.
    // Absent means published, as on the default-language path.
    if ($status !== NULL) {
      $status_definition = $translation->hasField('status') ? $translation->getFieldDefinition('status') : NULL;
      if ($status_definition !== NULL && $status_definition->isTranslatable()) {
        $translation->setPublished($status);
        $this->paragraphStatusApplied++;
      }
      else {
        // Shared across languages on this bundle: setting it here would
        // silently unpublish (or publish) every language. Reported instead.
        $this->paragraphStatusSkipped++;
        $untranslated_fields[] = 'status';
      }
    }
    foreach ($fields as $name => $value) {
      if (!$translation->hasField($name)) {
        continue;
      }
      $definition = $translation->getFieldDefinition($name);
      if ($definition->getType() === 'entity_reference_revisions' && (string) ($definition->getSetting('target_type') ?? '') === 'paragraph') {
        $child_entities = [];
        foreach ($paragraph->get($name) as $item) {
          if (($item->entity ?? NULL) instanceof \Drupal\paragraphs\ParagraphInterface) {
            $child_entities[] = $item->entity;
          }
        }
        foreach (array_values($this->normalizeList($value)) as $index => $child_spec) {
          if (!is_array($child_spec) || !isset($child_entities[$index])) {
            continue;
          }
          $child_fields = $child_spec['fields'] ?? $child_spec['attributes'] ?? [];
          $this->translateParagraphRecursive(
            $child_entities[$index],
            is_array($child_fields) ? $child_fields : [],
            $langcode,
            $media_count,
            $untranslated_fields,
            $depth + 1,
            array_key_exists('status', $child_spec) && $child_spec['status'] !== NULL ? (bool) $child_spec['status'] : NULL,
          );
        }
        continue;
      }
      if (!$definition->isTranslatable()) {
        $untranslated_fields[] = $name;
        continue;
      }
      $this->setEntityField($translation, $name, $value, $media_count);
    }
    $translation->save();
  }

  /**
   * Create one paragraph and recursively materialize paragraph/media fields.
   */
  protected function createParagraphFromSpec(
    array $spec,
    $paragraph_storage,
    int &$child_paragraph_count,
    int &$media_count,
    int $depth = 0,
    string $langcode = '',
  ): \Drupal\paragraphs\ParagraphInterface {
    if ($depth > 8) {
      throw new \RuntimeException('Paragraph nesting exceeds the supported depth of 8.');
    }

    $bundle = $this->stripJsonApiPrefix((string) ($spec['type'] ?? ''));
    if ($bundle === '') {
      throw new \InvalidArgumentException('Nested paragraph is missing its type.');
    }

    // Paragraphs must be born in the node's language, not the site default:
    // otherwise the default-language content is stored under the wrong
    // langcode and a later translation write for the site default language
    // OVERWRITES it (symmetric translations match by position on the shared
    // paragraph set, so the language identity of the base row is load-bearing).
    /** @var \Drupal\paragraphs\ParagraphInterface $entity */
    $entity = $paragraph_storage->create(
      ['type' => $bundle] + ($langcode !== '' ? ['langcode' => $langcode] : []),
    );
    // A source element the editor never published migrates unpublished rather
    // than not at all: the content reaches the target and an editor decides
    // there. Absent means published, which is every ordinary paragraph.
    if (array_key_exists('status', $spec) && $spec['status'] !== NULL) {
      $entity->setPublished((bool) $spec['status']);
    }
    $fields = $spec['fields'] ?? $spec['attributes'] ?? [];
    if (!is_array($fields)) {
      throw new \InvalidArgumentException("Fields for paragraph '{$bundle}' must be an object.");
    }

    foreach ($fields as $name => $value) {
      if (!$entity->hasField($name)) {
        throw new \InvalidArgumentException("Field '{$name}' does not exist on paragraph:{$bundle}.");
      }
      $definition = $entity->getFieldDefinition($name);
      $field_type = $definition->getType();
      $target_type = (string) ($definition->getSetting('target_type') ?? '');

      if ($field_type === 'entity_reference_revisions' && $target_type === 'paragraph') {
        $references = [];
        foreach ($this->normalizeList($value) as $child_spec) {
          if (!is_array($child_spec)) {
            throw new \InvalidArgumentException("Child value for '{$name}' must be an object.");
          }
          $child = $this->createParagraphFromSpec(
            $child_spec,
            $paragraph_storage,
            $child_paragraph_count,
            $media_count,
            $depth + 1,
            $langcode,
          );
          $references[] = [
            'target_id' => $child->id(),
            'target_revision_id' => $child->getRevisionId(),
          ];
          $child_paragraph_count++;
        }
        $entity->set($name, $references);
        continue;
      }

      $this->setEntityField($entity, $name, $value, $media_count);
    }

    $options = $spec['options'] ?? [];
    if ($options) {
      if (!is_array($options)) {
        throw new \InvalidArgumentException("Blökkli options for paragraph '{$bundle}' must be an object.");
      }
      $entity->setBehaviorSettings('paragraphs_blokkli_data', $options);
    }

    $entity->save();
    return $entity;
  }

  /**
   * Fill a section's empty fields the project says come from its page.
   *
   * A component that lists "what belongs to this page" (the products of the
   * page's own industry) needs the page's term on the section. The source
   * has no such value to migrate: there the list read it from the page.
   * The project declares the pairing on the bundle's description entry:
   *
   * @code
   * # icms_mcp.catalog_descriptions
   * descriptions:
   *   paragraph:
   *     example_layout_related:
   *       fieldsFromPage:
   *         field_example_topic: field_page_topic
   * @endcode
   *
   * Only an empty section field is filled, only from a page field that has a
   * value, and only when both fields hold the same kind of value. A value
   * the import sent is never replaced.
   */
  protected function copyFieldsFromPage(
    \Drupal\paragraphs\ParagraphInterface $paragraph,
    \Drupal\Core\Entity\FieldableEntityInterface $page,
  ): void {
    $declared = \Drupal::config('icms_mcp.catalog_descriptions')
      ->get('descriptions.paragraph.' . $paragraph->bundle() . '.fieldsFromPage');
    $copied = FALSE;
    foreach (self::fieldsFromPageMap($declared) as $field => $page_field) {
      if (!$paragraph->hasField($field) || !$page->hasField($page_field)) {
        continue;
      }
      if (!$paragraph->get($field)->isEmpty() || $page->get($page_field)->isEmpty()) {
        continue;
      }
      $target = $paragraph->getFieldDefinition($field);
      $source = $page->getFieldDefinition($page_field);
      if ($target->getType() !== $source->getType()
        || $target->getSetting('target_type') !== $source->getSetting('target_type')) {
        continue;
      }
      $values = $page->get($page_field)->getValue();
      $cardinality = $target->getFieldStorageDefinition()->getCardinality();
      if ($cardinality > 0) {
        $values = array_slice($values, 0, $cardinality);
      }
      $paragraph->set($field, $values);
      $copied = TRUE;
    }
    if ($copied) {
      $paragraph->save();
    }
  }

  /**
   * The declared `fieldsFromPage` pairs: section field => page field.
   *
   * @return array<string, string>
   */
  public static function fieldsFromPageMap(mixed $declared): array {
    $map = [];
    foreach (is_array($declared) ? $declared : [] as $field => $page_field) {
      $field = is_string($field) ? trim($field) : '';
      $page_field = is_string($page_field) ? trim($page_field) : '';
      if ($field !== '' && $page_field !== '') {
        $map[$field] = $page_field;
      }
    }
    return $map;
  }

  /**
   * Apply one non-paragraph field value, resolving reference field types.
   *
   * Shared by paragraph fields and node attributes so both resolve media and
   * taxonomy references and tablefield payloads identically; anything else is
   * set verbatim. Paragraph child references are NOT handled here — they need
   * recursive materialization and stay in createParagraphFromSpec.
   */
  protected function setEntityField(
    \Drupal\Core\Entity\FieldableEntityInterface $entity,
    string $name,
    mixed $value,
    int &$media_count,
  ): void {
    $definition = $entity->getFieldDefinition($name);
    $field_type = $definition->getType();
    $target_type = (string) ($definition->getSetting('target_type') ?? '');

    if ($field_type === 'entity_reference' && $target_type === 'media') {
      $references = [];
      foreach ($this->normalizeList($value) as $media_spec) {
        // An asset that cannot be resolved — unreachable, wrong type for the
        // field, rejected by validation — costs that asset only. Failing the
        // node here loses every other field on the page for one bad file.
        try {
          $target_id = $this->resolveMediaReference($media_spec, $definition);
        }
        catch (\Throwable $e) {
          $this->mediaWarnings[] = sprintf(
            "Field '%s' on %s:%s: skipped one media item — %s",
            $name,
            $entity->getEntityTypeId(),
            $entity->bundle(),
            $e->getMessage(),
          );
          $this->logger->warning('icms_mcp: skipped media on @field: @msg', [
            '@field' => $name,
            '@msg' => $e->getMessage(),
          ]);
          continue;
        }
        if ($target_id !== NULL) {
          $references[] = ['target_id' => $target_id];
          $media_count++;
        }
      }
      $entity->set($name, $references);
      return;
    }

    if ($field_type === 'entity_reference' && $target_type === 'taxonomy_term') {
      $references = [];
      foreach ($this->normalizeList($value) as $term_spec) {
        $target_id = $this->resolveTaxonomyReference($term_spec, $definition);
        if ($target_id !== NULL) {
          $references[] = ['target_id' => $target_id];
        }
      }
      $entity->set($name, $references);
      return;
    }

    if ($field_type === 'entity_reference' && $target_type === 'paragraphs_library_item') {
      // A link to a reusable component the catalog listed (`libraryItems`),
      // by uuid or id. Nothing is created here: an item that is gone leaves
      // the field empty and says so rather than pointing at nothing.
      $item_id = $this->resolveLibraryItemReference($value);
      if ($item_id === NULL) {
        $this->mediaWarnings[] = sprintf(
          "Field '%s' on %s:%s: the library item it names does not exist on this site — left empty",
          $name,
          $entity->getEntityTypeId(),
          $entity->bundle(),
        );
        $entity->set($name, []);
        return;
      }
      $entity->set($name, [['target_id' => $item_id]]);
      return;
    }

    if ($field_type === 'tablefield') {
      $entity->set($name, $this->buildTablefieldValue($value, $name, (string) $entity->bundle()));
      return;
    }

    if ($field_type === 'webform') {
      // The pivot names the target form by config id (`"kontakt"` or
      // `{target_id}`); the webform import ran before the pages, so it
      // exists — and when it does not, the field stays empty and says so
      // rather than pointing at nothing.
      $webform_id = is_array($value) ? (string) ($value['target_id'] ?? $value['id'] ?? '') : (string) $value;
      $webform_id = trim($webform_id);
      if ($webform_id === '') {
        $entity->set($name, []);
        return;
      }
      $exists = $this->entityTypeManager->hasDefinition('webform')
        && $this->entityTypeManager->getStorage('webform')->load($webform_id) !== NULL;
      if (!$exists) {
        $this->mediaWarnings[] = sprintf(
          "Field '%s' on %s:%s: webform '%s' does not exist on this site — left empty",
          $name,
          $entity->getEntityTypeId(),
          $entity->bundle(),
          $webform_id,
        );
        $entity->set($name, []);
        return;
      }
      $entity->set($name, [['target_id' => $webform_id]]);
      return;
    }

    $entity->set($name, $this->normalizeFieldValue($definition, $value));
  }

  /**
   * The id of an existing paragraphs library item named by uuid or id.
   *
   * @param mixed $value
   *   `{uuid}` or `{target_id}` (or a bare id); a list is read by its first
   *   entry.
   */
  protected function resolveLibraryItemReference(mixed $value): ?int {
    if (!$this->entityTypeManager->hasDefinition('paragraphs_library_item')) {
      return NULL;
    }
    if (is_array($value) && array_is_list($value)) {
      $value = $value[0] ?? NULL;
    }
    $storage = $this->entityTypeManager->getStorage('paragraphs_library_item');
    $uuid = is_array($value) ? trim((string) ($value['uuid'] ?? '')) : '';
    if ($uuid !== '') {
      $items = $storage->loadByProperties(['uuid' => $uuid]);
      $item = $items ? reset($items) : NULL;
      return $item ? (int) $item->id() : NULL;
    }
    $id = is_array($value) ? ($value['target_id'] ?? $value['id'] ?? NULL) : $value;
    if (!is_scalar($id) || !ctype_digit((string) $id)) {
      return NULL;
    }
    $item = $storage->load((int) $id);
    return $item ? (int) $item->id() : NULL;
  }

  /**
   * Convert the pivot's table shape into a tablefield storage value.
   *
   * The migration pivot emits `{rows, hasHeader?, caption?}`, where `rows` is
   * a list of rows, each a list of plain-text cells. The tablefield module
   * stores a 2D `value` map (row index → cell list) plus an optional caption;
   * its FieldType::setValue derives the rebuild rows/cols count from `value`.
   * tablefield has no header flag of its own — the default formatter renders
   * the first row as the header — so `hasHeader` is advisory and the header
   * row, when present, simply stays as row 0 of the data.
   */
  protected function buildTablefieldValue(mixed $value, string $name, string $bundle): array {
    if (!is_array($value)) {
      throw new \InvalidArgumentException("Field '{$name}' on paragraph:{$bundle} expects a table object.");
    }
    $rows_in = $value['rows'] ?? [];
    if (!is_array($rows_in)) {
      throw new \InvalidArgumentException("Field '{$name}' on paragraph:{$bundle} expects 'rows' to be a list of rows.");
    }

    $rows = [];
    foreach ($rows_in as $row) {
      if (!is_array($row)) {
        throw new \InvalidArgumentException("Field '{$name}' on paragraph:{$bundle} expects each table row to be a list of cells.");
      }
      $cells = [];
      foreach ($row as $cell) {
        $cells[] = is_scalar($cell) ? (string) $cell : '';
      }
      $rows[] = array_values($cells);
    }

    $table = ['value' => array_values($rows)];
    $caption = trim((string) ($value['caption'] ?? ''));
    if ($caption !== '') {
      $table['caption'] = $caption;
    }
    return $table;
  }

  /**
   * Resolve an existing media id or create media from a remote source URL.
   */
  protected function resolveMediaReference(mixed $value, FieldDefinitionInterface $definition): ?int {
    if (is_int($value) || (is_string($value) && ctype_digit($value))) {
      return (int) $value;
    }
    if (!is_array($value)) {
      return NULL;
    }
    if (!empty($value['target_id'])) {
      return (int) $value['target_id'];
    }

    $url = (string) ($value['preferred_url'] ?? $value['src'] ?? $value['url'] ?? '');
    if ($url === '') {
      return NULL;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], TRUE)) {
      throw new \InvalidArgumentException("Invalid media URL '{$url}'.");
    }

    $settings = $definition->getSetting('handler_settings') ?? [];
    $allowed = array_keys($settings['target_bundles'] ?? []);
    if (!$allowed) {
      $allowed = array_keys($this->bundleInfo->getBundleInfo('media'));
    }
    $bundle = $this->chooseMediaBundle($url, $allowed);
    if ($bundle === NULL) {
      throw new \RuntimeException(sprintf(
        "No allowed media bundle can hold '%s' (this field allows: %s). Add a bundle for that file type on the target, or drop the asset from the mapping.",
        basename((string) parse_url($url, PHP_URL_PATH)) ?: $url,
        $allowed ? implode(', ', $allowed) : 'none',
      ));
    }

    /** @var \Drupal\media\MediaTypeInterface|null $media_type */
    $media_type = $this->entityTypeManager->getStorage('media_type')->load($bundle);
    if ($media_type === NULL) {
      throw new \RuntimeException("Media type '{$bundle}' does not exist.");
    }
    $source_definition = $media_type->getSource()->getSourceFieldDefinition($media_type);
    if ($source_definition === NULL) {
      throw new \RuntimeException("Media type '{$bundle}' has no configured source field.");
    }
    $source_field = $source_definition->getName();
    $source_type = $source_definition->getType();

    if ($bundle === 'remote_video') {
      $existing_media = $this->entityTypeManager->getStorage('media')->getQuery()
        ->accessCheck(FALSE)
        ->condition('bundle', $bundle)
        ->condition($source_type === 'link' ? $source_field . '.uri' : $source_field, $url)
        ->range(0, 1)
        ->execute();
      if ($existing_media) {
        $media_id = (int) reset($existing_media);
        $this->captionExistingMedia($media_id, $value);
        $this->reportMedia($url, $media_id, $bundle, NULL);
        return $media_id;
      }
      $media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => $bundle,
        'name' => $this->mediaName($value, $url),
        'status' => 1,
      ]);
      $media->set($source_field, $source_type === 'link' ? ['uri' => $url] : $url);
      $this->applyMediaCaption($media, $value);
      $this->applyMediaTerms($media, $value);
      $this->validateAndSaveMedia($media);
      $this->reportMedia($url, (int) $media->id(), $bundle, NULL);
      return (int) $media->id();
    }

    if (!in_array($source_type, ['image', 'file'], TRUE)) {
      throw new \RuntimeException(
        "Unsupported source field type '{$source_type}' on media:{$bundle}."
      );
    }

    $file = $this->downloadRemoteFile($url);
    $existing_media = $this->entityTypeManager->getStorage('media')->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', $bundle)
      ->condition($source_field . '.target_id', $file->id())
      ->range(0, 1)
      ->execute();
    if ($existing_media) {
      $media_id = (int) reset($existing_media);
      $this->captionExistingMedia($media_id, $value);
      $this->reportMedia($url, $media_id, $bundle, $file);
      return $media_id;
    }

    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => $bundle,
      'name' => $this->mediaName($value, $url, $file),
      'status' => 1,
    ]);
    $field_value = ['target_id' => $file->id()];
    if ($source_type === 'image') {
      $field_value['alt'] = $this->truncateString($this->firstNonEmptyString([
        $value['alt'] ?? NULL,
        $value['title'] ?? NULL,
        $this->mediaName($value, $url, $file),
      ]), 512);
      $field_value['title'] = $this->truncateString(
        $this->firstNonEmptyString([$value['title'] ?? NULL]),
        1024,
      );
    }
    $media->set($source_field, $field_value);
    $this->applyMediaCaption($media, $value);
    $this->applyMediaTerms($media, $value);
    $this->validateAndSaveMedia($media);
    $this->reportMedia($url, (int) $media->id(), $bundle, $file);
    return (int) $media->id();
  }

  /**
   * Write a media descriptor's `caption` into the media's caption field.
   *
   * The caption belongs to the media (ICMS media types carry
   * `field_caption`), so a site whose node keeps its image caption in a
   * separate text field still shows it wherever the media is rendered.
   * Nothing is written when the media type has no caption field, when the
   * descriptor carries none, or when the media already has one (a media
   * reused by several pages keeps the first caption it was given).
   *
   * @return bool
   *   Whether the caption field was set.
   */
  protected function applyMediaCaption(\Drupal\media\MediaInterface $media, array $value): bool {
    $caption = trim((string) ($value['caption'] ?? ''));
    if ($caption === '' || !$media->hasField('field_caption') || !$media->get('field_caption')->isEmpty()) {
      return FALSE;
    }
    $definition = $media->getFieldDefinition('field_caption');
    if (in_array($definition->getType(), ['string', 'string_long'], TRUE)) {
      $caption = trim(html_entity_decode(strip_tags($caption), ENT_QUOTES | ENT_HTML5));
      $caption = $definition->getType() === 'string'
        ? $this->truncateString($caption, (int) ($definition->getSetting('max_length') ?? 255))
        : $caption;
      $media->set('field_caption', $caption);
    }
    else {
      $media->set('field_caption', $this->normalizeFieldValue($definition, $caption));
    }
    return TRUE;
  }

  /**
   * Caption and tag a media the import reuses, where it has neither yet.
   */
  protected function captionExistingMedia(int $media_id, array $value): void {
    if (trim((string) ($value['caption'] ?? '')) === '' && empty($value['terms'])) {
      return;
    }
    $media = $this->entityTypeManager->getStorage('media')->load($media_id);
    if (!$media instanceof \Drupal\media\MediaInterface) {
      return;
    }
    $captioned = $this->applyMediaCaption($media, $value);
    $tagged = $this->applyMediaTerms($media, $value);
    if ($captioned || $tagged) {
      $this->validateAndSaveMedia($media);
    }
  }

  /**
   * Tag a media with the source media's terms (`terms: [{uuid?, name}]`).
   *
   * Every taxonomy reference field of the media type gets the terms that
   * exist in its own vocabularies, matched by uuid (an imported vocabulary
   * keeps the source's) and then by name. A term is never created here: a
   * vocabulary the migration skipped leaves the media untagged. A field
   * that already holds terms is left alone (a reused media keeps its tags).
   *
   * @return bool
   *   Whether a field was set.
   */
  protected function applyMediaTerms(\Drupal\media\MediaInterface $media, array $value): bool {
    $wanted = array_values(array_filter($value['terms'] ?? [], 'is_array'));
    if (!$wanted || !$this->entityTypeManager->hasDefinition('taxonomy_term')) {
      return FALSE;
    }
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $set = FALSE;
    foreach ($media->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'entity_reference'
        || $definition->getSetting('target_type') !== 'taxonomy_term'
        || !$media->get($name)->isEmpty()) {
        continue;
      }
      $vocabularies = array_keys(($definition->getSetting('handler_settings') ?? [])['target_bundles'] ?? []);
      if (!$vocabularies) {
        continue;
      }
      $uuids = array_filter(array_map(static fn(array $term): string => (string) ($term['uuid'] ?? ''), $wanted));
      $names = array_filter(array_map(static fn(array $term): string => trim((string) ($term['name'] ?? '')), $wanted));
      $available = [];
      foreach (['uuid' => $uuids, 'name' => $names] as $property => $values) {
        if (!$values) {
          continue;
        }
        $ids = $storage->getQuery()->accessCheck(FALSE)
          ->condition('vid', $vocabularies, 'IN')
          ->condition($property, array_values($values), 'IN')
          ->execute();
        foreach ($storage->loadMultiple($ids) as $term) {
          $available[(int) $term->id()] = ['tid' => (int) $term->id(), 'uuid' => $term->uuid(), 'name' => (string) $term->label()];
        }
      }
      $tids = self::matchTerms($wanted, array_values($available));
      $cardinality = $definition->getFieldStorageDefinition()->getCardinality();
      if ($cardinality > 0) {
        $tids = array_slice($tids, 0, $cardinality);
      }
      if ($tids) {
        $media->set($name, array_map(static fn(int $tid): array => ['target_id' => $tid], $tids));
        $set = TRUE;
      }
    }
    return $set;
  }

  /**
   * The ids of the available terms the wanted ones are, in wanted order:
   * by uuid first, else by name (case-insensitive). Each term once.
   *
   * @param array $wanted
   *   `[{uuid?, name?}]` from the source media.
   * @param array $available
   *   `[{tid, uuid, name}]` of the target's terms in the field's vocabularies.
   */
  public static function matchTerms(array $wanted, array $available): array {
    $by_uuid = [];
    $by_name = [];
    foreach ($available as $term) {
      $by_uuid[(string) $term['uuid']] = (int) $term['tid'];
      $by_name[mb_strtolower(trim((string) $term['name']))] ??= (int) $term['tid'];
    }
    $tids = [];
    foreach ($wanted as $term) {
      $tid = $by_uuid[(string) ($term['uuid'] ?? '')] ?? $by_name[mb_strtolower(trim((string) ($term['name'] ?? '')))] ?? NULL;
      if ($tid !== NULL && !in_array($tid, $tids, TRUE)) {
        $tids[] = $tid;
      }
    }
    return $tids;
  }

  /**
   * Record one resolved media item for the import result.
   */
  protected function reportMedia(string $source_url, int $media_id, string $bundle, ?\Drupal\file\FileInterface $file): void {
    $file_url = NULL;
    $file_url_absolute = NULL;
    if ($file !== NULL) {
      $generator = $this->fileUrlGenerator ?? \Drupal::service('file_url_generator');
      // Root-relative: the URL is written into content, which must keep
      // working when the site moves to another host (preview → production).
      $file_url = $generator->generateString($file->getFileUri());
      $file_url_absolute = $generator->generateAbsoluteString($file->getFileUri());
    }
    $this->mediaReport[$source_url] = [
      'sourceUrl' => $source_url,
      'mediaId' => $media_id,
      'bundle' => $bundle,
      'fileUrl' => $file_url,
      'fileUrlAbsolute' => $file_url_absolute,
    ];
  }

  /**
   * Create unplaced document media for files only linked from text.
   *
   * The pivot lists them as `target.linkedDocuments[{src, title}]`. Each
   * becomes a media item of the first bundle that can hold the file (the
   * media library shows it; nothing references it yet) and is reported in
   * `media`, so the post-import pass rewrites the text link to the file URL.
   * A file that cannot be fetched costs that file only.
   *
   * @return string[]
   *   Warnings for documents that were not created.
   */
  protected function importLinkedDocuments(array $documents): array {
    $warnings = [];
    $all_bundles = array_keys($this->bundleInfo->getBundleInfo('media'));
    foreach ($documents as $document) {
      if (!is_array($document)) {
        continue;
      }
      $url = trim((string) ($document['src'] ?? $document['url'] ?? ''));
      if ($url === '' || isset($this->mediaReport[$url])) {
        continue;
      }
      try {
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], TRUE)) {
          throw new \InvalidArgumentException("Invalid document URL '{$url}'.");
        }
        $file = $this->downloadRemoteFile($url);
        // The bundle from the stored file, not the link: a media route
        // (`/de/media/123`) says nothing about what it serves.
        $bundle = $this->chooseMediaBundle('https://file.local/' . basename($file->getFileUri()), $all_bundles);
        if ($bundle === NULL || $bundle === 'remote_video') {
          throw new \RuntimeException("No media bundle can hold '" . basename($file->getFileUri()) . "'.");
        }
        /** @var \Drupal\media\MediaTypeInterface|null $media_type */
        $media_type = $this->entityTypeManager->getStorage('media_type')->load($bundle);
        $source_definition = $media_type?->getSource()->getSourceFieldDefinition($media_type);
        if ($media_type === NULL || $source_definition === NULL) {
          throw new \RuntimeException("Media type '{$bundle}' has no configured source field.");
        }
        $source_field = $source_definition->getName();
        $existing = $this->entityTypeManager->getStorage('media')->getQuery()
          ->accessCheck(FALSE)
          ->condition('bundle', $bundle)
          ->condition($source_field . '.target_id', $file->id())
          ->range(0, 1)
          ->execute();
        if ($existing) {
          $this->reportMedia($url, (int) reset($existing), $bundle, $file);
          continue;
        }
        $title = trim((string) ($document['title'] ?? ''));
        $media = $this->entityTypeManager->getStorage('media')->create([
          'bundle' => $bundle,
          'name' => $this->mediaName(['title' => $title], $url, $file),
          'status' => 1,
        ]);
        $field_value = ['target_id' => $file->id()];
        if ($source_definition->getType() === 'image') {
          $field_value['alt'] = $this->truncateString($title !== '' ? $title : $file->getFilename(), 512);
        }
        elseif ($source_definition->getType() === 'file') {
          $field_value['description'] = $this->truncateString($title, 255);
        }
        $media->set($source_field, $field_value);
        $this->validateAndSaveMedia($media);
        $this->reportMedia($url, (int) $media->id(), $bundle, $file);
      }
      catch (\Throwable $e) {
        $warnings[] = "Linked document '{$url}' was not created: " . $e->getMessage();
        $this->logger->warning('icms_mcp: linked document skipped: @msg', ['@msg' => $e->getMessage()]);
      }
    }
    return $warnings;
  }

  /**
   * Resolve a taxonomy term reference by id or name, creating it if needed.
   *
   * Accepts an existing term id (int / numeric string / `{target_id}`) or a
   * term name (plain string or `{name|title}`). A name is matched within the
   * field's allowed vocabularies; an unmatched name is created in the first
   * allowed vocabulary, mirroring how remote media is created on import so a
   * migrated node keeps its topics even when the term is new.
   */
  protected function resolveTaxonomyReference(mixed $value, FieldDefinitionInterface $definition): ?int {
    if (is_int($value) || (is_string($value) && ctype_digit($value))) {
      return (int) $value;
    }

    $name = '';
    if (is_array($value)) {
      if (!empty($value['target_id'])) {
        return (int) $value['target_id'];
      }
      $name = trim((string) ($value['name'] ?? $value['title'] ?? ''));
    }
    elseif (is_string($value)) {
      $name = trim($value);
    }
    if ($name === '') {
      return NULL;
    }

    $settings = $definition->getSetting('handler_settings') ?? [];
    $vocabularies = array_keys($settings['target_bundles'] ?? []);
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');

    $query = $storage->getQuery()->accessCheck(FALSE)->condition('name', $name)->range(0, 1);
    if ($vocabularies) {
      $query->condition('vid', $vocabularies, 'IN');
    }
    $ids = $query->execute();
    if ($ids) {
      return (int) reset($ids);
    }

    if (!$vocabularies) {
      throw new \RuntimeException("Cannot create taxonomy term '{$name}': the field defines no target vocabulary.");
    }
    $term = $storage->create(['vid' => reset($vocabularies), 'name' => $name]);
    $term->save();
    return (int) $term->id();
  }

  /**
   * Return a human-readable media name, ignoring present-but-empty values.
   */
  protected function mediaName(array $value, string $url, ?\Drupal\file\FileInterface $file = NULL): string {
    $url_filename = basename((string) parse_url($url, PHP_URL_PATH));
    // Some source URLs are encoded twice (for example `%2520`). Decode a
    // bounded number of times without turning this into an open-ended loop.
    for ($i = 0; $i < 2; $i++) {
      $decoded = rawurldecode($url_filename);
      if ($decoded === $url_filename) {
        break;
      }
      $url_filename = $decoded;
    }
    $name = $this->firstNonEmptyString([
      $value['alt'] ?? NULL,
      $value['title'] ?? NULL,
      $value['filename'] ?? NULL,
      $file?->getFilename(),
      $url_filename,
      'Imported media',
    ]);
    // Drupal media names are strings with a hard 255-character limit. Keep
    // the complete alt text on the image field, but bound the administrative
    // media entity label independently.
    return $this->truncateString($name, 255);
  }

  /**
   * Return the first non-empty scalar string from a list of candidates.
   */
  protected function firstNonEmptyString(array $values): string {
    foreach ($values as $value) {
      if (is_scalar($value) && trim((string) $value) !== '') {
        return trim((string) $value);
      }
    }
    return '';
  }

  /** Truncate a Unicode string to a hard storage limit. */
  protected function truncateString(string $value, int $max_length): string {
    if ($max_length <= 0 || mb_strlen($value) <= $max_length) {
      return $value;
    }
    return $max_length === 1 ? '…' : mb_substr($value, 0, $max_length - 1) . '…';
  }

  /** Normalize values according to live field storage constraints. */
  protected function normalizeFieldValue(FieldDefinitionInterface $definition, mixed $value): mixed {
    $field_type = $definition->getType();
    $max_length = (int) ($definition->getSetting('max_length') ?? 0);
    if ($max_length > 0 && in_array($field_type, ['string', 'string_long'], TRUE)) {
      if (is_string($value)) {
        return $this->truncateString($value, $max_length);
      }
      if (is_array($value)) {
        foreach ($value as &$item) {
          if (is_string($item)) {
            $item = $this->truncateString($item, $max_length);
          }
          elseif (is_array($item) && isset($item['value']) && is_string($item['value'])) {
            $item['value'] = $this->truncateString($item['value'], $max_length);
          }
        }
        unset($item);
      }
    }
    if ($field_type === 'link') {
      // Only a URI Url::fromUri() accepts is stored: a bare path (`/a`,
      // `#top`) gets `internal:`, anything that cannot be made valid is left
      // out and said, since one bad uri breaks entity usage tracking and the
      // GraphQL link resolvers on every load of the entity.
      if (is_string($value)) {
        return $this->linkFieldUri($definition, $value) ?? [];
      }
      if (is_array($value)) {
        $items = array_is_list($value) ? $value : [$value];
        $kept = [];
        foreach ($items as $item) {
          if (is_array($item)) {
            if (isset($item['title']) && is_string($item['title'])) {
              $item['title'] = $this->truncateString($item['title'], 255);
            }
            if (isset($item['uri']) && is_string($item['uri'])) {
              $item['uri'] = $this->linkFieldUri($definition, $item['uri']);
              if ($item['uri'] === NULL) {
                continue;
              }
            }
          }
          elseif (is_string($item)) {
            $item = $this->linkFieldUri($definition, $item);
            if ($item === NULL) {
              continue;
            }
          }
          $kept[] = $item;
        }
        return array_is_list($value) ? $kept : ($kept[0] ?? []);
      }
    }
    return $value;
  }

  /**
   * The warnings of the current node import, in report order.
   */
  protected function importWarnings(): array {
    return array_merge(
      $this->optionWarnings,
      $this->mediaWarnings,
      $this->aliasWarnings,
      $this->linkWarnings,
      $this->redirectWarnings,
    );
  }

  /**
   * A uri as a link field stores it, or NULL (with a warning) when invalid.
   */
  protected function linkFieldUri(FieldDefinitionInterface $definition, string $uri): ?string {
    $normalized = LinkRewriter::linkFieldUri($uri);
    if ($normalized === NULL) {
      $this->linkWarnings[] = sprintf(
        "Field '%s' on %s:%s: link '%s' left out — %s",
        $definition->getName(),
        $definition->getTargetEntityTypeId(),
        (string) $definition->getTargetBundle(),
        $uri,
        LinkRewriter::invalidUriReason($uri),
      );
    }
    return $normalized;
  }

  /**
   * Validate a media entity before saving so a missing source is never silent.
   */
  protected function validateAndSaveMedia(\Drupal\media\MediaInterface $media): void {
    $violations = $media->validate();
    if ($violations->count() > 0) {
      $messages = [];
      foreach ($violations as $violation) {
        $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
      }
      throw new \RuntimeException('Media validation failed: ' . implode('; ', $messages));
    }
    $media->save();
  }

  /**
   * Download a URL once into public storage and return a managed file entity.
   */
  protected function downloadRemoteFile(string $url): \Drupal\file\FileInterface {
    // Reuse by source URL first: the file may sit under a mirrored path or,
    // for a URL with no usable path (a media route), under a hashed name only
    // known once it was fetched. Either way the second import finds it here.
    $registry = $this->state->get(self::FILE_REGISTRY_STATE_KEY, []);
    $registry_key = hash('sha256', $url);
    $file_storage = $this->entityTypeManager->getStorage('file');
    if (isset($registry[$registry_key])) {
      /** @var \Drupal\file\FileInterface|null $known */
      $known = $file_storage->load((int) $registry[$registry_key]);
      if ($known !== NULL && file_exists($known->getFileUri()) && filesize($known->getFileUri()) > 0) {
        if (!$known->isPermanent()) {
          $known->setPermanent();
          $known->save();
        }
        return $known;
      }
    }

    $path = (string) parse_url($url, PHP_URL_PATH);
    $extension = $this->mediaExtensionFromPath($path);
    // The source's own place under its files directory, so a document keeps
    // its URL shape (`/sites/default/files/2023-07/Report.pdf`) and the
    // media library shows real names instead of hashes.
    $uri = LinkRewriter::mirroredFileUri($url);
    if ($uri === NULL) {
      $suffix = preg_match('/^[a-z0-9]{1,8}$/', $extension) ? '.' . $extension : '';
      $uri = 'public://icms_mcp/' . hash('sha256', $url) . $suffix;
    }

    $existing = $file_storage->loadByProperties(['uri' => $uri]);
    $file = $existing ? reset($existing) : NULL;
    if ($file !== NULL && file_exists($uri) && filesize($uri) > 0) {
      /** @var \Drupal\file\FileInterface $file */
      // When previously imported media was deleted, its orphaned file entity
      // is demoted to temporary and "cannot be referenced" by new media.
      // Reuse must re-promote it or the import fails on a stale entity.
      if (!$file->isPermanent()) {
        $file->setPermanent();
        $file->save();
      }
      $this->rememberFile($registry_key, $file);
      return $file;
    }

    $response = $this->httpClient->request('GET', $url, [
      'timeout' => 30,
      'connect_timeout' => 10,
      'allow_redirects' => ['max' => 5],
      'headers' => ['User-Agent' => 'ICMS content migrator/1.0'],
    ]);
    $data = (string) $response->getBody();
    if ($data === '') {
      throw new \RuntimeException("Remote media '{$url}' returned an empty body.");
    }
    // A media route or an extension-less URL: name the file from what the
    // server said it sent (Content-Disposition, else Content-Type).
    if ($extension === '' && !str_contains(basename($uri), '.')) {
      $served = $this->servedFilename($response);
      if ($served !== '') {
        $uri = 'public://icms_mcp/' . hash('sha256', $url) . '.' . $served;
      }
    }
    $directory = $this->fileSystem->dirname($uri);
    $this->fileSystem->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    );
    $saved_uri = $this->fileSystem->saveData($data, $uri, FileExists::Replace);
    if ($saved_uri === FALSE) {
      throw new \RuntimeException("Could not write remote media to '{$uri}'.");
    }

    // Reuse an existing managed file entity whose physical file was missing.
    if ($file === NULL) {
      $existing = $file_storage->loadByProperties(['uri' => $saved_uri]);
      $file = $existing ? reset($existing) : NULL;
    }
    if ($file !== NULL) {
      if (!$file->isPermanent()) {
        $file->setPermanent();
        $file->save();
      }
      $this->rememberFile($registry_key, $file);
      return $file;
    }

    /** @var \Drupal\file\FileInterface $file */
    $file = $file_storage->create([
      'filename' => basename($saved_uri) !== '' ? basename($saved_uri) : $this->mediaName([], $url),
      'uri' => $saved_uri,
      'status' => 1,
    ]);
    $file->save();
    $this->rememberFile($registry_key, $file);
    return $file;
  }

  /**
   * State key of the `{sha256(source url): fid}` registry of fetched files.
   */
  protected const FILE_REGISTRY_STATE_KEY = 'icms_mcp.files_by_source_url';

  /**
   * Remember which managed file a source URL was fetched into.
   */
  protected function rememberFile(string $registry_key, \Drupal\file\FileInterface $file): void {
    $registry = $this->state->get(self::FILE_REGISTRY_STATE_KEY, []);
    if (($registry[$registry_key] ?? NULL) !== (int) $file->id()) {
      $registry[$registry_key] = (int) $file->id();
      $this->state->set(self::FILE_REGISTRY_STATE_KEY, $registry);
    }
  }

  /**
   * The extension the server declared for a response body, or "".
   */
  protected function servedFilename(\Psr\Http\Message\ResponseInterface $response): string {
    $disposition = $response->getHeaderLine('Content-Disposition');
    if ($disposition !== '' && preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', $disposition, $m)) {
      $extension = strtolower((string) pathinfo(rawurldecode(trim($m[1])), PATHINFO_EXTENSION));
      if (preg_match('/^[a-z0-9]{1,8}$/', $extension)) {
        return $extension;
      }
    }
    $type = strtolower(trim((string) explode(';', $response->getHeaderLine('Content-Type'))[0]));
    $by_type = [
      'application/pdf' => 'pdf',
      'image/jpeg' => 'jpg',
      'image/png' => 'png',
      'image/gif' => 'gif',
      'image/webp' => 'webp',
      'image/svg+xml' => 'svg',
      'application/msword' => 'doc',
      'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
      'application/vnd.ms-excel' => 'xls',
      'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
      'application/vnd.ms-powerpoint' => 'ppt',
      'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
      'application/zip' => 'zip',
      'text/csv' => 'csv',
      'audio/mpeg' => 'mp3',
      'video/mp4' => 'mp4',
    ];
    return $by_type[$type] ?? '';
  }

  /**
   * Media bundles by the asset family they can legitimately hold.
   *
   * The names vary per install, so each family lists candidates in
   * preference order and only an allowed one is used.
   */
  protected const MEDIA_BUNDLES_BY_FAMILY = [
    'video' => ['video', 'file', 'document'],
    'audio' => ['audio', 'file', 'document'],
    'document' => ['document', 'file'],
  ];

  /**
   * Extensions that are definitely not images, by asset family.
   */
  protected const NON_IMAGE_EXTENSIONS = [
    'video' => ['mp4', 'webm', 'mov', 'm4v', 'ogv', 'avi', 'mpg', 'mpeg'],
    'audio' => ['mp3', 'wav', 'ogg', 'oga', 'm4a', 'flac', 'aac', 'wma'],
    'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip', 'csv', 'txt', 'rtf', 'odt'],
  ];

  /**
   * Keep the source page's own path as the node's URL alias.
   *
   * Without this the target generates an alias from the title, so every URL
   * on a migrated site changes and any path hierarchy flattens. Pathauto,
   * when installed, would regenerate the alias on save and discard what we
   * set, so the item is stamped to skip it.
   *
   * A blank alias leaves the target's own behaviour untouched — that is what
   * a source front page (no path of its own) must do. So does a system path
   * (`/node/985`): a source page without an alias is served under its own
   * node id, and as an alias here it would capture this site's node 985.
   */
  protected function applyPathAlias(\Drupal\Core\Entity\FieldableEntityInterface $entity, string $alias): void {
    $alias = trim($alias);
    if ($alias === '' || !$entity->hasField('path')) {
      return;
    }
    $alias = '/' . ltrim($alias, '/');
    if ($alias === '/') {
      return;
    }
    if (self::isSystemPath($alias)) {
      $this->aliasWarnings[] = sprintf("path_alias: '%s' (%s) not kept: it is a system path; the target generates the alias.", $alias, $entity->language()->getId());
      // A re-import hands the alias back to pathauto, which replaces one an
      // earlier import kept.
      $properties = $entity->getFieldDefinition('path')
        ->getFieldStorageDefinition()
        ->getPropertyNames();
      if (in_array('pathauto', $properties, TRUE)) {
        $entity->get('path')->pathauto = 1;
      }
      return;
    }
    $value = ['alias' => $alias];
    $properties = $entity->getFieldDefinition('path')
      ->getFieldStorageDefinition()
      ->getPropertyNames();
    if (in_array('pathauto', $properties, TRUE)) {
      $value['pathauto'] = 0;
    }
    $entity->set('path', $value);
  }

  /**
   * Whether a path is an entity's system path (`/node/985`).
   *
   * Such a path names an entity of this site, so it is never taken as an
   * alias or a redirect source.
   */
  public static function isSystemPath(string $path): bool {
    return (bool) preg_match('#^/(?:node|media|user|taxonomy/term)/\d+(?:/|$)#', $path);
  }

  /**
   * Pick an allowed media bundle from the source URL.
   *
   * Falling back to `image` for an unrecognised asset is what turned one mp3
   * into a failed page: the file reaches an image field, validation rejects
   * the extension, and the import aborts. An asset whose family has no
   * allowed bundle returns NULL so the caller can skip it with a reason.
   */
  protected function chooseMediaBundle(string $url, array $allowed): ?string {
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if (in_array('remote_video', $allowed, TRUE) && preg_match('/(?:youtube\.com|youtu\.be|vimeo\.com)$/', $host)) {
      return 'remote_video';
    }
    $extension = $this->mediaExtensionFromPath((string) parse_url($url, PHP_URL_PATH));
    if ($extension === 'svg') {
      return self::svgMediaBundle($allowed, $this->mediaBundleExtensions('image'));
    }
    foreach (self::NON_IMAGE_EXTENSIONS as $family => $extensions) {
      if (!in_array($extension, $extensions, TRUE)) {
        continue;
      }
      foreach (self::MEDIA_BUNDLES_BY_FAMILY[$family] as $candidate) {
        if (in_array($candidate, $allowed, TRUE)) {
          return $candidate;
        }
      }
      return NULL;
    }
    if (in_array('image', $allowed, TRUE)) {
      return 'image';
    }
    return $allowed[0] ?? NULL;
  }

  /**
   * The media bundle an SVG goes to, or NULL when no allowed bundle takes it.
   *
   * `icon` first: that is what it is for. Otherwise `image`, but only on a
   * site whose image bundle accepts the extension (a project that added
   * `svg` to it): elsewhere the file would fail the field's validation and
   * take the page down with it.
   *
   * @param string[] $allowed
   *   Bundles the field allows.
   * @param string[] $imageExtensions
   *   Extensions the `image` bundle's source field accepts.
   */
  public static function svgMediaBundle(array $allowed, array $imageExtensions): ?string {
    if (in_array('icon', $allowed, TRUE)) {
      return 'icon';
    }
    if (in_array('image', $allowed, TRUE) && in_array('svg', $imageExtensions, TRUE)) {
      return 'image';
    }
    return NULL;
  }

  /**
   * File extensions a media bundle's source field accepts, lower-cased.
   *
   * @return string[]
   */
  protected function mediaBundleExtensions(string $bundle): array {
    /** @var \Drupal\media\MediaTypeInterface|null $media_type */
    $media_type = $this->entityTypeManager->getStorage('media_type')->load($bundle);
    $definition = $media_type?->getSource()->getSourceFieldDefinition($media_type);
    $extensions = (string) ($definition?->getSetting('file_extensions') ?? '');
    return array_values(array_filter(preg_split('/[\s,]+/', strtolower($extensions)) ?: []));
  }

  /**
   * Detect an asset extension even when a CDN appends transform path segments.
   *
   * Example: Storyblok uses `photo.jpg/m/100x69/filters:format(webp)`;
   * pathinfo() sees no extension because the final segment is the filter.
   */
  protected function mediaExtensionFromPath(string $path): string {
    if (preg_match('/filters:format\((png|gif|jpe?g|webp)\)/i', $path, $format_match)) {
      return strtolower($format_match[1]);
    }
    if (preg_match_all('/\.(svg|png|gif|jpe?g|webp|mp4|webm|mov|m4v)(?:\/|$)/i', $path, $matches) && !empty($matches[1])) {
      return strtolower((string) end($matches[1]));
    }
    $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    return preg_match('/^[a-z0-9]{1,8}$/', $extension) ? $extension : '';
  }

  /**
   * Validate nested paragraph and media descriptors against live definitions.
   */
  protected function validateStructuredField(
    FieldDefinitionInterface $definition,
    mixed $value,
    string $path,
    array $paragraph_bundles,
    array &$issues,
  ): void {
    $field_type = $definition->getType();
    $target_type = (string) ($definition->getSetting('target_type') ?? '');
    if ($field_type === 'entity_reference_revisions' && $target_type === 'paragraph') {
      $settings = $definition->getSetting('handler_settings') ?? [];
      $allowed = array_keys($settings['target_bundles'] ?? []);
      foreach ($this->normalizeList($value) as $index => $child) {
        if (!is_array($child)) {
          $issues[] = ['path' => "{$path}/{$index}", 'code' => 'invalid_child', 'message' => 'Paragraph child must be an object.'];
          continue;
        }
        $bundle = $this->stripJsonApiPrefix((string) ($child['type'] ?? ''));
        if ($bundle === '' || !isset($paragraph_bundles[$bundle]) || ($allowed && !in_array($bundle, $allowed, TRUE))) {
          $issues[] = ['path' => "{$path}/{$index}/type", 'code' => 'invalid_child_bundle', 'message' => "Paragraph child bundle '{$bundle}' is not allowed."];
          continue;
        }
        $child_defs = $this->fieldManager->getFieldDefinitions('paragraph', $bundle);
        foreach (($child['fields'] ?? $child['attributes'] ?? []) as $child_name => $child_value) {
          if (!isset($child_defs[$child_name])) {
            $issues[] = ['path' => "{$path}/{$index}/fields/{$child_name}", 'code' => 'unknown_field', 'message' => "Field '{$child_name}' does not exist on paragraph:{$bundle}."];
            continue;
          }
          $this->validateStructuredField($child_defs[$child_name], $child_value, "{$path}/{$index}/fields/{$child_name}", $paragraph_bundles, $issues);
        }
      }
    }
    elseif (in_array($field_type, ['timestamp', 'created', 'changed'], TRUE)) {
      // Node stamps and scheduler dates: the pivot sends unix seconds. Saying
      // so here beats a save-time exception the run reports as a crash.
      foreach ($this->normalizeList($value) as $index => $stamp) {
        $raw = is_array($stamp) ? ($stamp['value'] ?? NULL) : $stamp;
        if (!(is_int($raw) || (is_string($raw) && ctype_digit($raw)))) {
          $issues[] = ['path' => "{$path}/{$index}", 'code' => 'invalid_timestamp', 'message' => "Field '{$definition->getName()}' takes a unix timestamp (integer seconds)."];
        }
      }
    }
    elseif ($field_type === 'boolean') {
      foreach ($this->normalizeList($value) as $index => $flag) {
        $raw = is_array($flag) ? ($flag['value'] ?? NULL) : $flag;
        if (!(is_bool($raw) || in_array($raw, [0, 1, '0', '1'], TRUE))) {
          $issues[] = ['path' => "{$path}/{$index}", 'code' => 'invalid_boolean', 'message' => "Field '{$definition->getName()}' takes a boolean."];
        }
      }
    }
    elseif ($field_type === 'entity_reference' && $target_type === 'media') {
      foreach ($this->normalizeList($value) as $index => $media) {
        $valid = is_int($media)
          || (is_string($media) && ctype_digit($media))
          || (is_array($media) && (!empty($media['target_id']) || !empty($media['preferred_url']) || !empty($media['src']) || !empty($media['url'])));
        if (!$valid) {
          $issues[] = ['path' => "{$path}/{$index}", 'code' => 'invalid_media', 'message' => 'Media must contain target_id or a source URL.'];
        }
      }
    }
  }

  /**
   * Normalize one descriptor or a descriptor list into a list.
   */
  protected function normalizeList(mixed $value): array {
    if (!is_array($value)) {
      return $value === NULL ? [] : [$value];
    }
    if ($value === [] || array_is_list($value)) {
      return $value;
    }
    return [$value];
  }

  /**
   * Apply pivot node.attributes to a Node entity.
   *
   * Body is unwrapped to its canonical structured shape. Node-level
   * paragraph fields (native bundles' own child elements) are materialized
   * recursively when a paragraph storage is provided — the default-language
   * import path — and left untouched otherwise: the translation path applies
   * scalar fields only, because node-level children are shared across
   * languages exactly like the layouts field. Every other field resolves
   * through setEntityField (media, taxonomy, tablefield, field-limit
   * normalization); unknown fields are ignored (validation flagged them).
   */
  protected function applyNodeAttributes(
    \Drupal\node\NodeInterface $node,
    array $attrs,
    int &$media_count,
    $paragraph_storage = NULL,
    array &$old_ref_ids = [],
    int &$child_paragraph_count = 0,
  ): void {
    if (isset($attrs['title'])) {
      $node->setTitle($this->truncateString((string) $attrs['title'], 255));
    }
    if (isset($attrs['langcode']) && $node->hasField('langcode')) {
      $node->set('langcode', $attrs['langcode']);
    }
    if (array_key_exists('status', $attrs)) {
      $node->setPublished((bool) $attrs['status']);
    }
    // Content moderation derives BOTH the published flag and whether the
    // saved revision becomes the live (default) revision from
    // moderation_state. Without setting it, imports of moderated bundles
    // save as 'draft': updates become forward revisions that never go live,
    // and the old-paragraph cleanup then deletes paragraphs the still-live
    // revision references (live incident: every updated page lost its
    // paragraphs). Publish state is resolved from the entity's workflow, not
    // hardcoded, so custom workflows keep working.
    if ($node->hasField('moderation_state') && \Drupal::hasService('content_moderation.moderation_information')) {
      /** @var \Drupal\content_moderation\ModerationInformationInterface $moderation_information */
      $moderation_information = \Drupal::service('content_moderation.moderation_information');
      $workflow = $moderation_information->getWorkflowForEntity($node);
      if ($workflow !== NULL) {
        $published = array_key_exists('status', $attrs) ? (bool) $attrs['status'] : $node->isPublished();
        foreach ($workflow->getTypePlugin()->getStates() as $state) {
          if ($state->isDefaultRevisionState() && $state->isPublishedState() === $published) {
            $node->set('moderation_state', $state->id());
            break;
          }
        }
      }
    }
    if (isset($attrs['body']) && $node->hasField('body')) {
      $body = $attrs['body'];
      if (is_string($body)) {
        $node->set('body', ['value' => $body, 'format' => 'basic_html']);
      }
      elseif (is_array($body)) {
        $node->set('body', $body + ['format' => 'basic_html']);
      }
    }
    if (isset($attrs['owner']) && is_array($attrs['owner'])) {
      $uid = $this->resolveOwnerUid($attrs['owner']);
      if ($uid !== NULL) {
        $node->setOwnerId($uid);
      }
    }
    foreach ($attrs as $name => $value) {
      if (in_array($name, ['title', 'body', 'langcode', 'status', 'owner'], TRUE)) {
        continue;
      }
      if ($node->hasField($name)) {
        $definition = $node->getFieldDefinition($name);
        if ($definition->getType() === 'entity_reference_revisions' && (string) ($definition->getSetting('target_type') ?? '') === 'paragraph') {
          if ($paragraph_storage === NULL) {
            // Translation path: node-level children are shared across
            // languages — leave them to the default-language import.
            continue;
          }
          foreach ($node->get($name) as $existing_item) {
            $target_id = (int) ($existing_item->target_id ?? 0);
            if ($target_id > 0) {
              $old_ref_ids[$target_id] = $target_id;
            }
          }
          $references = [];
          foreach ($this->normalizeList($value) as $child_spec) {
            if (!is_array($child_spec)) {
              throw new \InvalidArgumentException("Child value for node field '{$name}' must be an object.");
            }
            $child = $this->createParagraphFromSpec(
              $child_spec,
              $paragraph_storage,
              $child_paragraph_count,
              $media_count,
              0,
              (string) ($attrs['langcode'] ?? $node->language()->getId()),
            );
            $references[] = [
              'target_id' => $child->id(),
              'target_revision_id' => $child->getRevisionId(),
            ];
            $child_paragraph_count++;
          }
          $node->set($name, $references);
          continue;
        }
        $this->setEntityField($node, $name, $value, $media_count);
      }
    }
  }

  /**
   * Stable sort paragraphs by their 'sequence' key (missing → 0).
   */
  /**
   * Bottom spacing for a paragraph whose lower edge is left open.
   *
   * `spacingBottom: none` reads fine when the next paragraph brings its own
   * top spacing. It does not when nothing follows (the last paragraph of the
   * page) or when the paragraph has a background colour the next one does
   * not share: the text then touches the edge of its coloured band. Those
   * paragraphs get the option's default, or `small`, when the bundle accepts
   * it. Every other value, and a band continued by the same colour, is left
   * as it is.
   *
   * @param array $paragraphs
   *   Paragraph specs in page order (`type`, `options`).
   * @param callable $definitions
   *   `fn (string $bundle): ?array` — the bundle's option definitions.
   *
   * @return array
   *   The specs, with `options.spacingBottom` closed where needed and the
   *   change listed in `spacingAdjusted`.
   */
  public static function closeOpenSpacingEdges(array $paragraphs, callable $definitions): array {
    $paragraphs = array_values($paragraphs);
    $color = static function (array $spec): string {
      $value = mb_strtolower(trim((string) (($spec['options'] ?? [])['colorScheme'] ?? '')));
      return $value === '' ? 'none' : $value;
    };
    foreach ($paragraphs as $index => $spec) {
      $options = is_array($spec['options'] ?? NULL) ? $spec['options'] : [];
      if (mb_strtolower((string) ($options['spacingBottom'] ?? '')) !== 'none') {
        continue;
      }
      $next = $paragraphs[$index + 1] ?? NULL;
      $own = $color($spec);
      $open = $next === NULL || ($own !== 'none' && $color($next) !== $own);
      if (!$open) {
        continue;
      }
      $definition = ($definitions(self::bareBundle((string) ($spec['type'] ?? ''))) ?? [])['spacingBottom'] ?? NULL;
      $accepted = array_map(static fn ($value): string => mb_strtolower((string) $value), $definition['values'] ?? []);
      $default = mb_strtolower((string) ($definition['default'] ?? ''));
      $value = $default !== '' && $default !== 'none' && in_array($default, $accepted, TRUE)
        ? $default
        : (in_array('small', $accepted, TRUE) ? 'small' : '');
      if ($value === '') {
        continue;
      }
      $paragraphs[$index]['options'] = ['spacingBottom' => $value] + $options;
      $paragraphs[$index]['spacingAdjusted'] = [
        'spacingBottom' => ['from' => 'none', 'to' => $value, 'reason' => $next === NULL ? 'last' : 'colour-band-ends'],
      ];
    }
    return $paragraphs;
  }

  /**
   * A paragraph bundle without a JSON:API prefix (`paragraph--x` → `x`).
   */
  private static function bareBundle(string $type): string {
    return str_contains($type, '--') ? substr($type, strpos($type, '--') + 2) : $type;
  }

  protected function sortParagraphsBySequence(array $paragraphs): array {
    $indexed = [];
    foreach ($paragraphs as $i => $p) {
      $indexed[] = [(int) ($p['sequence'] ?? $i), $i, $p];
    }
    usort($indexed, fn($a, $b) => $a[0] === $b[0] ? $a[1] <=> $b[1] : $a[0] <=> $b[0]);
    return array_map(fn($t) => $t[2], $indexed);
  }

  // ---- Tool: rewrite_node_links --------------------------------------------

  /**
   * Rewrite links inside an imported node and its layout paragraphs.
   *
   * Every translation of the node and of each paragraph (recursively) is
   * visited — on a detached node also each translation's own tree;
   * `href="<from>"` in text fields and link-field uris matching `<from>`
   * (see LinkRewriter::rewriteUri) become `<to>`. Entities are only
   * saved when something changed, inside one transaction; a replacement that
   * matched nothing is listed as unmatched.
   */
  protected function doRewriteNodeLinks(int $nid, array $replacements): array {
    $rules = [];
    foreach ($replacements as $replacement) {
      if (!is_array($replacement)) {
        continue;
      }
      $from = (string) ($replacement['from'] ?? '');
      $to = (string) ($replacement['to'] ?? '');
      if ($from !== '' && $to !== '' && $from !== $to) {
        $rules[$from] = $to;
      }
    }
    if ($nid <= 0) {
      return ['status' => 'error', 'error' => 'A node id is required.'];
    }
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node_storage->resetCache([$nid]);
    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $node_storage->load($nid);
    if ($node === NULL) {
      return ['status' => 'error', 'nid' => $nid, 'error' => "Node {$nid} does not exist."];
    }
    if (!$rules) {
      return ['status' => 'ok', 'nid' => $nid, 'replaced' => 0, 'paragraphs_touched' => 0, 'unmatched' => []];
    }

    $matched = array_fill_keys(array_keys($rules), 0);
    $replaced = 0;
    $normalized = 0;
    $paragraphs_touched = 0;
    $this->linkWarnings = [];
    $transaction = $this->database->startTransaction('icms_mcp_rewrite_links');
    try {
      $this->rewriteEntityLinks($node, $rules, $matched, $replaced, $normalized);
      $layouts_field = $this->layoutsFieldName();
      $seen = [];
      foreach ($this->paragraphRoots($node, $layouts_field) as $root) {
        foreach ($this->paragraphsUnder($root, $layouts_field, 0) as $paragraph) {
          $id = (int) $paragraph->id();
          if (isset($seen[$id])) {
            continue;
          }
          $seen[$id] = TRUE;
          $before = $replaced + $normalized;
          $this->rewriteEntityLinks($paragraph, $rules, $matched, $replaced, $normalized);
          if ($replaced + $normalized > $before) {
            $paragraphs_touched++;
          }
        }
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->logger->error('icms_mcp:rewrite_node_links rolled back: @msg', ['@msg' => $e->getMessage()]);
      return ['status' => 'error', 'nid' => $nid, 'error' => $e->getMessage()];
    }
    $result = [
      'status' => 'ok',
      'nid' => $nid,
      'replaced' => $replaced,
      'normalized' => $normalized,
      'paragraphs_touched' => $paragraphs_touched,
      'unmatched' => array_values(array_keys(array_filter($matched, fn(int $count): bool => $count === 0))),
    ];
    if ($this->linkWarnings) {
      $result['warnings'] = $this->linkWarnings;
      $this->linkWarnings = [];
    }
    return $result;
  }

  /**
   * The node translations whose paragraph trees a post-import pass walks.
   *
   * The default language only, unless the node is detached content: then
   * every translation owns its own tree (separate paragraph entities, not
   * translations of the default language's), so each is a root of its own.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The default translation first.
   */
  protected function paragraphRoots(NodeInterface $node, string $layouts_field): array {
    $roots = [$node->getUntranslated()];
    if (self::isDetachedNode($node, $layouts_field)) {
      foreach (array_keys($node->getTranslationLanguages(FALSE)) as $langcode) {
        $roots[] = $node->getTranslation($langcode);
      }
    }
    return $roots;
  }

  /**
   * Every paragraph under an entity's paragraph reference fields, recursively.
   *
   * @return \Drupal\paragraphs\ParagraphInterface[]
   */
  protected function paragraphsUnder(\Drupal\Core\Entity\FieldableEntityInterface $entity, string $preferred_field, int $depth): array {
    if ($depth > 8) {
      return [];
    }
    $out = [];
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'entity_reference_revisions' || (string) ($definition->getSetting('target_type') ?? '') !== 'paragraph') {
        continue;
      }
      foreach ($entity->get($name) as $item) {
        $child = $item->entity ?? NULL;
        if ($child instanceof \Drupal\paragraphs\ParagraphInterface) {
          $out[] = $child;
          foreach ($this->paragraphsUnder($child, $preferred_field, $depth + 1) as $grandchild) {
            $out[] = $grandchild;
          }
        }
      }
    }
    return $out;
  }

  /**
   * Apply the replacement rules to every translation of one entity.
   *
   * Link-field uris are stored only in a form Url::fromUri() accepts: a
   * replacement to a root-relative file URL gets `internal:`, one that cannot
   * be made valid is not applied (a warning says so), and a bare uri an
   * earlier import left behind is healed on the way (`$normalized`).
   */
  protected function rewriteEntityLinks(
    \Drupal\Core\Entity\ContentEntityInterface $entity,
    array $rules,
    array &$matched,
    int &$replaced,
    int &$normalized,
  ): void {
    foreach ($entity->getTranslationLanguages() as $langcode => $language) {
      $translation = $entity->getTranslation($langcode);
      $changed = FALSE;
      foreach ($translation->getFieldDefinitions() as $name => $definition) {
        $type = $definition->getType();
        if (in_array($type, ['text', 'text_long', 'text_with_summary', 'string_long', 'string'], TRUE)) {
          $items = $translation->get($name)->getValue();
          $touched = FALSE;
          foreach ($items as $index => $item) {
            foreach (['value', 'summary'] as $property) {
              if (!isset($item[$property]) || !is_string($item[$property]) || !str_contains($item[$property], 'href')) {
                continue;
              }
              foreach ($rules as $from => $to) {
                [$item[$property], $count] = LinkRewriter::rewriteText($item[$property], (string) $from, $to);
                if ($count > 0) {
                  $matched[$from] += $count;
                  $replaced += $count;
                  $touched = TRUE;
                }
              }
            }
            $items[$index] = $item;
          }
          if ($touched) {
            $translation->set($name, $items);
            $changed = TRUE;
          }
        }
        elseif ($type === 'link') {
          $items = $translation->get($name)->getValue();
          $touched = FALSE;
          foreach ($items as $index => $item) {
            $uri = (string) ($item['uri'] ?? '');
            $stored = LinkRewriter::linkFieldUri($uri);
            if ($stored !== NULL && $stored !== $uri) {
              $uri = $items[$index]['uri'] = $stored;
              $normalized++;
              $touched = TRUE;
            }
            foreach ($rules as $from => $to) {
              $rewritten = LinkRewriter::rewriteUri($uri, (string) $from, $to);
              if ($rewritten === NULL) {
                continue;
              }
              $matched[$from]++;
              $valid = LinkRewriter::linkFieldUri($rewritten);
              if ($valid === NULL) {
                // Matched, but not storable: the link keeps its old target.
                $this->linkWarnings[] = sprintf(
                  "Field '%s' on %s %s (%s): '%s' → '%s' not applied — '%s' is %s",
                  $name,
                  $translation->getEntityTypeId(),
                  $translation->id(),
                  $langcode,
                  $from,
                  $to,
                  $rewritten,
                  LinkRewriter::invalidUriReason($rewritten),
                );
                continue;
              }
              $uri = $items[$index]['uri'] = $valid;
              $replaced++;
              $touched = TRUE;
            }
            if ($uri !== '' && LinkRewriter::linkFieldUri($uri) === NULL) {
              $this->linkWarnings[] = sprintf(
                "Field '%s' on %s %s (%s): stored link '%s' is %s — fix it by hand",
                $name,
                $translation->getEntityTypeId(),
                $translation->id(),
                $langcode,
                $uri,
                LinkRewriter::invalidUriReason($uri),
              );
            }
          }
          if ($touched) {
            $translation->set($name, $items);
            $changed = TRUE;
          }
        }
      }
      if ($changed) {
        // A link rewrite is part of the import, not an edit: a syncing save
        // keeps the `changed` time the import wrote (core's ChangedItem
        // otherwise stamps the request time on any translation change).
        $translation->setSyncing(TRUE);
        $translation->save();
      }
    }
  }

  /**
   * Direct child paragraph counts per paragraph-reference field.
   *
   * @return array<string, int>
   */
  protected function paragraphChildCounts(\Drupal\Core\Entity\FieldableEntityInterface $entity): array {
    $counts = [];
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'entity_reference_revisions' || (string) ($definition->getSetting('target_type') ?? '') !== 'paragraph') {
        continue;
      }
      $count = 0;
      foreach ($entity->get($name) as $item) {
        if ((int) ($item->target_id ?? 0) > 0) {
          $count++;
        }
      }
      if ($count > 0) {
        $counts[$name] = $count;
      }
    }
    return $counts;
  }

  // ---- Tool: update_node_references ----------------------------------------

  /**
   * Path-addressed write of reference and link fields on an imported node.
   *
   * The migrator resolves references against the nodes it has imported so
   * far; a page imported before the pages it references (a section overview
   * before its children) keeps source paths. Re-importing would recreate
   * the paragraphs (and break already-rewritten anchors), so the final pass
   * writes exactly the fields that changed, where they are:
   *
   *   {langcode?, path: [{field?, index}], expect_bundle?, field, value}
   *
   * `path` walks from the node into paragraphs (a step without `field` uses
   * the layouts field); an empty path addresses the node itself. On a node
   * flagged as detached content, a path with a `langcode` walks that
   * translation's own list. Only
   * `entity_reference` and `link` fields are written, only when the value
   * differs, in one transaction. Idempotent.
   */
  protected function doUpdateNodeReferences(int $nid, array $updates): array {
    if ($nid <= 0) {
      return ['status' => 'error', 'error' => 'A node id is required.'];
    }
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node_storage->resetCache([$nid]);
    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $node_storage->load($nid);
    if ($node === NULL) {
      return ['status' => 'error', 'nid' => $nid, 'error' => "Node {$nid} does not exist."];
    }
    $applied = 0;
    $unchanged = 0;
    $rejected = [];
    $unmatched = [];
    $touched = [];
    $media_count = 0;
    $transaction = $this->database->startTransaction('icms_mcp_update_references');
    try {
      foreach (array_values($updates) as $position => $update) {
        if (!is_array($update) || (string) ($update['field'] ?? '') === '') {
          $rejected[] = ['index' => $position, 'reason' => 'an update needs a field name'];
          continue;
        }
        $field = (string) $update['field'];
        $langcode = (string) ($update['langcode'] ?? '');
        $path = is_array($update['path'] ?? NULL) ? $update['path'] : [];
        // On a detached node a language's sections are its own tree: a path
        // with a langcode walks that translation's list, not the default's.
        $root = $node;
        if (
          $path
          && $langcode !== ''
          && $node->hasTranslation($langcode)
          && self::isDetachedNode($node, $this->layoutsFieldName())
        ) {
          $root = $node->getTranslation($langcode);
        }
        $entity = $this->entityAtPath($root, $path);
        if ($entity === NULL) {
          $unmatched[] = ['index' => $position, 'field' => $field, 'path' => $path];
          continue;
        }
        $expect_bundle = $this->stripJsonApiPrefix((string) ($update['expect_bundle'] ?? ''));
        if ($expect_bundle !== '' && $entity->bundle() !== $expect_bundle) {
          $rejected[] = [
            'index' => $position,
            'reason' => sprintf("bundle '%s' at the path, '%s' expected", $entity->bundle(), $expect_bundle),
          ];
          continue;
        }
        if (!$entity->hasField($field)) {
          $rejected[] = ['index' => $position, 'reason' => sprintf("field '%s' does not exist on %s:%s", $field, $entity->getEntityTypeId(), $entity->bundle())];
          continue;
        }
        $definition = $entity->getFieldDefinition($field);
        $type = $definition->getType();
        if ($type !== 'entity_reference' && $type !== 'link') {
          $rejected[] = ['index' => $position, 'reason' => sprintf("field '%s' is a %s field; only entity_reference and link fields are written here", $field, $type)];
          continue;
        }
        $target = $entity;
        if ($langcode !== '' && $langcode !== $entity->language()->getId()) {
          if (!$entity->hasTranslation($langcode)) {
            $rejected[] = ['index' => $position, 'reason' => sprintf("no '%s' translation at the path", $langcode)];
            continue;
          }
          $target = $definition->isTranslatable() ? $entity->getTranslation($langcode) : $entity;
        }
        if ($type === 'link') {
          // A link that cannot be stored rejects the update: written, it
          // would leave the field without it (or empty) instead of as it was.
          $this->linkWarnings = [];
          $this->normalizeFieldValue($definition, $update['value'] ?? NULL);
          if ($this->linkWarnings) {
            $rejected[] = ['index' => $position, 'reason' => implode('; ', $this->linkWarnings)];
            $this->linkWarnings = [];
            continue;
          }
        }
        $before = $this->comparableFieldValue($target->get($field)->getValue());
        $this->setEntityField($target, $field, $update['value'] ?? NULL, $media_count);
        $after = $this->comparableFieldValue($target->get($field)->getValue());
        if ($before === $after) {
          $unchanged++;
          continue;
        }
        // Part of the import: keep the `changed` time it wrote.
        $target->setSyncing(TRUE);
        $target->save();
        $applied++;
        $touched[$target->getEntityTypeId() . ':' . $target->id() . ':' . $target->language()->getId()] = TRUE;
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->logger->error('icms_mcp:update_node_references rolled back: @msg', ['@msg' => $e->getMessage()]);
      return ['status' => 'error', 'nid' => $nid, 'error' => $e->getMessage()];
    }
    return [
      'status' => 'ok',
      'nid' => $nid,
      'applied' => $applied,
      'entities_touched' => count($touched),
      'unchanged' => $unchanged,
      'rejected' => $rejected,
      'unmatched' => $unmatched,
    ];
  }

  /**
   * The entity a `[{field?, index}]` path addresses, from the node down.
   */
  protected function entityAtPath(\Drupal\Core\Entity\FieldableEntityInterface $root, array $path): ?\Drupal\Core\Entity\FieldableEntityInterface {
    $entity = $root;
    foreach ($path as $step) {
      if (!is_array($step)) {
        return NULL;
      }
      $field = (string) ($step['field'] ?? '');
      if ($field === '') {
        $field = $this->layoutsFieldName();
      }
      $index = (int) ($step['index'] ?? -1);
      if ($index < 0 || !$entity->hasField($field)) {
        return NULL;
      }
      $definition = $entity->getFieldDefinition($field);
      if ($definition->getType() !== 'entity_reference_revisions' || (string) ($definition->getSetting('target_type') ?? '') !== 'paragraph') {
        return NULL;
      }
      $children = [];
      foreach ($entity->get($field) as $item) {
        $child = $item->entity ?? NULL;
        if ($child instanceof \Drupal\paragraphs\ParagraphInterface) {
          $children[] = $child;
        }
      }
      if (!isset($children[$index])) {
        return NULL;
      }
      $entity = $children[$index];
    }
    return $entity;
  }

  /**
   * A field value reduced to what identifies it, for change detection.
   */
  protected function comparableFieldValue(array $items): array {
    $out = [];
    foreach ($items as $item) {
      if (!is_array($item)) {
        $out[] = $item;
        continue;
      }
      $keep = [];
      foreach (['target_id', 'uri', 'title', 'value'] as $key) {
        if (array_key_exists($key, $item)) {
          $keep[$key] = is_numeric($item[$key]) ? (string) $item[$key] : $item[$key];
        }
      }
      $out[] = $keep ?: $item;
    }
    return $out;
  }

  // ---- Tool: read_node -----------------------------------------------------

  /**
   * Read back an imported node the way the migrator wrote it.
   *
   * Per language: publication state, title, path alias, the node's fields
   * (all configurable ones, or the `fields` asked for) and the paragraph tree
   * with each paragraph's translated state and status, so what landed can be
   * checked against what was sent without a public page that hides it.
   */
  protected function doReadNode(int $nid, array $langcodes, array $fields, bool $include_paragraphs): array {
    if ($nid <= 0) {
      return ['status' => 'error', 'error' => 'A node id is required.'];
    }
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node_storage->resetCache([$nid]);
    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $node_storage->load($nid);
    if ($node === NULL) {
      return ['status' => 'error', 'nid' => $nid, 'error' => "Node {$nid} does not exist."];
    }
    $wanted = array_values(array_filter(array_map('strval', $langcodes)));
    $field_filter = array_values(array_filter(array_map('strval', $fields)));
    $alias_manager = \Drupal::hasService('path_alias.manager') ? \Drupal::service('path_alias.manager') : NULL;
    $translations = [];
    foreach ($node->getTranslationLanguages() as $langcode => $language) {
      if ($wanted && !in_array($langcode, $wanted, TRUE)) {
        continue;
      }
      $translation = $node->getTranslation($langcode);
      $entry = [
        'langcode' => $langcode,
        'status' => $translation->isPublished(),
        'title' => $translation->getTitle(),
        'path_alias' => $alias_manager !== NULL ? (string) $alias_manager->getAliasByPath('/node/' . $nid, $langcode) : '',
        'fields' => FieldValueReader::readFields($translation, $field_filter),
      ];
      if ($include_paragraphs) {
        $entry['paragraphs'] = $this->readParagraphs($translation, $this->layoutsFieldName(), $langcode, 0);
      }
      $translations[$langcode] = $entry;
    }
    return [
      'status' => 'ok',
      'nid' => $nid,
      'bundle' => $node->bundle(),
      'default_langcode' => $node->getUntranslated()->language()->getId(),
      'translations' => $translations,
    ];
  }

  /**
   * The paragraph tree under one field of an entity, as read in `langcode`.
   */
  protected function readParagraphs(\Drupal\Core\Entity\FieldableEntityInterface $entity, string $field, string $langcode, int $depth): array {
    if ($depth > 8 || !$entity->hasField($field)) {
      return [];
    }
    $out = [];
    $sequence = 0;
    foreach ($entity->get($field) as $item) {
      $paragraph = $item->entity ?? NULL;
      if (!$paragraph instanceof \Drupal\paragraphs\ParagraphInterface) {
        continue;
      }
      $translated = $paragraph->hasTranslation($langcode);
      $view = $translated ? $paragraph->getTranslation($langcode) : $paragraph;
      $row = [
        'id' => (int) $paragraph->id(),
        'sequence' => $sequence++,
        'bundle' => $paragraph->bundle(),
        'translated' => $translated,
        'status' => $view->isPublished(),
        'fields' => FieldValueReader::readFields($view, []),
      ];
      $children = [];
      foreach ($view->getFieldDefinitions() as $name => $definition) {
        if ($definition->getType() === 'entity_reference_revisions' && (string) ($definition->getSetting('target_type') ?? '') === 'paragraph') {
          $nested = $this->readParagraphs($view, $name, $langcode, $depth + 1);
          if ($nested) {
            $children[$name] = $nested;
          }
        }
      }
      if ($children) {
        $row['children'] = $children;
      }
      $out[] = $row;
    }
    return $out;
  }

  // ---- Tool: set_front_page ------------------------------------------------

  /**
   * Make an imported node the site's front page.
   */
  protected function doSetFrontPage(int $nid): array {
    if ($nid <= 0) {
      return ['status' => 'error', 'error' => 'A node id is required.'];
    }
    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if ($node === NULL) {
      return ['status' => 'error', 'nid' => $nid, 'error' => "Node {$nid} does not exist."];
    }
    if (!$node->isPublished()) {
      return ['status' => 'error', 'nid' => $nid, 'error' => "Node {$nid} is not published; the front page must be."];
    }
    $config = \Drupal::configFactory()->getEditable('system.site');
    $previous = (string) $config->get('page.front');
    $current = '/node/' . $nid;
    if ($previous !== $current) {
      $config->set('page.front', $current)->save();
    }
    return ['status' => 'ok', 'nid' => $nid, 'previous' => $previous, 'current' => $current];
  }

  // ---- Tool: lookup_existing_node ------------------------------------------

  /**
   * The node an import of this page would land on, or null.
   *
   * By source key first (a page this migration imported before). When
   * `path_alias` or `is_front_page` is given and no key matches, also the
   * page somebody built by hand at the same path: `matched_by` then says
   * `alias` or `front_page`, and `adopted` for a hand-built page an earlier
   * run was told to keep. `bundle_conflict` names a hand-built page of
   * another bundle at that path, which no import can land on.
   */
  protected function doLookupExistingNode(string $source_url, string $path_alias = '', string $langcode = '', string $bundle = '', bool $is_front_page = FALSE): array {
    if ($source_url === '') {
      return ['status' => 'error', 'error' => 'source_url is required.'];
    }
    $source_field = $this->sourceKeyFieldName();
    // The idempotence_key shape is "{source_url}#{content_hash}". We match
    // by prefix on field_value, ordered by changed DESC to surface the most
    // recent import.
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition($source_field, $source_url . '#', 'STARTS_WITH')
      ->sort('changed', 'DESC')
      ->range(0, 1);
    try {
      $nids = $query->execute();
    }
    catch (\Throwable $e) {
      return [
        'status' => 'error',
        'error' => 'Lookup failed (is field ' . $source_field . ' present?): ' . $e->getMessage(),
        'source_url' => $source_url,
      ];
    }
    $node = NULL;
    $matched_by = NULL;
    $bundle_conflict = NULL;
    if ($nids) {
      $node = $this->entityTypeManager->getStorage('node')->load((int) reset($nids));
      if ($node !== NULL) {
        $matched_by = $this->isAdoptedNode((int) $node->id()) ? 'adopted' : 'source_key';
      }
    }
    if ($node === NULL && ($path_alias !== '' || $is_front_page)) {
      [$unmanaged_nid, $unmanaged_by, $bundle_conflict] = $this->findUnmanagedNode($bundle, $path_alias, $langcode, $is_front_page);
      if ($unmanaged_nid !== NULL) {
        $node = $this->entityTypeManager->getStorage('node')->load($unmanaged_nid);
        $matched_by = $unmanaged_by;
      }
    }
    if ($node === NULL) {
      return [
        'status' => 'ok',
        'source_url' => $source_url,
        'node' => NULL,
        ...($bundle_conflict !== NULL ? ['bundle_conflict' => $bundle_conflict] : []),
      ];
    }
    $nid = (int) $node->id();
    $key = $node->hasField($source_field) ? (string) $node->get($source_field)->value : '';
    $hash = '';
    if (str_contains($key, '#')) {
      [, $hash] = explode('#', $key, 2);
    }
    return [
      'status' => 'ok',
      'source_url' => $source_url,
      'node' => [
        'nid' => $nid,
        'vid' => (int) $node->getRevisionId(),
        'bundle' => $node->bundle(),
        'idempotence_key' => $key,
        'content_hash' => $hash,
        'changed' => (int) $node->getChangedTime(),
        'title' => $node->label(),
        'matched_by' => $matched_by,
        'url' => $this->nodeSummary($nid)['url'],
      ],
    ];
  }

  // ---- pages that exist before the migration ---------------------------------

  /**
   * State key: `{nid: {decision, source_url, time}}` for hand-built pages a
   * run was told to keep.
   */
  protected const ADOPTED_STATE = 'icms_mcp.adopted_nodes';

  /**
   * What an import does with the node it matched.
   *
   * `proceed` for no match and for a page this migration wrote itself (the
   * run's strategy applies as always). A page matched only by its path, or
   * one an earlier run kept, belongs to somebody else: `keep` or `overwrite`
   * as the caller asked, `conflict` when it did not say — never a silent
   * write, never a duplicate.
   */
  public static function unmanagedDecision(?string $matched_by, string $on_unmanaged): string {
    if (!in_array($matched_by, ['alias', 'front_page', 'adopted'], TRUE)) {
      return 'proceed';
    }
    $on_unmanaged = strtolower(trim($on_unmanaged));
    return in_array($on_unmanaged, ['keep', 'overwrite'], TRUE) ? $on_unmanaged : 'conflict';
  }

  /**
   * The internal path an alias lookup should be made for, or '' for none.
   *
   * Empty paths, the bare root and system paths (`/node/12`, `/admin/…`)
   * name no hand-built page: the first two are the front page, which has its
   * own lookup, and a system path as an alias would capture this site's own
   * route (see ::applyPathAlias).
   */
  public static function aliasLookupPath(string $alias): string {
    $alias = trim($alias);
    if ($alias === '') {
      return '';
    }
    $alias = '/' . trim($alias, '/');
    if ($alias === '/' || self::isSystemPath($alias)) {
      return '';
    }
    return $alias;
  }

  /**
   * The node id of an internal `/node/<id>` path, or NULL.
   */
  public static function nodeIdFromPath(string $path): ?int {
    return preg_match('#^/node/(\d+)$#', trim($path), $m) ? (int) $m[1] : NULL;
  }

  /**
   * The hand-built node at this page's path, when there is exactly that.
   *
   * Returns `[nid, matched_by, conflict]`. A node counts only when it holds
   * no source key: one that does was imported from another source page, and
   * is that page's to update. The same path under another bundle is returned
   * as `conflict` (`{nid, bundle, title, url}`) with no nid — content of one
   * bundle is never written into a node of another.
   */
  protected function findUnmanagedNode(string $bundle, string $path_alias, string $langcode, bool $is_front_page): array {
    if (!\Drupal::hasService('path_alias.manager')) {
      return [NULL, NULL, NULL];
    }
    $alias_manager = \Drupal::service('path_alias.manager');
    $langcode = $langcode !== '' ? $langcode : NULL;
    $internal = '';
    $matched_by = 'alias';
    try {
      if ($is_front_page) {
        $front = (string) \Drupal::config('system.site')->get('page.front');
        $internal = $front !== '' ? (string) $alias_manager->getPathByAlias($front, $langcode) : '';
        $matched_by = 'front_page';
      }
      if (self::nodeIdFromPath($internal) === NULL) {
        $lookup = self::aliasLookupPath($path_alias);
        $internal = $lookup !== '' ? (string) $alias_manager->getPathByAlias($lookup, $langcode) : '';
        $matched_by = 'alias';
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('icms_mcp:findUnmanagedNode failed: @msg', ['@msg' => $e->getMessage()]);
      return [NULL, NULL, NULL];
    }
    $nid = self::nodeIdFromPath($internal);
    if ($nid === NULL) {
      return [NULL, NULL, NULL];
    }
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if ($node === NULL) {
      return [NULL, NULL, NULL];
    }
    $source_field = $this->sourceKeyFieldName();
    if ($node->hasField($source_field) && !$node->get($source_field)->isEmpty()) {
      return [NULL, NULL, NULL];
    }
    if ($bundle !== '' && $node->bundle() !== $bundle) {
      return [NULL, NULL, $this->nodeSummary($nid)];
    }
    return [$nid, $matched_by, NULL];
  }

  /**
   * `{nid, bundle, title, status, changed, url}` of a node, for a reviewer.
   */
  protected function nodeSummary(int $nid): array {
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if ($node === NULL) {
      return ['nid' => $nid, 'bundle' => '', 'title' => '', 'url' => ''];
    }
    try {
      $url = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    }
    catch (\Throwable) {
      $url = '';
    }
    return [
      'nid' => $nid,
      'bundle' => $node->bundle(),
      'title' => (string) $node->label(),
      'status' => $node->isPublished(),
      'changed' => (int) $node->getChangedTime(),
      'url' => $url,
    ];
  }

  /**
   * Keep a hand-built page: give it this page's source key and remember it.
   *
   * Nothing else on the node is touched. The key is what makes the rest of
   * the migration find it — menu links, references and in-text links to the
   * source page resolve to this node exactly as if it had been imported.
   */
  protected function adoptNode(int $nid, string $idempotence_key, string $source_url): void {
    $storage = $this->entityTypeManager->getStorage('node');
    $storage->resetCache([$nid]);
    /** @var \Drupal\node\NodeInterface|null $node */
    $node = $storage->load($nid);
    if ($node === NULL) {
      throw new \RuntimeException("Existing node {$nid} disappeared between lookup and write.");
    }
    $source_field = $this->sourceKeyFieldName();
    if (!$node->hasField($source_field)) {
      icms_mcp_ensure_source_key_field($node->bundle());
      $storage->resetCache([$nid]);
      $node = $storage->load($nid);
    }
    $node = $node->getUntranslated();
    if ((string) $node->get($source_field)->value !== $idempotence_key) {
      $node->set($source_field, $this->normalizeFieldValue($node->getFieldDefinition($source_field), $idempotence_key));
      $node->setNewRevision(FALSE);
      $node->save();
    }
    $adopted = $this->adoptedNodes();
    $adopted[$nid] = ['decision' => 'keep', 'source_url' => $source_url, 'time' => $this->time->getRequestTime()];
    $this->state->set(self::ADOPTED_STATE, $adopted);
  }

  /**
   * Whether an earlier run was told to keep this hand-built node.
   */
  protected function isAdoptedNode(int $nid): bool {
    return isset($this->adoptedNodes()[$nid]);
  }

  /**
   * Stop treating a node as hand-built (it was overwritten on purpose).
   */
  protected function forgetAdoptedNode(int $nid): void {
    $adopted = $this->adoptedNodes();
    if (isset($adopted[$nid])) {
      unset($adopted[$nid]);
      $this->state->set(self::ADOPTED_STATE, $adopted);
    }
  }

  protected function adoptedNodes(): array {
    $adopted = $this->state->get(self::ADOPTED_STATE, []);
    return is_array($adopted) ? $adopted : [];
  }

  // ---- helpers -------------------------------------------------------------

  /**
   * Find an existing node for this source URL on the configured source-key
   * field. Matches by `source_url + "#"` prefix so any prior import of the
   * same page (regardless of content_hash) is found.
   */
  protected function findNodeBySourceUrl(?string $bundle, string $field, string $source_url): ?int {
    if ($source_url === '') {
      return NULL;
    }
    try {
      $query = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(FALSE);
      if ($bundle !== NULL && $bundle !== '') {
        $query->condition('type', $bundle);
      }
      $nids = $query
        ->condition($field, $source_url . '#', 'STARTS_WITH')
        ->sort('changed', 'DESC')
        ->range(0, 1)
        ->execute();
      return $nids ? (int) reset($nids) : NULL;
    }
    catch (\Throwable $e) {
      $this->logger->warning('icms_mcp:findNodeBySourceUrl failed: @msg', ['@msg' => $e->getMessage()]);
      return NULL;
    }
  }

  // ---- Tool: delete_preview_pages -------------------------------------------

  /**
   * Host of the source URL a preview page is imported with. `.invalid` is
   * reserved (RFC 2606): no real source page can ever carry it, so a node
   * whose source key starts with it was written as a preview and nothing else.
   */
  public const PREVIEW_SOURCE_HOST = 'icms-preview.invalid';

  /**
   * The source-key prefix of one scope's preview pages, or '' for a scope
   * that is not a plain token.
   *
   * A preview page is an ordinary `import_pivot` whose source URL is
   * `https://icms-preview.invalid/<scope>/<name>`. The scope (a run id) keeps
   * two reviewers' previews apart; it must be a token of letters, digits,
   * `_` and `-`, at least six long, so a prefix can never be widened to
   * "every preview" or, worse, to nothing.
   */
  public static function previewKeyPrefix(string $scope): string {
    if (preg_match('/^[A-Za-z0-9_-]{6,128}$/', $scope) !== 1) {
      return '';
    }
    return 'https://' . self::PREVIEW_SOURCE_HOST . '/' . $scope . '/';
  }

  /**
   * Delete the preview pages of one scope.
   *
   * Only nodes whose source key starts with that scope's preview prefix are
   * touched: content a migration imported from a real source, and pages built
   * by hand, carry no such key and cannot be reached from here.
   */
  protected function doDeletePreviewPages(string $scope, bool $dry_run): array {
    $prefix = self::previewKeyPrefix($scope);
    if ($prefix === '') {
      return [
        'status' => 'error',
        'error' => 'scope must be 6 to 128 letters, digits, "_" or "-".',
      ];
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $nids = array_map('intval', array_values($storage->getQuery()
      ->accessCheck(FALSE)
      ->condition($this->sourceKeyFieldName(), $prefix, 'STARTS_WITH')
      ->execute()));
    if ($dry_run || $nids === []) {
      return [
        'status' => 'ok',
        'scope' => $scope,
        'dry_run' => $dry_run,
        'matched' => count($nids),
        'deleted' => 0,
        'nids' => $nids,
      ];
    }
    $deleted = [];
    foreach (array_chunk($nids, 50) as $chunk) {
      $nodes = $storage->loadMultiple($chunk);
      $storage->delete($nodes);
      array_push($deleted, ...array_map('intval', array_keys($nodes)));
    }
    $this->journal('preview_pages_deleted', ['scope' => $scope, 'nids' => $deleted]);
    return [
      'status' => 'ok',
      'scope' => $scope,
      'dry_run' => FALSE,
      'matched' => count($nids),
      'deleted' => count($deleted),
      'nids' => $deleted,
    ];
  }

  /**
   * Extract the source URL component from an idempotence_key
   * ({source_url}#{content_hash}). Returns '' if the key has no '#'.
   */
  protected function extractSourceUrl(string $idempotence_key): string {
    if ($idempotence_key === '' || !str_contains($idempotence_key, '#')) {
      return '';
    }
    [$url] = explode('#', $idempotence_key, 2);
    return $url;
  }

  /**
   * Strip the JSON:API "type--bundle" prefix the contract uses (the agent
   * sends "node--icms_page", "paragraph--icms_layout_text", etc.).
   */
  protected function stripJsonApiPrefix(string $type_raw): string {
    if ($type_raw === '') {
      return '';
    }
    $parts = explode('--', $type_raw, 2);
    return count($parts) === 2 ? $parts[1] : $type_raw;
  }

  /**
   * The field that identifies a bundle's nodes besides the source key.
   *
   * State `icms_mcp.identity_fields`: `{bundle: field}` (an array, or the
   * JSON a `drush state:set` passes). Empty by default — only a site whose
   * nodes exist before the migration (products from an ERP feed) needs it.
   */
  public static function identityFieldFor(mixed $config, string $bundle): string {
    if (is_string($config)) {
      $decoded = json_decode($config, TRUE);
      $config = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($config)) {
      return '';
    }
    $field = $config[$bundle] ?? '';
    return is_string($field) ? trim($field) : '';
  }

  /**
   * The configured identity fields, `{bundle: field}`.
   */
  public function identityFields(): array {
    $config = $this->state->get('icms_mcp.identity_fields', []);
    if (is_string($config)) {
      $decoded = json_decode($config, TRUE);
      $config = is_array($decoded) ? $decoded : [];
    }
    $fields = [];
    foreach (is_array($config) ? $config : [] as $bundle => $field) {
      if (is_string($field) && trim($field) !== '') {
        $fields[(string) $bundle] = trim($field);
      }
    }
    ksort($fields);
    return $fields;
  }

  /**
   * The node of `$bundle` the page's identity value names, when there is one.
   *
   * Returns `[nid, warning]`: the nid when exactly one node carries the
   * value and holds no other page's source key; NULL with a warning when
   * the value names several nodes or one another source page already
   * claimed (the data is not what we think — never pick one); NULL without
   * a warning when the bundle has no identity field, the page carries no
   * value, or nothing matches (the node is created as usual).
   */
  protected function findNodeByIdentity(string $bundle, array $attrs): array {
    $field = self::identityFieldFor($this->state->get('icms_mcp.identity_fields', []), $bundle);
    if ($field === '' || !array_key_exists($field, $attrs)) {
      return [NULL, NULL];
    }
    $raw = $attrs[$field];
    if (is_array($raw)) {
      $raw = $raw['value'] ?? $raw['target_id'] ?? reset($raw);
    }
    $value = trim((string) (is_scalar($raw) ? $raw : ''));
    if ($value === '') {
      return [NULL, NULL];
    }
    try {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', $bundle)
        ->condition($field, $value)
        ->range(0, 2)
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('icms_mcp:findNodeByIdentity failed: @msg', ['@msg' => $e->getMessage()]);
      return [NULL, NULL];
    }
    if (!$nids) {
      return [NULL, NULL];
    }
    if (count($nids) > 1) {
      $listing = implode(', ', $nids);
      return [
        NULL,
        "Identity {$field} = '{$value}' names several {$bundle} nodes ({$listing}); a new node was created instead of guessing.",
      ];
    }
    $nid = (int) reset($nids);
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    $source_field = $this->sourceKeyFieldName();
    if ($node !== NULL && $node->hasField($source_field) && !$node->get($source_field)->isEmpty()) {
      $other = (string) $node->get($source_field)->value;
      return [
        NULL,
        "Identity {$field} = '{$value}' names node {$nid}, which another source page already imported ({$other}); a new node was created instead of overwriting it.",
      ];
    }
    return [$nid, NULL];
  }

  protected function sourceKeyFieldName(): string {
    return (string) $this->state->get('icms_mcp.source_key_field', self::DEFAULT_SOURCE_KEY_FIELD);
  }

  protected function layoutsFieldName(): string {
    return (string) $this->state->get('icms_mcp.layouts_field', self::DEFAULT_LAYOUTS_FIELD);
  }

  /**
   * Persist an incoming pivot as JSON in Drupal's private filesystem.
   *
   * Logging is deliberately best-effort: a missing/misconfigured private
   * filesystem must never prevent validation or import. Set the Drupal state
   * key `icms_mcp.log_pivots` to FALSE to disable this diagnostic log.
   */
  protected function logReceivedPivot(string $operation, mixed $pivot): ?string {
    if (!(bool) $this->state->get('icms_mcp.log_pivots', TRUE)) {
      return NULL;
    }

    try {
      $directory = 'private://icms_mcp/pivots';
      if (!$this->fileSystem->prepareDirectory(
        $directory,
        FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
      )) {
        throw new \RuntimeException("Could not prepare private pivot log directory '{$directory}'.");
      }

      $json = json_encode(
        [
          'logged_at' => gmdate(DATE_ATOM),
          'operation' => $operation,
          'pivot' => $pivot,
        ],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
      );
      $fingerprint = substr(hash('sha256', $json), 0, 12);
      $nonce = bin2hex(random_bytes(3));
      $filename = sprintf(
        '%s/%s-%s-%s-%s.json',
        $directory,
        gmdate('Ymd-His'),
        preg_replace('/[^a-z0-9_-]+/i', '-', $operation),
        $fingerprint,
        $nonce,
      );
      $saved_uri = $this->fileSystem->saveData(
        $json . PHP_EOL,
        $filename,
        FileExists::Error,
      );
      if ($saved_uri === FALSE) {
        throw new \RuntimeException("Could not write private pivot log '{$filename}'.");
      }

      $this->logger->notice('Saved received @operation pivot to @uri', [
        '@operation' => $operation,
        '@uri' => $saved_uri,
      ]);
      return $saved_uri;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Could not save received @operation pivot: @message', [
        '@operation' => $operation,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Log a structured journal entry and return it as the tool result.
   * Uses the icms_mcp logger channel → visible in admin/reports/dblog with
   * batch_id / run_id / idempotence_key in the context for correlation.
   */
  protected function journal(string $action, array $payload): array {
    $payload['action'] = $action;
    $payload['timestamp'] = $this->time->getRequestTime();
    $this->logger->info('icms_mcp:@action key=@key', [
      '@action' => $action,
      '@key' => $payload['idempotence_key'] ?? '(none)',
      'context' => $payload,
    ]);
    if (!isset($payload['status'])) {
      // Map action → status if the writer didn't set one explicitly.
      $payload['status'] = match ($action) {
        'created', 'updated', 'skipped' => 'ok',
        'conflict' => 'conflict',
        'error' => 'error',
        default => $action,
      };
    }
    return $payload;
  }


}
