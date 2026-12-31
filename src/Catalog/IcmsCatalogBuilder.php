<?php

declare(strict_types=1);

namespace Drupal\icms_mcp\Catalog;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\paragraphs_blokkli\BlokkliOptionsSchemaHelper;
use Symfony\Component\Yaml\Yaml;

/** Builds compact ICMS catalog manifests and targeted component contracts. */
final class IcmsCatalogBuilder {

  /**
   * ICMS node base field (ICMS-768, unreleased): a page whose translations own their paragraphs.
   */
  public const DETACHED_CONTENT_FLAG = 'icms_detached_content';

  /**
   * The field a library item's component carries its title in.
   */
  public const LIBRARY_TITLE_FIELD = 'field_icms_title';

  private ?array $descriptionCache = NULL;

  /**
   * The options of each ICMS layout, from the packaged list.
   */
  private ?array $icmsOptionsCache = NULL;

  /**
   * The decoded blökkli schema file; FALSE = looked for and not readable.
   */
  private array|false|null $schemaCache = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityTypeBundleInfoInterface $bundleInfo,
    private readonly EntityFieldManagerInterface $fieldManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ModuleExtensionList $moduleExtensionList,
    private readonly LanguageManagerInterface $languageManager,
    private readonly ?BlokkliOptionsSchemaHelper $schemaHelper = NULL,
  ) {}

  /**
   * Languages enabled on this target, and the default one.
   *
   * A migration's source languages have to exist here before translations can
   * land; without this the "enable these languages" checklist item has no
   * closing test.
   */
  private function languages(): array {
    $enabled = array_keys($this->languageManager->getLanguages());
    sort($enabled);
    return [
      'enabled' => array_values($enabled),
      'default' => $this->languageManager->getDefaultLanguage()->getId(),
    ];
  }

  /**
   * The roles a migrated account can be given on this site.
   *
   * The migration's role gate maps each SOURCE role onto one of these, so the
   * gate needs the list before any user is imported. `anonymous` and
   * `authenticated` are omitted: they are implicit on every account and never
   * a mapping decision.
   */
  private function webforms(): array {
    if (!$this->entityTypeManager->hasDefinition('webform')) {
      return [];
    }
    return self::webformEntries($this->entityTypeManager->getStorage('webform')->loadMultiple());
  }

  /**
   * The published items of the paragraphs library, with what each one holds.
   */
  private function libraryItems(): array {
    if (!$this->entityTypeManager->hasDefinition('paragraphs_library_item')) {
      return [];
    }
    $rows = [];
    foreach ($this->entityTypeManager->getStorage('paragraphs_library_item')->loadMultiple() as $item) {
      if (method_exists($item, 'isPublished') && !$item->isPublished()) {
        continue;
      }
      $paragraph = $item instanceof FieldableEntityInterface && $item->hasField('paragraphs')
        ? $item->get('paragraphs')->entity
        : NULL;
      $titles = [];
      if ($paragraph instanceof TranslatableInterface && $paragraph instanceof FieldableEntityInterface && $paragraph->hasField(self::LIBRARY_TITLE_FIELD)) {
        foreach (array_keys($paragraph->getTranslationLanguages()) as $langcode) {
          $titles[$langcode] = (string) $paragraph->getTranslation($langcode)->get(self::LIBRARY_TITLE_FIELD)->value;
        }
      }
      $rows[] = [
        'id' => $item->id(),
        'uuid' => $item->uuid(),
        'label' => $item->label(),
        'bundle' => $paragraph?->bundle(),
        'titles' => $titles,
      ];
    }
    return self::libraryItemEntries($rows);
  }

  /**
   * `[{id, uuid, label, bundle, titles}]` for library items, sorted by label.
   *
   * `bundle` is the component the item holds and `titles` that component's
   * title per language, tags stripped: what a migration compares a source
   * section's heading with. An item without a uuid is left out, a language
   * without a title too.
   *
   * @param array<int, array<string, mixed>> $rows
   *   One row per library item: id, uuid, label, bundle, titles by langcode.
   */
  public static function libraryItemEntries(array $rows): array {
    $entries = [];
    foreach ($rows as $row) {
      $uuid = trim((string) ($row['uuid'] ?? ''));
      if ($uuid === '') {
        continue;
      }
      $titles = [];
      foreach ((array) ($row['titles'] ?? []) as $langcode => $title) {
        $title = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $title), ENT_QUOTES | ENT_HTML5)) ?? '');
        if ($title !== '') {
          $titles[(string) $langcode] = $title;
        }
      }
      ksort($titles);
      $entries[] = [
        'id' => (int) ($row['id'] ?? 0),
        'uuid' => $uuid,
        'label' => trim((string) ($row['label'] ?? '')),
        'bundle' => trim((string) ($row['bundle'] ?? '')),
        'titles' => $titles,
      ];
    }
    usort($entries, static fn(array $a, array $b): int => [$a['label'], $a['uuid']] <=> [$b['label'], $b['uuid']]);
    return $entries;
  }

  /**
   * `[{id, label, uuid}]` for webform config entities, sorted by id; example and
   * template forms the module ships are left out.
   *
   * @param iterable<\Drupal\Core\Entity\EntityInterface> $webforms
   *   Loaded webform entities.
   */
  public static function webformEntries(iterable $webforms): array {
    $entries = [];
    foreach ($webforms as $webform) {
      $id = (string) $webform->id();
      if ($id === '' || str_starts_with($id, 'example_') || str_starts_with($id, 'template_')) {
        continue;
      }
      // The uuid tells a form an import made (the source's uuid) from
      // another form that only shares the id.
      $entries[$id] = ['id' => $id, 'label' => (string) $webform->label(), 'uuid' => (string) $webform->uuid()];
    }
    ksort($entries);
    return array_values($entries);
  }

  /**
   * The rich-text styles the ICMS editor offers, per text format.
   *
   * Reads every `editor.editor.*` config: the CKEditor 5 style plugin's
   * `styles` (label + the element with its classes) and the matching text
   * format's `filter_html` `allowed_html`, reduced to the classes it allows
   * on `<p>` and `<span>`. Empty when no editor is configured.
   */
  private function editorTextStyles(): array {
    $formats = [];
    foreach ($this->configFactory->listAll('editor.editor.') as $name) {
      $editor = $this->configFactory->get($name);
      $format = (string) ($editor->get('format') ?? substr($name, strlen('editor.editor.')));
      $styles = $editor->get('settings.plugins.ckeditor5_style.styles');
      $filter = $this->configFactory->get('filter.format.' . $format);
      $formats[$format] = self::editorTextStyleEntry(
        $format,
        (string) ($filter->get('name') ?? $format),
        is_array($styles) ? $styles : [],
        (string) ($filter->get('filters.filter_html.settings.allowed_html') ?? ''),
      );
    }
    ksort($formats);
    return array_values($formats);
  }

  /**
   * One format's editor styles: `{format, label, styles: [{label, element, classes}],
   * allowedClasses: {p: [...], span: [...]}}`.
   *
   * @param array<int, array{label?: string, element?: string}> $styles
   *   The `ckeditor5_style.styles` entries.
   */
  public static function editorTextStyleEntry(string $format, string $label, array $styles, string $allowed_html): array {
    $entries = [];
    foreach ($styles as $style) {
      $element = (string) ($style['element'] ?? '');
      if ($element === '') {
        continue;
      }
      $tag = preg_match('/^<\s*([a-z0-9]+)/i', $element, $m) ? strtolower($m[1]) : '';
      $classes = preg_match('/class="([^"]*)"/', $element, $m) ? preg_split('/\s+/', trim($m[1])) ?: [] : [];
      $entries[] = [
        'label' => (string) ($style['label'] ?? ''),
        'element' => $element,
        'tag' => $tag,
        'classes' => array_values(array_filter($classes)),
      ];
    }
    $allowed = [];
    if (preg_match_all('/<(p|span|h[1-6]|blockquote)\b([^>]*)>/i', $allowed_html, $tags, PREG_SET_ORDER)) {
      foreach ($tags as $tag) {
        $name = strtolower($tag[1]);
        $classes = preg_match('/class="([^"]*)"/', $tag[2], $m) ? preg_split('/\s+/', trim($m[1])) ?: [] : [];
        $allowed[$name] = array_values(array_unique(array_merge($allowed[$name] ?? [], array_filter($classes))));
      }
    }
    return [
      'format' => $format,
      'label' => $label,
      'styles' => $entries,
      'allowedClasses' => $allowed,
    ];
  }

  /**
   * The site's menus, so the migration's menu gate can offer the REAL ones.
   *
   * Without this the agent falls back to Drupal's standard four (main, footer,
   * account, tools) and a menu the product ships — ICMS's `meta` — is not
   * offered at all, although the target has it: the reviewer has to type its
   * machine name by hand to map anything onto it.
   */
  private function menus(): array {
    if (!$this->entityTypeManager->hasDefinition('menu')) {
      return [];
    }
    $menus = [];
    foreach ($this->entityTypeManager->getStorage('menu')->loadMultiple() as $menu) {
      $menus[] = ['id' => $menu->id(), 'label' => (string) $menu->label()];
    }
    usort($menus, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
    return $menus;
  }

  private function roles(): array {
    if (!$this->entityTypeManager->hasDefinition('user_role')) {
      return [];
    }
    $roles = [];
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $role) {
      if (in_array($role->id(), ['anonymous', 'authenticated'], TRUE)) {
        continue;
      }
      $roles[] = ['id' => $role->id(), 'label' => (string) $role->label()];
    }
    return $roles;
  }

  /**
   * Whether content translation is enabled for a bundle.
   *
   * Read from config rather than the content_translation API so the catalog
   * still builds on a site without that module installed. A translatable field
   * on a bundle that has translation switched off never gets translated.
   */
  private function contentTranslationEnabled(string $entityType, string $bundle): bool {
    $settings = $this->configFactory
      ->get('language.content_settings.' . $entityType . '.' . $bundle)
      ->get('third_party_settings');
    return (bool) ($settings['content_translation']['enabled'] ?? FALSE);
  }

  /** Return the compact, normalized catalog manifest. */
  public function buildManifest(string $sourceField, string $layoutsField, array $identityFields = []): array {
    $descriptions = $this->descriptions();
    $options = $this->options();
    $fieldDefinitions = [];
    $indexes = [];
    foreach (['node', 'paragraph', 'media'] as $entityType) {
      if (!$this->entityTypeManager->hasDefinition($entityType)) {
        $indexes[$entityType . 'Types'] = [];
        continue;
      }
      $bundles = $this->bundleInfo->getBundleInfo($entityType);
      $index = [];
      foreach ($bundles as $bundle => $info) {
        $fields = $this->configuredFields($entityType, $bundle);
        if ($entityType === 'node') {
          $fields += $this->baseNodeFields($bundle);
        }
        foreach ($fields as $name => $definition) {
          $key = $entityType . '.' . $name;
          $fieldDefinitions[$key] ??= $this->storageDefinition($definition);
        }
        $editorial = $descriptions[$entityType][$bundle] ?? [];
        $entry = [
          'id' => $bundle,
          'label' => (string) ($info['label'] ?? $bundle),
          'description' => (string) ($editorial['summary'] ?? ''),
          'fieldRefs' => array_map(fn(string $name): string => $entityType . '.' . $name, array_keys($fields)),
          'capabilities' => $this->capabilities($fields, $editorial),
          'contentTranslationEnabled' => $this->contentTranslationEnabled($entityType, $bundle),
        ];
        if ($entityType === 'node') {
          $entry['pageFields'] = self::pageFieldsFromEditorial($editorial);
        }
        if ($entityType === 'media') {
          // What the bundle's file field accepts: whether an SVG can be a
          // picture here is a site setting, not a rule.
          $extensions = $this->mediaFileExtensions($bundle);
          if ($extensions !== []) {
            $entry['fileExtensions'] = $extensions;
          }
        }
        if ($entityType === 'paragraph') {
          $entry['role'] = (string) ($editorial['role'] ?? 'component');
          // The bundle's real options come from the frontend-generated blökkli
          // schema (`paragraphs_blokkli.settings: schema_file`): a hero has no
          // spacing, a media block no alignment, a button its own `buttonStyle`.
          // Without a schema on this site the old approximation stands —
          // every global option on every layout bundle, none on elements.
          $schemaOptions = $this->schemaOptions($bundle);
          if ($schemaOptions !== NULL) {
            $entry['optionRefs'] = array_keys($schemaOptions);
            // What each value does to the layout is declared, not derived:
            // the packaged option list and the project's
            // `icms_mcp.catalog_options` carry `description` / `effects`.
            $entry['optionDefinitions'] = self::withOptionEffects($schemaOptions, $options, $bundle);
          }
          else {
            $entry['optionRefs'] = str_starts_with($bundle, 'icms_layout_') ? array_keys($options) : [];
          }
          $entry['childBundles'] = $this->childBundles($fields);
        }
        $index[$bundle] = $entry;
      }
      ksort($index);
      $indexes[$entityType . 'Types'] = $index;
    }
    ksort($fieldDefinitions);

    $allowedByNodeType = [];
    foreach (array_keys($indexes['nodeTypes']) as $nodeBundle) {
      $nodeDefinitions = $this->fieldManager->getFieldDefinitions('node', $nodeBundle);
      $paragraphSlots = [];
      if (isset($nodeDefinitions[$layoutsField])) {
        $allowed = array_keys($nodeDefinitions[$layoutsField]->getSetting('handler_settings')['target_bundles'] ?? []);
        sort($allowed);
        $paragraphSlots[$layoutsField] = [
          'fieldRef' => 'node.' . $layoutsField,
          'targetBundles' => $allowed,
        ];
        $allowedByNodeType[$nodeBundle] = $allowed;
        // Whether a page of this bundle can hold a different paragraph tree
        // per language (ICMS detached content needs the field
        // translatable). The migration blocks a run whose source pages
        // diverge per language until this is TRUE on their bundle.
        $indexes['nodeTypes'][$nodeBundle]['paragraphsFieldTranslatable'] = $nodeDefinitions[$layoutsField]->isTranslatable();
      }
      $indexes['nodeTypes'][$nodeBundle]['paragraphSlots'] = $paragraphSlots;
    }
    ksort($allowedByNodeType);
    $allowed = $allowedByNodeType['icms_page'] ?? [];

    // Existing taxonomy vocabularies: the migration tool's vocabulary-mapping
    // HITL offers these as "map to" targets. Creating vocabularies is target
    // setup (config-in-git via the dev skill), never an MCP write.
    $vocabularies = [];
    // `vocabularies` stays the id → label map every consumer relies on; the
    // details beside it carry what the vocabulary gate shows a reviewer.
    $vocabularyDetails = [];
    if ($this->entityTypeManager->hasDefinition('taxonomy_vocabulary')) {
      foreach ($this->entityTypeManager->getStorage('taxonomy_vocabulary')->loadMultiple() as $vocabulary) {
        $vocabularies[(string) $vocabulary->id()] = (string) $vocabulary->label();
        $vocabularyDetails[(string) $vocabulary->id()] = [
          'label' => (string) $vocabulary->label(),
          'description' => trim(strip_tags((string) $vocabulary->getDescription())),
        ];
      }
      ksort($vocabularies);
      ksort($vocabularyDetails);
    }

    // The hand-maintained option list documents; the schema knows the values.
    // A global option whose values the yml leaves empty (`cardVariant`,
    // `teaserVariant`, …) takes them from the first bundle that declares it,
    // so the migration can spell a value the target actually accepts.
    foreach ($indexes['paragraphTypes'] as $entry) {
      foreach ($entry['optionDefinitions'] ?? [] as $name => $definition) {
        if (!isset($options[$name])) {
          continue;
        }
        if (empty($options[$name]['values']) && !empty($definition['values'])) {
          $options[$name]['values'] = $definition['values'];
        }
      }
    }

    $manifest = [
      'status' => 'ok',
      // v3 adds `languages`, per-bundle `contentTranslationEnabled` and a
      // `translatable` flag on each field, so the translation checklist items
      // become verifiable instead of advisory. It also carries `menus`, so the
      // menu gate maps onto the target's real menus instead of Drupal's
      // standard four. Readers tolerate v2.
      'format' => 'icms-target-catalog-v3',
      'site' => [
        'sourceKeyField' => $sourceField,
        'layoutsField' => $layoutsField,
        // Per bundle, the field that identifies a node that exists BEFORE
        // the migration (ERP products): the import updates such a node when
        // the page carries the same value. `{bundle: field}`, empty unless
        // the site set `icms_mcp.identity_fields`.
        'identityFields' => $identityFields,
      ],
      'languages' => $this->languages(),
      // Additive to v3 (the format name stays, so an engine that predates
      // this key keeps hydrating the catalog): per node bundle
      // `paragraphsFieldTranslatable` and this block, so the migration can
      // tell whether a page may own a paragraph tree per language
      // (ICMS-768, unreleased) before it imports one. Absent = cannot verify.
      'detachedContent' => $this->detachedContent(),
      'roles' => $this->roles(),
      'menus' => $this->menus(),
      // The target's webforms, for the section gate's "bind to" dropdown, and
      // whether the module exists at all — a source that ships forms needs it.
      'webforms' => $this->webforms(),
      'webformModuleInstalled' => $this->entityTypeManager->hasDefinition('webform'),
      // The reusable components editors keep in the paragraphs library (a
      // block of accreditation logos shown on many pages). A migration links
      // a source section to the item that holds the same block instead of
      // creating that block again on every page; it never creates an item.
      'libraryItems' => $this->libraryItems(),
      // The rich-text styles the editor offers (CKEditor 5 style plugin +
      // the format's allowed classes): what a source's `lead` / `small` /
      // blockquote text can bind to, and what a design handoff's type scale
      // has to add before an editor can pick it.
      'editorTextStyles' => $this->editorTextStyles(),
      'vocabularies' => $vocabularies,
      'vocabularyDetails' => $vocabularyDetails,
      'fieldDefinitions' => $fieldDefinitions,
      'optionDefinitions' => $options,
      // Background pictures of the source the project knows by file name:
      // decoration the target draws itself (an option), or leaves out.
      'sourceBackgrounds' => self::sourceBackgroundsFromConfig(
        $this->configFactory->get('icms_mcp.catalog_options')->get('sourceBackgrounds'),
      ),
      // Option and field values the project wants on every migrated
      // component, whatever the migration proposed or a reviewer chose.
      'enforced' => self::enforcedFromConfig(
        $this->configFactory->get('icms_mcp.catalog_options')->get('enforced'),
      ),
      // Source text classes the project spells another way in its own text
      // format: a source's lead paragraph → the format's lead style.
      'textClasses' => self::textClassesFromConfig(
        $this->configFactory->get('icms_mcp.catalog_options')->get('textClasses'),
      ),
      'nodeTypes' => $indexes['nodeTypes'],
      'paragraphTypes' => $indexes['paragraphTypes'],
      'mediaTypes' => $indexes['mediaTypes'],
      'allowedParagraphBundles' => $allowed,
      'allowedParagraphBundlesByNodeType' => $allowedByNodeType,
    ];
    $manifest['catalogHash'] = $this->stableHash($manifest);
    return $manifest;
  }

  /** Return resolved contracts for selected bundles, including child bundles. */
  public function buildComponentContracts(string $entityType, array $bundles, bool $includeChildren = TRUE): array {
    if (!in_array($entityType, ['node', 'paragraph', 'media'], TRUE) || !$this->entityTypeManager->hasDefinition($entityType)) {
      throw new \InvalidArgumentException("Unsupported entity type '{$entityType}'.");
    }
    $known = $this->bundleInfo->getBundleInfo($entityType);
    $queue = array_values(array_unique(array_filter(array_map('strval', $bundles))));
    $components = [];
    while ($queue) {
      $bundle = array_shift($queue);
      if (isset($components[$bundle]) || !isset($known[$bundle])) {
        continue;
      }
      $fields = $this->configuredFields($entityType, $bundle);
      $baseFields = $entityType === 'node' ? $this->baseNodeFields($bundle) : [];
      $editorial = $this->descriptions()[$entityType][$bundle] ?? [];
      $resolved = [];
      foreach ($fields as $name => $definition) {
        $resolved[$name] = $this->describeField($definition);
      }
      foreach ($baseFields as $name => $definition) {
        $resolved[$name] = $this->describeField($definition) + ['baseField' => TRUE];
      }
      $components[$bundle] = [
        'id' => $bundle,
        'label' => (string) ($known[$bundle]['label'] ?? $bundle),
        'description' => (string) ($editorial['summary'] ?? ''),
        'guidance' => self::guidanceFromEditorial($editorial),
        'sourcePatterns' => self::sourcePatternsFromEditorial($editorial),
        'sourceRegions' => self::sourceRegionsFromEditorial($editorial),
        'sideBox' => self::sideBoxFromEditorial($editorial),
        'sourceRowClasses' => self::sourceRowClassesFromEditorial($editorial),
        'standsInFor' => self::standsInForFromEditorial($editorial),
        'capabilities' => $this->capabilities($fields, $editorial),
        'fields' => $resolved,
        'childBundles' => $this->childBundles($fields),
      ];
      if ($includeChildren && $entityType === 'paragraph') {
        foreach ($components[$bundle]['childBundles'] as $children) {
          foreach ($children as $child) {
            if (!isset($components[$child])) {
              $queue[] = $child;
            }
          }
        }
      }
    }
    ksort($components);
    return [
      'status' => 'ok',
      'format' => 'icms-component-contract-v2',
      'entityType' => $entityType,
      'components' => $components,
    ];
  }

  /**
   * Whether this site can keep a paragraph tree per language.
   *
   * `icms_core_logic` (ICMS-768, not in a release yet) adds the node base field
   * `icms_detached_content`; a page flagged with it stops mirroring the
   * original's paragraphs into its translations. `supported` says the flag
   * exists; whether a given bundle can USE it is `paragraphsFieldTranslatable`
   * on that bundle (the field must be translatable, a per-project config
   * decision).
   */
  private function detachedContent(): array {
    $flag = self::DETACHED_CONTENT_FLAG;
    $supported = $this->entityTypeManager->hasDefinition('node')
      && $this->moduleHandler->moduleExists('icms_core_logic')
      && isset($this->fieldManager->getBaseFieldDefinitions('node')[$flag]);
    return [
      'supported' => $supported,
      'flagField' => $flag,
    ];
  }

  /**
   * The node base fields a migration may write, as a mapping target list.
   *
   * `configuredFields()` keeps configurable fields only, so `created` and
   * `sticky` never reached the node-field gate although the import sets any
   * field the node has. The scheduler pair is present only when that module
   * provides it — this is what tells the engine, whose static fallback list
   * cannot know. `status`, `uid`, `title` and `langcode` stay out: the pivot
   * sets them itself.
   */
  private function baseNodeFields(string $bundle): array {
    $definitions = $this->fieldManager->getFieldDefinitions('node', $bundle);
    // `icms_detached_content` (ICMS detached content) is listed when the site has it, so
    // the import can flag a page whose translations own their paragraphs.
    $names = ['created', 'changed', 'promote', 'sticky', 'publish_on', 'unpublish_on', self::DETACHED_CONTENT_FLAG];
    $fields = [];
    foreach ($names as $name) {
      if (isset($definitions[$name]) && !($definitions[$name]->getFieldStorageDefinition() instanceof FieldStorageConfigInterface)) {
        $fields[$name] = $definitions[$name];
      }
    }
    return $fields;
  }

  private function configuredFields(string $entityType, string $bundle): array {
    return array_filter(
      $this->fieldManager->getFieldDefinitions($entityType, $bundle),
      fn(FieldDefinitionInterface $definition): bool => $definition->getFieldStorageDefinition() instanceof FieldStorageConfigInterface,
    );
  }

  private function storageDefinition(FieldDefinitionInterface $definition): array {
    $storage = $definition->getFieldStorageDefinition();
    $maxLength = $definition->getSetting('max_length');
    // Drupal types the two node stamps `created`/`changed`; for a mapping
    // they are timestamps like any other, and the engine's type table stays small.
    $fieldType = in_array($definition->getType(), ['created', 'changed'], TRUE) ? 'timestamp' : $definition->getType();
    return array_filter([
      'fieldName' => $definition->getName(),
      'fieldType' => $fieldType,
      'baseField' => $storage instanceof FieldStorageConfigInterface ? NULL : TRUE,
      'cardinality' => $storage->getCardinality(),
      'targetType' => $definition->getSetting('target_type') ?: NULL,
      'maxLength' => is_numeric($maxLength) && (int) $maxLength > 0 ? (int) $maxLength : NULL,
    ], fn(mixed $value): bool => $value !== NULL);
  }

  private function describeField(FieldDefinitionInterface $definition): array {
    $data = $this->storageDefinition($definition) + [
      'label' => (string) $definition->getLabel(),
      // The editor-facing help text: what the field is FOR. The node-field
      // mapping gate shows it beside the label so a reviewer picking a target
      // for an unfamiliar source field has more than a machine name to go on.
      'description' => trim(strip_tags((string) $definition->getDescription())),
      'required' => $definition->isRequired(),
      // The symmetric translation model needs the fields INSIDE the paragraph
      // types translatable, or a matched language still degrades to node scalar
      // fields. Without this flag that checklist item has no closing test.
      'translatable' => $definition->isTranslatable(),
    ];
    $handler = $definition->getSetting('handler_settings') ?? [];
    $targets = array_keys($handler['target_bundles'] ?? []);
    if ($targets) {
      $data['targetBundles'] = array_values($targets);
    }
    $allowedFormats = $definition->getSetting('allowed_formats') ?? [];
    if ($allowedFormats) {
      $data['allowedFormats'] = array_values($allowedFormats);
    }
    // A list field's stored values (`all`, `latest`, …): a client writes one
    // of these or the save fails. A project may add values the base install
    // lacks, so the client reads them here instead of assuming.
    if (str_starts_with((string) $definition->getType(), 'list_')) {
      $allowedValues = $definition->getFieldStorageDefinition()->getSetting('allowed_values') ?? [];
      if (is_array($allowedValues) && $allowedValues) {
        $data['allowedValues'] = array_map('strval', array_keys($allowedValues));
      }
    }
    $propertyMaxLengths = $this->propertyMaxLengths($definition);
    if ($propertyMaxLengths) {
      $data['propertyMaxLengths'] = $propertyMaxLengths;
    }
    if ($data['description'] === '') {
      unset($data['description']);
    }
    return $data;
  }

  /** Return per-property string limits exposed by Drupal typed data. */
  private function propertyMaxLengths(FieldDefinitionInterface $definition): array {
    $limits = [];
    foreach ($definition->getItemDefinition()->getPropertyDefinitions() as $name => $property) {
      foreach ($property->getConstraints() as $constraint => $options) {
        if ($constraint !== 'Length' || !is_array($options) || empty($options['max'])) {
          continue;
        }
        $limits[(string) $name] = (int) $options['max'];
      }
    }
    // Core's media thumbnail/image schema uses these database limits even on
    // installations where typed-data constraints do not expose them.
    if ($definition->getType() === 'image') {
      $limits += ['alt' => 512, 'title' => 1024];
    }
    ksort($limits);
    return $limits;
  }

  private function childBundles(array $fields): array {
    $children = [];
    foreach ($fields as $name => $definition) {
      if ($definition->getType() === 'entity_reference_revisions' && $definition->getSetting('target_type') === 'paragraph') {
        $children[$name] = array_keys($definition->getSetting('handler_settings')['target_bundles'] ?? []);
      }
    }
    return $children;
  }

  /**
   * The editorial guidance lists of a description entry.
   */
  public static function guidanceFromEditorial(array $editorial): array {
    $list = static fn(string $key): array => array_values(array_filter(
      array_map(static fn($item): string => trim((string) $item), (array) ($editorial[$key] ?? [])),
      static fn(string $item): bool => $item !== '',
    ));
    return [
      'useWhen' => $list('useWhen'),
      'avoidWhen' => $list('avoidWhen'),
      'similarTo' => $list('similarTo'),
    ];
  }

  /**
   * Source component names a bundle declares itself the home for.
   *
   * `sourcePatterns: [slider, animatedslider]` on a description entry is the
   * project's own migration recipe: the content migrator maps a source
   * section built from one of these components to this bundle before any
   * rule of its own. Names are the source system's component machine names
   * (a PageDesigner pattern, a crawl adapter's component tag), lower-cased and
   * de-duplicated; prose hints stay in `useWhen` / `avoidWhen`.
   */
  public static function sourcePatternsFromEditorial(array $editorial): array {
    $patterns = [];
    foreach ((array) ($editorial['sourcePatterns'] ?? []) as $item) {
      $name = mb_strtolower(trim((string) $item));
      if ($name !== '' && !in_array($name, $patterns, TRUE)) {
        $patterns[] = $name;
      }
    }
    return $patterns;
  }

  /**
   * Node fields a node type's page shows itself, outside the paragraphs.
   *
   * `pageFields: [body]` on a node type's description entry says that this
   * project's page template renders that field on the page (a lead above the
   * content). The content migrator then leaves the field's content in the
   * field; without the declaration it assumes the page shows paragraphs only
   * and repeats such content as a paragraph. Field names are trimmed and
   * de-duplicated.
   */
  public static function pageFieldsFromEditorial(array $editorial): array {
    $fields = [];
    foreach ((array) ($editorial['pageFields'] ?? []) as $item) {
      $name = trim((string) $item);
      if ($name !== '' && !in_array($name, $fields, TRUE)) {
        $fields[] = $name;
      }
    }
    return $fields;
  }

  /**
   * Source page regions a bundle declares itself the home for.
   *
   * `sourceRegions: [side]` on a description entry says that content the
   * source laid out in that region of the page (a narrow side column next
   * to the main text: a contact box, related links) belongs in this bundle.
   * The content migrator moves such sections out of the page content into
   * the node's paragraph slot that targets the bundle; without a declaration
   * it leaves them where they were. Region names are lower-cased and
   * de-duplicated; `side` is the one the migrator knows today.
   */
  public static function sourceRegionsFromEditorial(array $editorial): array {
    $regions = [];
    foreach ((array) ($editorial['sourceRegions'] ?? []) as $item) {
      $name = mb_strtolower(trim((string) $item));
      if ($name !== '' && !in_array($name, $regions, TRUE)) {
        $regions[] = $name;
      }
    }
    return $regions;
  }

  /**
   * The side box of a layout that shows body copy with a box beside it.
   *
   * `sideBox: { text: <field> }` on a description entry says that the layout
   * puts a box beside its body text (a contact person with a portrait, a
   * short note) and names the text field that holds the box's words. The
   * content migrator then knows that a source row of main text beside a
   * narrow column of side content fits this layout as ONE component: the
   * main text is the body, the side column's words go in the named field,
   * its picture in the layout's own media field. Without the declaration no
   * layout is treated that way and side content stays a component of its
   * own. An entry without a field name is no declaration.
   */
  public static function sideBoxFromEditorial(array $editorial): array {
    $declared = $editorial['sideBox'] ?? NULL;
    $text = is_array($declared) ? trim((string) ($declared['text'] ?? '')) : '';
    return $text !== '' ? ['text' => $text] : [];
  }

  /**
   * The classes of the source row a layout declares itself the home for.
   *
   * `sourceRowClasses: [band-primary]` on a description entry is for a
   * source row that is a component only by convention: a band of short
   * facts written as a plain text row with a class on it, which no component
   * name tells apart from ordinary text. The content migrator gives a source
   * row carrying ALL the listed classes a section type of its own, named
   * after this layout, and maps it here before any rule of its own. Class
   * names are trimmed and de-duplicated, their case kept.
   */
  public static function sourceRowClassesFromEditorial(array $editorial): array {
    $classes = [];
    foreach ((array) ($editorial['sourceRowClasses'] ?? []) as $item) {
      $name = trim((string) $item);
      if ($name !== '' && !in_array($name, $classes, TRUE)) {
        $classes[] = $name;
      }
    }
    return $classes;
  }

  /**
   * The layouts a layout replaces where they are not allowed.
   *
   * A section type is mapped once for the whole site, and a node type can
   * have a layout of its own for the same thing (a product page's hero).
   * `standsInFor: [icms_layout_hero_image]` on that layout's description
   * entry says so: on a node type that does not allow the mapped layout but
   * allows this one, the content migrator imports the section as this
   * layout instead of falling back to a generic one. Bundle names are
   * trimmed and de-duplicated.
   */
  public static function standsInForFromEditorial(array $editorial): array {
    $bundles = [];
    foreach ((array) ($editorial['standsInFor'] ?? []) as $item) {
      $name = trim((string) $item);
      if ($name !== '' && !in_array($name, $bundles, TRUE)) {
        $bundles[] = $name;
      }
    }
    return $bundles;
  }

  /**
   * Source background pictures the project declares, by file name.
   *
   * A source row can paint a picture behind its text. The migrator reads
   * that as text on a picture (a hero) unless the project says the file is
   * decoration:
   *
   * @code
   * # icms_mcp.catalog_options
   * sourceBackgrounds:
   *   - { file: 'Circles Blue.png', option: bgCircles, value: true }
   *   - { file: 'World map.png' }
   * @endcode
   *
   * With `option` / `value` the target draws the decoration itself: the row
   * stays what it is without the picture and gets that option. Without them
   * the picture is left out. `file` is the file name alone, compared without
   * case; an entry without a file name is dropped, and the first entry for a
   * file wins.
   *
   * @return array<int, array{file: string, option?: string, value?: mixed}>
   */
  public static function sourceBackgroundsFromConfig(mixed $declared): array {
    $backgrounds = [];
    foreach (is_array($declared) ? $declared : [] as $item) {
      if (!is_array($item)) {
        continue;
      }
      $file = mb_strtolower(trim(basename(str_replace('\\', '/', (string) ($item['file'] ?? '')))));
      if ($file === '' || isset($backgrounds[$file])) {
        continue;
      }
      $entry = ['file' => $file];
      $option = trim((string) ($item['option'] ?? ''));
      if ($option !== '' && array_key_exists('value', $item) && $item['value'] !== NULL) {
        $entry['option'] = $option;
        $entry['value'] = $item['value'];
      }
      $backgrounds[$file] = $entry;
    }
    ksort($backgrounds);
    return array_values($backgrounds);
  }

  /**
   * Option and field values the project enforces on migrated components.
   *
   * A project rule, not a migration guess: the importer writes these last,
   * over the proposal, a reviewer's choice and a replayed recipe.
   *
   * @code
   * # icms_mcp.catalog_options
   * enforced:
   *   - { bundle: icms_layout_text_media, option: imageFormat, value: auto }
   *   - { bundle: project_layout_hero_slider, option: colorMode, value: dark }
   *   - { bundle: '*', field: field_icms_title_style, value: heading-1 }
   *   - { bundle: icms_layout_teasers, option: teaserVariant, value: text, node_type: icms_product, when: no-picture }
   *   - { bundle: icms_layout_cards, option: cardVariant, value: fact, text_longer_than: 130 }
   *   - { bundle: project_layout_listing, field: field_project_list, value: 'Related news', source_block: ['view:news:related'] }
   * @endcode
   *
   * `bundle: '*'` applies to every bundle that has the option or field. An
   * entry needs a bundle, exactly one of `option` / `field`, and a value;
   * anything else is dropped. `node_type` limits the entry to pages of that
   * content type; `when` to components whose source section has a picture
   * (`picture`) or none (`no-picture`); an unknown `when` drops the entry.
   * `text_longer_than` limits it to components where a paragraph of an
   * item's text is longer than that many characters (a theme that cuts item
   * text after a few lines); a limit that is not a positive whole number
   * drops the entry. `source_block` (one name or a list) limits it to
   * components whose source section places one of these blocks:
   * `block:<block id>`, `view:<view id>` or `view:<view id>:<display id>`;
   * a name of another form drops the entry. A later entry for the same
   * bundle, name, node type and conditions replaces an earlier one.
   *
   * @return array<int, array{bundle: string, option?: string, field?: string, value: mixed, nodeType?: string, when?: string, textLongerThan?: int, sourceBlock?: string[]}>
   */
  public static function enforcedFromConfig(mixed $declared): array {
    $enforced = [];
    foreach (is_array($declared) ? $declared : [] as $item) {
      if (!is_array($item) || !array_key_exists('value', $item) || $item['value'] === NULL || $item['value'] === '') {
        continue;
      }
      $bundle = trim((string) ($item['bundle'] ?? ''));
      $option = trim((string) ($item['option'] ?? ''));
      $field = trim((string) ($item['field'] ?? ''));
      $node_type = trim((string) ($item['node_type'] ?? ''));
      $when = trim((string) ($item['when'] ?? ''));
      if ($bundle === '' || ($option === '') === ($field === '') || !in_array($when, ['', 'picture', 'no-picture'], TRUE)) {
        continue;
      }
      $longer_than = $item['text_longer_than'] ?? NULL;
      if ($longer_than !== NULL && $longer_than !== '') {
        if (is_bool($longer_than) || !ctype_digit(trim((string) $longer_than)) || (int) $longer_than <= 0) {
          continue;
        }
        $longer_than = (int) $longer_than;
      }
      else {
        $longer_than = 0;
      }
      $source_block = self::sourceBlockNames($item['source_block'] ?? NULL);
      if ($source_block === NULL) {
        continue;
      }
      $kind = $option !== '' ? 'option' : 'field';
      $name = $option !== '' ? $option : $field;
      $entry = ['bundle' => $bundle, $kind => $name, 'value' => $item['value']];
      if ($node_type !== '') {
        $entry['nodeType'] = $node_type;
      }
      if ($when !== '') {
        $entry['when'] = $when;
      }
      if ($longer_than > 0) {
        $entry['textLongerThan'] = $longer_than;
      }
      if ($source_block) {
        $entry['sourceBlock'] = $source_block;
      }
      $blocks = implode(',', $source_block);
      $enforced["$bundle|$kind|$name|$node_type|$when|$longer_than|$blocks"] = $entry;
    }
    ksort($enforced);
    return array_values($enforced);
  }

  /**
   * The source blocks an enforced entry is limited to, lowercased and sorted.
   *
   * @return string[]|null
   *   An empty list without a limit; NULL when a name is neither
   *   `block:<id>` nor `view:<id>[:<display>]`.
   */
  protected static function sourceBlockNames(mixed $declared): ?array {
    if ($declared === NULL || $declared === '' || $declared === []) {
      return [];
    }
    $items = is_string($declared) ? [$declared] : (is_array($declared) ? $declared : NULL);
    if ($items === NULL) {
      return NULL;
    }
    $names = [];
    foreach ($items as $item) {
      $name = mb_strtolower(trim(is_scalar($item) ? (string) $item : ''));
      if ($name === '') {
        continue;
      }
      if (!preg_match('/^(block:[a-z0-9_]+|view:[a-z0-9_]+(:[a-z0-9_]+)?)$/', $name)) {
        return NULL;
      }
      $names[$name] = $name;
    }
    if (!$names) {
      return NULL;
    }
    ksort($names);
    return array_values($names);
  }

  /**
   * The project's text class map, from `icms_mcp.catalog_options`.
   *
   * @code
   * # icms_mcp.catalog_options
   * textClasses:
   *   - { from: p.lead, to: 'p.text-lead > span.text-primary' }
   * @endcode
   *
   * `from` is one source element with one class (`tag.class`); `to` the
   * markup the migration writes instead, outer to inner, each step a tag
   * with any number of classes. The element takes the first step's tag and
   * classes; each further step wraps its content. An entry with another
   * shape is dropped; a later entry for the same `from` replaces an earlier
   * one.
   *
   * @return array<int, array{from: string, to: string}>
   */
  public static function textClassesFromConfig(mixed $declared): array {
    $step = '/^[a-z][a-z0-9]*(\.[A-Za-z0-9_-]+)*$/';
    $entries = [];
    foreach (is_array($declared) ? $declared : [] as $item) {
      if (!is_array($item)) {
        continue;
      }
      $from = trim((string) ($item['from'] ?? ''));
      $steps = array_map('trim', explode('>', (string) ($item['to'] ?? '')));
      if (!preg_match('/^[a-z][a-z0-9]*\.[A-Za-z0-9_-]+$/', $from)) {
        continue;
      }
      foreach ($steps as $one) {
        if (!preg_match($step, $one)) {
          continue 2;
        }
      }
      $entries[$from] = ['from' => $from, 'to' => implode(' > ', $steps)];
    }
    ksort($entries);
    return array_values($entries);
  }

  /**
   * File extensions a media bundle's source field accepts, sorted.
   *
   * @return string[]
   */
  private function mediaFileExtensions(string $bundle): array {
    /** @var \Drupal\media\MediaTypeInterface|null $mediaType */
    $mediaType = $this->entityTypeManager->getStorage('media_type')->load($bundle);
    $definition = $mediaType?->getSource()->getSourceFieldDefinition($mediaType);
    return self::fileExtensionsFromSetting($definition?->getSetting('file_extensions'));
  }

  /**
   * A field's `file_extensions` setting ("png gif jpg") as a sorted list.
   *
   * @return string[]
   */
  public static function fileExtensionsFromSetting(mixed $setting): array {
    $extensions = array_values(array_unique(array_filter(
      preg_split('/[\s,]+/', strtolower(is_string($setting) ? $setting : '')) ?: [],
    )));
    sort($extensions);
    return $extensions;
  }

  private function capabilities(array $fields, array $editorial): array {
    $names = array_keys($fields);
    $mediaTargets = [];
    $children = $this->childBundles($fields);
    foreach ($fields as $definition) {
      if ($definition->getSetting('target_type') === 'media') {
        $mediaTargets = array_merge($mediaTargets, array_keys($definition->getSetting('handler_settings')['target_bundles'] ?? []));
      }
    }
    return [
      'hasTitle' => in_array('field_icms_title', $names, TRUE),
      'hasText' => in_array('field_icms_text', $names, TRUE) || in_array('field_icms_text_plain', $names, TRUE),
      'hasMedia' => (bool) $mediaTargets,
      'supportsSvg' => in_array('icon', $mediaTargets, TRUE) || (bool) array_filter($children, fn(array $bundles): bool => in_array('icms_icon_text_element', $bundles, TRUE) || in_array('icms_card_element', $bundles, TRUE)),
      'isCollection' => (bool) $children || (($editorial['minItems'] ?? 0) >= 2),
      'minItems' => (int) ($editorial['minItems'] ?? 0),
      'mediaBundles' => array_values(array_unique($mediaTargets)),
    ];
  }

  /**
   * A bundle's options from the blökkli schema, in catalog shape; NULL = no schema.
   *
   * `{name: {type, default, values, label}}`. `values` is what the migration
   * normalises against: the radio/checkbox keys, `[true, false]` for a
   * checkbox, the integer range for a number. NULL only when the site has no
   * readable schema at all; a bundle the schema does not list has no options
   * (`[]`), exactly as blökkli offers none on it.
   */
  public function optionDefinitionsForBundle(string $bundle): ?array {
    return $this->schemaOptions($bundle);
  }

  /**
   * A layout's option definitions, those of ICMS apart from the project's.
   *
   * @return array{icms: array, project: array, icmsLook: array<string, string>}
   *   `icmsLook` holds the values of project options that show the layout as
   *   ICMS ships it, as blökkli stores them.
   */
  public function optionDefinitionsByOrigin(string $bundle): array {
    $this->icmsOptionsCache ??= $this->resource('icms-options.yml')['layouts'] ?? [];
    $split = self::splitByOrigin($this->schemaOptions($bundle) ?? [], $this->icmsOptionsCache[$bundle] ?? NULL);
    $split['icmsLook'] = self::icmsLook($split['project'], $this->options(), $bundle);
    return $split;
  }

  /**
   * Split option definitions into those of ICMS and those a project added.
   *
   * A value the project added to an option of ICMS makes that option show up
   * on both sides, each with its own values.
   *
   * @param array $definitions
   *   The definitions, as definitionsFromSchema() returns them.
   * @param array<string, string[]>|null $icms
   *   The values ICMS ships per option, an empty list for an option without a
   *   list of values; NULL for a layout ICMS does not ship.
   *
   * @return array{icms: array, project: array}
   *   The definitions of each side. All are on the ICMS side without a list to
   *   compare with.
   */
  public static function splitByOrigin(array $definitions, ?array $icms): array {
    $split = ['icms' => [], 'project' => []];
    foreach ($definitions as $name => $definition) {
      if ($icms === NULL) {
        $split['icms'][$name] = $definition;
        continue;
      }
      if (!array_key_exists($name, $icms)) {
        $split['project'][$name] = $definition;
        continue;
      }
      $shipped = array_map(strval(...), $icms[$name] ?: []);
      $values = $definition['values'] ?? [];
      $added = $shipped === [] ? [] : array_values(array_filter($values, static fn (mixed $value): bool => !in_array(self::optionValueKey($value), $shipped, TRUE)));
      $split['icms'][$name] = ['values' => array_values(array_diff($values, $added))] + $definition;
      if ($added !== []) {
        $split['project'][$name] = ['values' => $added] + $definition;
      }
    }
    return $split;
  }

  /**
   * The declared `icmsValue` of project options a bundle has.
   *
   * A project option may default to a look of the project. `icmsValue` in
   * `icms_mcp.catalog_options` (option-wide, or for one bundle) names the value
   * that shows the layout as ICMS ships it.
   */
  public static function icmsLook(array $definitions, array $options, string $bundle): array {
    $look = [];
    foreach ($definitions as $name => $definition) {
      $value = $options[$name]['bundles'][$bundle]['icmsValue'] ?? $options[$name]['icmsValue'] ?? NULL;
      if ($value !== NULL && in_array(self::optionValueKey($value), array_map(self::optionValueKey(...), $definition['values'] ?? []), TRUE)) {
        $look[(string) $name] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
      }
    }
    return $look;
  }

  private function schemaOptions(string $bundle): ?array {
    $schema = $this->schema();
    if ($schema === NULL) {
      return NULL;
    }
    $block = $schema[$bundle] ?? [];
    return self::definitionsFromSchema(is_array($block) ? $block : []);
  }

  /**
   * The whole blökkli schema, keyed by bundle; NULL when the site has none.
   *
   * Read here rather than through the blökkli helper, for two reasons. The
   * helper answers `[]` both for "this bundle has no options" and for "the
   * schema file could not be read", and the second case must fall back to
   * the packaged option list instead of advertising a target without any
   * option. And the helper opens the configured path as it is written: a
   * relative `schema_file` then only resolves when the working directory is
   * the docroot, which holds for a web request and not for every CLI call.
   */
  private function schema(): ?array {
    if ($this->schemaCache === NULL) {
      $this->schemaCache = FALSE;
      if ($this->schemaHelper !== NULL) {
        $configured = (string) ($this->configFactory->get('paragraphs_blokkli.settings')->get('schema_file') ?? '');
        $path = self::resolveSchemaPath($configured, [getcwd() ?: '', defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '']);
        if ($path !== NULL) {
          try {
            $decoded = json_decode((string) file_get_contents($path), TRUE);
          }
          catch (\Throwable) {
            $decoded = NULL;
          }
          if (is_array($decoded) && $decoded !== []) {
            $this->schemaCache = $decoded;
          }
        }
      }
    }
    return $this->schemaCache === FALSE ? NULL : $this->schemaCache;
  }

  /**
   * The readable file a configured `schema_file` points at, or NULL.
   *
   * An absolute path is taken as it is; a relative one is tried against each
   * base directory in turn.
   *
   * @param string $configured
   *   The `paragraphs_blokkli.settings: schema_file` value.
   * @param string[] $bases
   *   Directories a relative path may be relative to.
   */
  public static function resolveSchemaPath(string $configured, array $bases): ?string {
    $configured = trim($configured);
    if ($configured === '') {
      return NULL;
    }
    $candidates = [$configured];
    if (!str_starts_with($configured, '/')) {
      $candidates = [];
      foreach ($bases as $base) {
        if ($base !== '') {
          $candidates[] = rtrim($base, '/') . '/' . $configured;
        }
      }
    }
    foreach ($candidates as $candidate) {
      if (is_file($candidate) && is_readable($candidate)) {
        return $candidate;
      }
    }
    return NULL;
  }

  /**
   * Convert one bundle's blökkli schema block to catalog option definitions.
   *
   * `values` are the keys the import accepts. `valueLabels` are the words an
   * editor sees for them in blökkli ("Spotlight"), `displayAs` and `group`
   * how the editor presents the option: a reviewer picking a value reads the
   * label, never the key.
   */
  public static function definitionsFromSchema(array $schema): array {
    $definitions = [];
    foreach ($schema as $name => $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $type = (string) ($spec['type'] ?? 'radios');
      $values = [];
      $labels = [];
      if (isset($spec['options']) && is_array($spec['options'])) {
        $values = array_map('strval', array_keys($spec['options']));
        foreach ($spec['options'] as $value => $option) {
          $label = is_array($option) ? trim((string) ($option['label'] ?? '')) : (is_string($option) ? trim($option) : '');
          if ($label !== '') {
            $labels[(string) $value] = $label;
          }
        }
      }
      elseif ($type === 'checkbox') {
        $values = [TRUE, FALSE];
      }
      elseif ($type === 'number' && isset($spec['min'], $spec['max'])) {
        $values = range((int) $spec['min'], (int) $spec['max']);
      }
      $definition = [
        'type' => $type,
        'default' => $spec['default'] ?? NULL,
        'values' => array_values($values),
        'label' => (string) ($spec['label'] ?? $name),
      ];
      if ($labels !== []) {
        $definition['valueLabels'] = $labels;
      }
      foreach (['displayAs', 'group'] as $key) {
        if (isset($spec[$key]) && is_string($spec[$key]) && $spec[$key] !== '') {
          $definition[$key] = $spec[$key];
        }
      }
      $definitions[(string) $name] = $definition;
    }
    ksort($definitions);
    return $definitions;
  }

  /**
   * Add the declared `description` and per-value `effects` to a bundle's options.
   *
   * `$options` is the merged option list (packaged yml, then the project's
   * `icms_mcp.catalog_options`, then the alter hook), one entry per option:
   *
   * @code
   * teaserVariant:
   *   description: "How each teaser is laid out."
   *   effects:
   *     spotlight: "Image fills the card, title on top of it."
   *   bundles:
   *     example_layout_teasers:
   *       description: "…"
   *       effects: { spotlight: "…" }
   * @endcode
   *
   * A bundle entry wins over the option-wide one, value by value: the same
   * option can lay a card out differently than a teaser. An effect for a
   * value the bundle does not offer is left out.
   */
  public static function withOptionEffects(array $definitions, array $options, string $bundle): array {
    foreach ($definitions as $name => $definition) {
      $declared = is_array($options[$name] ?? NULL) ? $options[$name] : [];
      $specific = is_array($declared['bundles'][$bundle] ?? NULL) ? $declared['bundles'][$bundle] : [];
      $description = trim((string) ($specific['description'] ?? $declared['description'] ?? ''));
      if ($description !== '') {
        $definitions[$name]['description'] = $description;
      }
      $effects = [];
      foreach ([$declared['effects'] ?? [], $specific['effects'] ?? []] as $source) {
        foreach (is_array($source) ? $source : [] as $value => $text) {
          $text = is_string($text) ? trim($text) : '';
          if ($text !== '') {
            $effects[self::optionValueKey($value)] = $text;
          }
        }
      }
      $offered = array_map(self::optionValueKey(...), $definition['values'] ?? []);
      if ($offered !== []) {
        $effects = array_intersect_key($effects, array_flip($offered));
      }
      if ($effects !== []) {
        ksort($effects);
        $definitions[$name]['effects'] = $effects;
      }
    }
    return $definitions;
  }

  /**
   * The one-line editorial summary of a bundle, empty when none is declared.
   */
  public function bundleSummary(string $entityType, string $bundle): string {
    return trim((string) ($this->descriptions()[$entityType][$bundle]['summary'] ?? ''));
  }

  /**
   * An option value as the string key effects and labels are filed under.
   */
  public static function optionValueKey(mixed $value): string {
    if (is_bool($value)) {
      return $value ? 'true' : 'false';
    }
    return (string) $value;
  }

  private function descriptions(): array {
    if ($this->descriptionCache !== NULL) {
      return $this->descriptionCache;
    }
    $descriptions = $this->resource('component-descriptions.yml')['descriptions'] ?? [];
    $overrides = $this->configFactory->get('icms_mcp.catalog_descriptions')->get('descriptions') ?? [];
    $descriptions = array_replace_recursive($descriptions, is_array($overrides) ? $overrides : []);
    $this->moduleHandler->alter('icms_mcp_catalog_descriptions', $descriptions);
    return $this->descriptionCache = $descriptions;
  }

  private function options(): array {
    $options = $this->resource('blokkli-options.yml')['options'] ?? [];
    $overrides = $this->configFactory->get('icms_mcp.catalog_options')->get('options') ?? [];
    $options = array_replace_recursive($options, is_array($overrides) ? $overrides : []);
    $this->moduleHandler->alter('icms_mcp_catalog_options', $options);
    return $options;
  }

  private function resource(string $filename): array {
    $path = $this->moduleExtensionList->getPath('icms_mcp') . '/resources/' . $filename;
    return is_file($path) ? (Yaml::parseFile($path) ?? []) : [];
  }

  private function stableHash(array $value): string {
    $sort = function (&$item) use (&$sort): void {
      if (!is_array($item)) return;
      foreach ($item as &$child) $sort($child);
      if (!array_is_list($item)) ksort($item);
    };
    $copy = $value;
    $sort($copy);
    return hash('sha256', json_encode($copy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
  }

}
