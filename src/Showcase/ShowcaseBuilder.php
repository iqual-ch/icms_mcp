<?php

declare(strict_types=1);

namespace Drupal\icms_mcp\Showcase;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\icms_mcp\Catalog\IcmsCatalogBuilder;
use Drupal\icms_mcp\Catalog\LayoutExampleIndex;
use Drupal\icms_mcp\Service\IcmsMcpOperations;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;

/**
 * Builds the component showcase `get_icms_layout_examples` reads.
 *
 * One page per layout bundle the page type allows, one section per option
 * value, filled with sample text and sample images,
 * linked in the menu below the root declared in `icms_mcp.catalog_examples`,
 * in one sub-menu for the site's own layouts and one for those of ICMS. The
 * options a project added to an ICMS layout get a page with the former.
 * Layouts that list or reference content get a few sample nodes per content
 * type, so a listing shows something before any real content exists.
 *
 * Everything written here is marked and can be removed again:
 *
 * - nodes (showcase pages and sample content) carry a source key that starts
 *   with `https://icms-showcase.invalid/`; `.invalid` is reserved (RFC 2606),
 *   so no migrated page can ever carry it;
 * - sample media, their files and the menu links have uuids derived from
 *   their name, so a second run finds them instead of creating twins.
 *
 * The root page, when it was created here, lists the pages with links.
 *
 * Pages are written through `import_pivot`, the same path a migration takes,
 * so the showcase proves that path too. A page whose content did not change
 * is left alone: its paragraph ids, and with them the index hash, stay stable
 * across runs.
 */
final class ShowcaseBuilder {

  /**
   * Host of the source URL every showcase node is written with.
   */
  public const SOURCE_HOST = 'icms-showcase.invalid';

  /**
   * Top-level bundles that hold no content of their own to show.
   */
  private const SKIPPED_BUNDLES = ['blokkli_fragment', 'from_library'];

  private const IMAGE_COUNT = 3;

  private const PAGE_BUNDLE = 'icms_page';

  /**
   * The layout that labels a section of a layout without a text of its own.
   */
  private const LABEL_BUNDLE = 'icms_layout_text';

  /**
   * The video a sample remote video points at (Big Buck Bunny, CC BY 3.0).
   */
  private const REMOTE_VIDEO = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ';

  /**
   * The sample video file, drawn once and shipped with the module.
   */
  private const VIDEO_FILE = 'resources/showcase/sample-video.mp4';

  /**
   * The page a sample embed frames.
   */
  private const EMBED_PAGE = '<body style="margin:0;display:grid;place-items:center;height:100vh;font:20px sans-serif;background:#184e77;color:#fff">Sample embed</body>';

  private const SAMPLE_COUNT = 3;

  /**
   * Start of the layout bundles that come with ICMS; all others are the site's.
   */
  private const PRODUCT_PREFIXES = ['icms_', 'blokkli_'];

  /**
   * Sample image media ids, once resolved.
   *
   * @var int[]|null
   */
  private ?array $images = NULL;

  /**
   * Sample document and icon media ids per media bundle.
   *
   * @var array<string, int[]>
   */
  private array $files = [];

  /**
   * Published nodes to list or reference, per node bundle.
   *
   * @var array<string, int[]>
   */
  private array $nodes = [];

  /**
   * First term per vocabulary, for required term references.
   *
   * @var array<string, int|null>
   */
  private array $terms = [];

  /**
   * The language the showcase is written in.
   */
  private string $langcode = '';

  /**
   * @var string[]
   */
  private array $warnings = [];

  /**
   * The photo media bundle: NULL = not looked up, '' = the site has none.
   */
  private ?string $imageBundle = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityTypeBundleInfoInterface $bundleInfo,
    private readonly EntityFieldManagerInterface $fieldManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StateInterface $state,
    private readonly FileSystemInterface $fileSystem,
    private readonly LanguageManagerInterface $languageManager,
    private readonly IcmsMcpOperations $operations,
    private readonly IcmsCatalogBuilder $catalogBuilder,
    private readonly LayoutExampleIndex $exampleIndex,
    private readonly ?MenuLinkManagerInterface $menuLinkManager = NULL,
  ) {}

  /**
   * Build or refresh the showcase.
   *
   * @param array $options
   *   - `bundles` (string[]): only these layout bundles (default: all);
   *   - `samples` (bool): create three published sample nodes per content
   *     type (default TRUE);
   *   - `force` (bool): rewrite pages whose content did not change;
   *   - `menu` (string): menu for a root link that does not exist yet.
   */
  public function build(array $options = []): array {
    $this->warnings = [];
    // What an earlier build on this instance looked up may have changed since.
    $this->images = NULL;
    $this->files = [];
    $this->terms = [];
    $only = array_values(array_filter(array_map('strval', $options['bundles'] ?? [])));
    $force = !empty($options['force']);
    $config = $this->configFactory->get('icms_mcp.catalog_examples');
    $layoutsField = $this->layoutsField();

    $root = $this->exampleIndex->rootNode();
    $pageBundle = $root?->bundle() ?? $this->pageBundle($layoutsField);
    if ($pageBundle === NULL) {
      return ['status' => 'error', 'error' => "No content type has the layouts field '{$layoutsField}'."];
    }
    $langcode = trim((string) ($config->get('langcode') ?? ''))
      ?: ($root?->language()->getId() ?? $this->languageManager->getDefaultLanguage()->getId());
    $this->langcode = $langcode;

    $samples = ($options['samples'] ?? TRUE) ? $this->sampleNodes($langcode, $layoutsField, $force) : [];
    $this->collectNodes();

    $rootCreated = FALSE;
    if ($root === NULL) {
      $result = $this->import('root', $pageBundle, ['title' => 'Showcase', 'langcode' => $langcode, 'status' => TRUE], [], '/showcase', $force);
      $root = empty($result['nid']) ? NULL : $this->entityTypeManager->getStorage('node')->load($result['nid']);
      if (!$root instanceof NodeInterface) {
        return ['status' => 'error', 'error' => 'The showcase root page could not be created: ' . ($result['error'] ?? $result['reason'] ?? 'unknown reason')];
      }
      $this->configFactory->getEditable('icms_mcp.catalog_examples')->set('root', '/showcase')->save();
      $rootCreated = TRUE;
    }
    $rootAlias = \Drupal::hasService('path_alias.manager')
      ? (string) \Drupal::service('path_alias.manager')->getAliasByPath('/node/' . $root->id(), $langcode)
      : '/node/' . $root->id();
    if (preg_match('#^/node/\d+$#', $rootAlias)) {
      $rootAlias = '/showcase';
    }
    $rootLink = $this->rootMenuLink($root, (string) ($options['menu'] ?? '') ?: (string) ($config->get('menu') ?? ''), $langcode);

    $pages = [];
    $weight = 0;
    $paragraphBundles = $this->bundleInfo->getBundleInfo('paragraph');
    foreach ($this->layoutBundles($pageBundle, $layoutsField) as $bundle) {
      if (($only && !in_array($bundle, $only, TRUE)) || !isset($paragraphBundles[$bundle])) {
        continue;
      }
      $label = (string) ($paragraphBundles[$bundle]['label'] ?? $bundle);
      $definitions = $this->catalogBuilder->optionDefinitionsByOrigin($bundle);
      $sections = self::sections($definitions['icms']);
      // A layout that holds several items looks different with one: a slider
      // has nothing to slide, a row of cards is a single card.
      if ($this->holdsItems($bundle)) {
        array_splice($sections, 1, 0, [['label' => 'Single item', 'options' => [], 'items' => 1]]);
      }
      // What a listing shows is chosen in a field, not in an option: all,
      // the chosen topics, the topics of the page.
      array_splice($sections, 1, 0, array_merge($this->fieldSections($bundle), $this->mediaSections($bundle)));
      foreach ($sections as $index => $section) {
        $sections[$index]['options'] += $definitions['icmsLook'];
      }
      $variants = ['page/' . $bundle => [$sections, $bundle, '']];
      // What the project added to a layout of ICMS is shown with the layouts
      // of the project.
      if ($definitions['project']) {
        $variants['page/' . $bundle . '/project'] = [self::sections($definitions['project']), '', '-project'];
      }
      foreach ($variants as $name => [$sections, $group, $suffix]) {
        $paragraphs = $this->sectionSpecs($bundle, $sections);
        $result = $this->import($name, $pageBundle, $this->sampleTopics('node', $pageBundle, 1) + ['title' => $label, 'langcode' => $langcode, 'status' => TRUE], $paragraphs, rtrim($rootAlias, '/') . '/' . self::slug($bundle) . $suffix, $force);
        $page = ['bundle' => $bundle, 'project' => $suffix !== '', 'sections' => count($sections), 'action' => $result['action'] ?? $result['status'] ?? 'error', 'nid' => $result['nid'] ?? NULL];
        foreach ($result['warnings'] ?? [] as $warning) {
          $this->warnings[] = "{$bundle}: " . (is_array($warning) ? (string) ($warning['message'] ?? json_encode($warning)) : (string) $warning);
        }
        if (empty($result['nid'])) {
          $page['reason'] = (string) ($result['error'] ?? $result['reason'] ?? json_encode($result['issues'] ?? []));
        }
        elseif ($rootLink !== NULL) {
          $this->menuLink($name, $label, 'entity:node/' . $result['nid'], $rootLink['menu'], $this->groupPlugin($group, $rootLink, $langcode), $weight++, $langcode);
        }
        $pages[] = $page;
      }
    }
    $summary = $this->writeSummary($root, $rootAlias, $layoutsField, $langcode, $force);

    return [
      'status' => 'ok',
      'root' => ['nid' => (int) $root->id(), 'path' => $rootAlias, 'created' => $rootCreated, 'summary' => $summary],
      'langcode' => $langcode,
      'pages' => $pages,
      'samples' => $samples,
      'images' => count($this->images ?? []),
      'warnings' => array_values(array_unique($this->warnings)),
    ];
  }

  /**
   * The paragraphs of a showcase page: one layout per section.
   */
  private function sectionSpecs(string $bundle, array $sections): array {
    // A layout without a text of its own (media, a slider) cannot say which
    // value it shows: a short text layout before it does.
    $labelled = !$this->namesItself($bundle) && isset($this->bundleInfo->getBundleInfo('paragraph')[self::LABEL_BUNDLE]) && $bundle !== self::LABEL_BUNDLE;
    $paragraphs = [];
    foreach ($sections as $index => $section) {
      if ($labelled) {
        $paragraphs[] = ['sequence' => count($paragraphs)] + $this->labelSpec($section['label']);
      }
      $spec = $this->paragraphSpec($bundle, $section['label'], $section['options'], 0, $index, $section['items'] ?? NULL, $section['fields'] ?? []);
      $spec['attributes'] = ($section['attributes'] ?? []) + $spec['attributes'];
      $paragraphs[] = ['sequence' => count($paragraphs)] + $spec;
    }
    return $paragraphs;
  }

  /**
   * Link a showcase page another module made in the sub-menu it belongs to.
   *
   * For a module that adds pages after `icms-mcp:showcase`. The name in the
   * page's source key (`page/<name>#<hash>`) decides the sub-menu, as the
   * bundle does for a generated page. A link the page already has directly
   * below the root is moved, one somewhere else is left alone.
   *
   * @param \Drupal\node\NodeInterface $page
   *   The page, saved with a source key of the showcase.
   * @param int $weight
   *   Position in the sub-menu; generated pages count up from 0.
   */
  public function linkPage(NodeInterface $page, int $weight = 100): void {
    $name = LayoutExampleIndex::showcaseBundle($page);
    $root = $this->exampleIndex->rootNode();
    if ($name === NULL || $root === NULL || $this->menuLinkManager === NULL || !$this->entityTypeManager->hasDefinition('menu_link_content')) {
      return;
    }
    $langcode = $page->language()->getId();
    $rootLink = $this->rootMenuLink($root, (string) ($this->configFactory->get('icms_mcp.catalog_examples')->get('menu') ?? ''), $langcode);
    $group = $this->groupPlugin($name, $rootLink, $langcode);
    $uri = 'entity:node/' . $page->id();
    $links = $this->entityTypeManager->getStorage('menu_link_content')->loadByProperties(['link.uri' => $uri, 'menu_name' => $rootLink['menu']]);
    if (!$links) {
      $this->menuLink('page/' . $name, (string) $page->label(), $uri, $rootLink['menu'], $group, $weight, $langcode);
    }
    foreach ($links as $link) {
      if ($link->getParentId() === $rootLink['plugin']) {
        $link->set('parent', $group)->save();
      }
    }
  }

  /**
   * Remove everything build() wrote: pages, sample nodes, images, menu links.
   */
  public function delete(bool $dryRun = FALSE): array {
    $nodeStorage = $this->entityTypeManager->getStorage('node');
    $nids = array_map('intval', array_values($nodeStorage->getQuery()
      ->accessCheck(FALSE)
      ->condition($this->sourceKeyField(), self::keyPrefix(), 'STARTS_WITH')
      ->execute()));

    $links = [];
    if ($nids && $this->entityTypeManager->hasDefinition('menu_link_content')) {
      $links = array_values($this->entityTypeManager->getStorage('menu_link_content')->getQuery()
        ->accessCheck(FALSE)
        ->condition('link.uri', array_map(static fn (int $nid): string => 'entity:node/' . $nid, $nids), 'IN')
        ->execute());
    }
    $groups = $this->entityTypeManager->hasDefinition('menu_link_content')
      ? $this->entityTypeManager->getStorage('menu_link_content')->loadByProperties(['uuid' => [self::uuid('menu:group/project'), self::uuid('menu:group/icms')]])
      : [];
    $media = [];
    $files = [];
    for ($i = 1; $i <= self::IMAGE_COUNT; $i++) {
      foreach (['', 'document:', 'icon:', 'remote-video:', 'video:'] as $kind) {
        if ($this->entityTypeManager->hasDefinition('media')) {
          $media += $this->entityTypeManager->getStorage('media')->loadByProperties(['uuid' => self::uuid('media:' . $kind . $i)]);
        }
        $files += $this->entityTypeManager->getStorage('file')->loadByProperties(['uuid' => self::uuid('file:' . $kind . $i)]);
      }
    }

    $terms = [];
    if ($this->entityTypeManager->hasDefinition('taxonomy_term')) {
      foreach (array_keys($this->bundleInfo->getBundleInfo('taxonomy_term')) as $vocabulary) {
        foreach ([1, 2] as $number) {
          $terms += $this->entityTypeManager->getStorage('taxonomy_term')->loadByProperties(['uuid' => self::uuid("term:{$vocabulary}:{$number}")]);
        }
      }
    }
    $summary = [
      'status' => 'ok',
      'dry_run' => $dryRun,
      'nodes' => count($nids),
      'menu_links' => count($links) + count($groups),
      'media' => count($media),
      'files' => count($files),
      'terms' => count($terms),
      'nids' => $nids,
    ];
    if ($dryRun) {
      return $summary;
    }
    if ($groups) {
      // On their own and first: deleting a link moves its children up, which
      // fails for children deleted in the same call.
      $this->entityTypeManager->getStorage('menu_link_content')->delete($groups);
    }
    if ($links) {
      $storage = $this->entityTypeManager->getStorage('menu_link_content');
      $storage->delete($storage->loadMultiple($links));
    }
    foreach (array_chunk($nids, 50) as $chunk) {
      $nodeStorage->delete($nodeStorage->loadMultiple($chunk));
    }
    if ($media) {
      $this->entityTypeManager->getStorage('media')->delete($media);
    }
    if ($files) {
      $this->entityTypeManager->getStorage('file')->delete($files);
    }
    if ($terms) {
      $this->entityTypeManager->getStorage('taxonomy_term')->delete($terms);
    }
    return $summary;
  }

  /**
   * The sections of one showcase page, from a bundle's option definitions.
   *
   * The first section renders with the defaults. Each further one changes a
   * single option to one of its other values, which is what the effect of
   * that value is read from. An option that only applies while a checkbox of
   * its group is on (the columns of a slider) gets that checkbox switched on
   * with it. The values that change the layout come first, then the colours,
   * then the spacings: a layout is matched on the first, and a person checks
   * the theme on the other two.
   *
   * @return array<int, array{label: string, options: array<string, string>}>
   *   Options are strings, as blökkli stores them.
   */
  public static function sections(array $definitions): array {
    ksort($definitions);
    $sections = [['label' => 'Default', 'options' => []]];
    $colours = [];
    $spacings = [];
    foreach ($definitions as $name => $definition) {
      $name = (string) $name;
      $values = is_array($definition['values'] ?? NULL) ? $definition['values'] : [];
      $group = (string) ($definition['group'] ?? '');
      if ($values === []) {
        continue;
      }
      $spacing = strcasecmp($group, 'Spacing') === 0 || str_starts_with($name, 'spacing');
      $default = self::stored($definition['default'] ?? NULL);
      $label = (string) ($definition['label'] ?? $name);
      $companions = [];
      foreach ($group !== '' ? $definitions : [] as $other => $otherDefinition) {
        if ($other !== $name && (string) ($otherDefinition['group'] ?? '') === $group && ($otherDefinition['type'] ?? '') === 'checkbox') {
          $companions[(string) $other] = '1';
        }
      }
      foreach ($values as $value) {
        $stored = self::stored($value);
        if ($stored === $default || $stored === '') {
          continue;
        }
        $valueLabel = is_bool($value) ? ($value ? 'on' : 'off') : (string) ($definition['valueLabels'][$stored] ?? $stored);
        $section = ['label' => $label . ': ' . $valueLabel, 'options' => [$name => $stored] + $companions];
        if ($spacing) {
          $spacings[] = $section;
        }
        elseif (($definition['displayAs'] ?? '') === 'colors') {
          $colours[] = $section;
        }
        else {
          $sections[] = $section;
        }
      }
    }
    return array_merge($sections, $colours, $spacings);
  }

  /**
   * An option value as blökkli stores it: a string, `1`/`0` for a checkbox.
   */
  private static function stored(mixed $value): string {
    return is_bool($value) ? ($value ? '1' : '0') : (is_scalar($value) ? (string) $value : '');
  }

  /**
   * The source-key prefix of everything the showcase wrote.
   */
  public static function keyPrefix(): string {
    return 'https://' . self::SOURCE_HOST . '/';
  }

  /**
   * A uuid derived from a name: the same name gives the same entity.
   */
  public static function uuid(string $name): string {
    $hash = md5('icms_mcp:showcase:' . $name);
    return sprintf('%s-%s-3%s-8%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), substr($hash, 17, 3), substr($hash, 20, 12));
  }

  /**
   * The path segment of a bundle's page (`icms_layout_text` → `icms-layout-text`).
   */
  public static function slug(string $bundle): string {
    return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($bundle)), '-');
  }

  /**
   * Write one node through import_pivot, unless it is already as planned.
   */
  private function import(string $name, string $bundle, array $attributes, array $paragraphs, string $alias, bool $force): array {
    $import = ['node' => ['type' => $bundle, 'attributes' => $attributes, 'path_alias' => $alias], 'paragraphs' => $paragraphs];
    $key = self::keyPrefix() . $name . '#' . substr(hash('sha256', (string) json_encode($import)), 0, 16);
    if (!$force) {
      $same = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', $bundle)
        ->condition($this->sourceKeyField(), $key)
        ->range(0, 1)
        ->execute();
      if ($same) {
        return ['status' => 'ok', 'action' => 'unchanged', 'nid' => (int) reset($same)];
      }
    }
    return $this->operations->execute('import_pivot', [
      'pivot' => [
        'format' => 'icms-drupal-import-handoff-v1',
        'metadata' => ['idempotence_key' => $key, 'strategy' => 'update', 'review_decision' => 'auto_approve'],
        'drupal_import' => $import,
      ],
    ]);
  }

  /**
   * One paragraph with sample content, as import_pivot takes it.
   */
  private function paragraphSpec(string $bundle, string $title, array $options, int $depth, int $index, ?int $items = NULL, array $fields = []): array {
    $attributes = [];
    foreach ($this->fieldManager->getFieldDefinitions('paragraph', $bundle) as $name => $definition) {
      if ($definition->getFieldStorageDefinition()->isBaseField()) {
        continue;
      }
      $value = $this->sampleValue($definition, $title, $depth, $index, $items);
      if ($value !== NULL) {
        $attributes[$name] = $value;
      }
    }
    // Text set in columns only shows as columns when there is enough of it.
    if (preg_grep('/textcolumn/i', array_keys($options))) {
      foreach ($attributes as $name => $value) {
        if (is_array($value) && isset($value['value'], $value['format'])) {
          $attributes[$name]['value'] = str_repeat($value['value'], 4);
        }
      }
    }
    if ($fields) {
      // A choice other than the default is one that filters: it gets the
      // sample topic the sample nodes and the showcase pages carry.
      $attributes = $fields + $this->sampleTopics('paragraph', $bundle, 1) + $attributes;
    }
    return ['type' => $bundle, 'attributes' => $attributes] + ($options ? ['options' => $options] : []);
  }

  /**
   * A sample value for one field, or NULL to leave it at its default.
   */
  private function sampleValue(FieldDefinitionInterface $definition, string $title, int $depth, int $index, ?int $items = NULL): mixed {
    $name = $definition->getName();
    $many = $definition->getFieldStorageDefinition()->getCardinality() !== 1;
    $target = (string) ($definition->getSetting('target_type') ?? '');
    $bundles = array_keys($definition->getSetting('handler_settings')['target_bundles'] ?? []);
    $pretitled = (bool) preg_grep('/pretitle/', array_keys($this->fieldManager->getFieldDefinitions((string) $definition->getTargetEntityTypeId(), (string) $definition->getTargetBundle())));

    switch ($definition->getType()) {
      case 'string':
      case 'string_long':
        return match (TRUE) {
          // The first plain string of a layout is what the example index
          // reports as its title: it names the option value shown.
          str_contains($name, 'pretitle') => $depth === 0 ? $title : 'Showcase',
          str_contains($name, 'subtitle') => 'A short line that supports the title',
          str_contains($name, 'link_label') => 'Read more',
          // An embed that needs no other host: the page it frames is in the
          // markup itself.
          str_contains($name, 'embed_code') => '<iframe title="Sample embed" loading="lazy" srcdoc="' . htmlspecialchars(self::EMBED_PAGE, ENT_QUOTES) . '"></iframe>',
          str_contains($name, 'link_title'), str_contains($name, 'link_params'), str_contains($name, 'embed') => NULL,
          str_contains($name, 'firstname'), str_contains($name, 'first_name') => 'Alex',
          str_contains($name, 'lastname'), str_contains($name, 'last_name') => 'Sample ' . ($index + 1),
          str_contains($name, 'anchor') => self::slug($title),
          str_contains($name, 'title') => $depth === 0 && $pretitled ? 'A title of ordinary length' : $title,
          str_contains($name, 'name') => $title,
          str_contains($name, 'question') => 'What does question ' . ($index + 1) . ' look like?',
          str_contains($name, 'email') => 'sample@example.com',
          str_contains($name, 'phone') => '+41 44 000 00 0' . ($index % 10),
          // Any other text is filled too: an empty question, position or
          // quote leaves a hole no real page has.
          $definition->getType() === 'string_long' => 'Sample text that stands in for real content.',
          default => 'Sample ' . mb_strtolower((string) $definition->getLabel()),
        };

      case 'text':
      case 'text_long':
      case 'text_with_summary':
        $formats = $definition->getSetting('allowed_formats') ?: [];
        return [
          'value' => '<p>Sample text that stands in for real content. It runs over two or three lines so the layout shows how a paragraph of ordinary length sits next to its title and its media.</p>',
          'format' => (string) (reset($formats) ?: 'basic_html'),
        ];

      case 'link':
        $link = static fn (int $i): array => ['uri' => 'internal:/', 'title' => $i === 0 ? 'Read more' : 'Link ' . ($i + 1)];
        return $many ? array_map($link, range(0, 2)) : $link(0);

      case 'email':
        return 'sample@example.com';

      case 'telephone':
        return '+41 44 000 00 00';

      case 'address':
        $countries = array_keys($definition->getSetting('available_countries') ?: []);
        return ['country_code' => $countries[0] ?? 'CH', 'address_line1' => 'Sample street ' . ($index + 1), 'postal_code' => '8000', 'locality' => 'Zurich'];

      case 'geolocation':
        return ['lat' => 47.3769 + $index / 100, 'lng' => 8.5417 + $index / 100];

      case 'smartdate':
      case 'datetime':
      case 'daterange':
        // Next year, so a listing of upcoming dates shows it, and a fixed day
        // of that year, so a second run plans the same page.
        $start = (int) gmmktime(9, 0, 0, 3, 1 + 7 * $index, (int) gmdate('Y') + 1);
        if ($definition->getType() === 'smartdate') {
          return ['value' => $start, 'end_value' => $start + 7200, 'duration' => 120];
        }
        $format = $definition->getSetting('datetime_type') === 'date' ? 'Y-m-d' : 'Y-m-d\TH:i:s';
        return ['value' => gmdate($format, $start)] + ($definition->getType() === 'daterange' ? ['end_value' => gmdate($format, $start + 7200)] : []);

      case 'webform':
        // A form the site has: `contact` when there is one, else the first
        // open form that is not a template.
        if (!$this->entityTypeManager->hasDefinition('webform')) {
          return NULL;
        }
        $webforms = array_filter(
          $this->entityTypeManager->getStorage('webform')->loadMultiple(),
          static fn ($webform): bool => $webform->isOpen() && !$webform->isTemplate(),
        );
        ksort($webforms);
        $webform = $webforms['contact'] ?? reset($webforms);
        return $webform ? ['target_id' => (string) $webform->id()] : NULL;

      case 'tablefield':
        return ['rows' => [['Item', 'Value', 'Note'], ['First', '10', 'Sample'], ['Second', '20', 'Sample'], ['Third', '30', 'Sample']]];

      case 'entity_reference':
        if ($target === 'media') {
          $images = $this->imageBundle() !== NULL && (!$bundles || in_array($this->imageBundle(), $bundles, TRUE)) ? $this->images() : $this->files($bundles);
          foreach ($images ? [] : $bundles as $bundle) {
            $images = $images ?: $this->otherMedia((string) $bundle);
          }
          if (!$images) {
            return NULL;
          }
          $pick = static fn (int $i): array => ['target_id' => $images[$i % count($images)]];
          return $many ? array_map($pick, range($index, $index + 2)) : $pick($index);
        }
        if ($target === 'node') {
          $nids = $this->nodesOf($bundles);
          return $nids ? array_map(static fn (int $nid): array => ['target_id' => $nid], $many ? $nids : [$nids[0]]) : NULL;
        }
        if ($target === 'taxonomy_term' && $definition->isRequired()) {
          $tid = $this->firstTerm($bundles);
          return $tid === NULL ? NULL : [['target_id' => $tid]];
        }
        return NULL;

      case 'entity_reference_revisions':
        if ($target !== 'paragraph' || $depth >= 3) {
          return NULL;
        }
        $existing = $this->bundleInfo->getBundleInfo('paragraph');
        $bundles = array_values(array_filter($bundles, static fn ($bundle): bool => is_string($bundle) && isset($existing[$bundle])));
        if (!$bundles) {
          return NULL;
        }
        // A slot that takes whole layouts (the body of an accordion item)
        // gets the plainest one.
        $child = in_array('icms_layout_text', $bundles, TRUE) ? 'icms_layout_text' : $bundles[0];
        $count = $many && $depth === 0 && !$this->isButton($child) ? self::SAMPLE_COUNT : 1;
        // An element with options of its own (the style of a button) shows
        // each value once, on the elements a layout holds directly.
        $variants = $many && $depth === 0 ? self::sections($this->catalogBuilder->optionDefinitionsForBundle($child) ?? []) : [];
        $count = max($count, count($variants));
        $cardinality = $definition->getFieldStorageDefinition()->getCardinality();
        if ($cardinality > 0) {
          $count = min($count, $cardinality);
        }
        if ($items !== NULL && !$this->isButton($child)) {
          $count = min($count, $items);
        }
        $children = [];
        for ($i = 0; $i < $count; $i++) {
          $options = $variants[$i]['options'] ?? [];
          $childTitle = match (TRUE) {
            $options !== [] => $variants[$i]['label'],
            $count > 1 && !$this->isButton($child) => 'Item ' . ($i + 1),
            default => $title,
          };
          $children[] = $this->paragraphSpec($child, $childTitle, $options, $depth + 1, $i);
        }
        return $children;
    }
    return NULL;
  }

  /**
   * One section per other value of a layout's own choice fields.
   *
   * A choice field is a required single-value list field (the listing type,
   * the sorting); the style and the level of the title are not one.
   *
   * @return array<int, array{label: string, options: array, fields: array<string, string>}>
   *   Sections, as sections() returns them, with the field value to set.
   */
  private function fieldSections(string $bundle): array {
    $sections = [];
    foreach ($this->fieldManager->getFieldDefinitions('paragraph', $bundle) as $name => $definition) {
      $storage = $definition->getFieldStorageDefinition();
      if ($storage->isBaseField() || $definition->getType() !== 'list_string' || $storage->getCardinality() !== 1 || !$definition->isRequired() || str_contains($name, 'title')) {
        continue;
      }
      $values = options_allowed_values($storage);
      $default = (string) ($definition->getDefaultValueLiteral()[0]['value'] ?? array_key_first($values));
      foreach ($values as $value => $valueLabel) {
        if ((string) $value !== $default) {
          $sections[] = [
            'label' => $definition->getLabel() . ': ' . $valueLabel,
            'options' => [],
            'fields' => [$name => (string) $value],
          ];
        }
      }
    }
    return $sections;
  }

  /**
   * One section per other media type a layout's media field takes.
   *
   * The default section shows photos. A field that also takes a video or a
   * remote video gets a section with one of each the showcase can show.
   *
   * @return array<int, array{label: string, options: array, attributes: array}>
   *   Sections, as sections() returns them, with the field value to set.
   */
  private function mediaSections(string $bundle): array {
    $sections = [];
    $image = $this->imageBundle();
    foreach ($this->fieldManager->getFieldDefinitions('paragraph', $bundle) as $name => $definition) {
      $types = array_keys($definition->getSetting('handler_settings')['target_bundles'] ?? []);
      if ($definition->getFieldStorageDefinition()->isBaseField() || $definition->getSetting('target_type') !== 'media' || $image === NULL || !in_array($image, $types, TRUE)) {
        continue;
      }
      foreach (array_diff($types, [$image]) as $type) {
        $ids = $this->otherMedia((string) $type);
        if (!$ids) {
          continue;
        }
        $item = ['target_id' => $ids[0]];
        $typeLabel = $this->entityTypeManager->getStorage('media_type')->load($type)?->label() ?? $type;
        $single = $definition->getFieldStorageDefinition()->getCardinality() === 1;
        $sections[] = [
          'label' => $definition->getLabel() . ': ' . $typeLabel,
          'options' => [],
          'attributes' => [$name => $single ? $item : [$item]],
        ];
      }
    }
    return $sections;
  }

  /**
   * Media of a bundle that is neither a photo, a document nor an icon.
   *
   * A remote video is made here, from a public video: it is the one sample
   * that needs another host, and is left out where that host is not reached.
   * A video file is the short clip the module ships. A type the showcase
   * cannot make (audio, a video type that takes no MP4) is shown with media
   * the site already has, when it has any.
   *
   * @return int[]
   *   Media ids, empty when the showcase has none to show.
   */
  private function otherMedia(string $bundle): array {
    if (isset($this->files[$bundle])) {
      return $this->files[$bundle];
    }
    $storage = $this->entityTypeManager->getStorage('media');
    $type = $this->entityTypeManager->getStorage('media_type')->load($bundle);
    $source = $type?->getSource()->getSourceFieldDefinition($type);
    $ids = [];
    if ($source !== NULL && str_starts_with($type->getSource()->getPluginId(), 'oembed')) {
      $existing = $storage->loadByProperties(['uuid' => self::uuid('media:remote-video:1')]);
      $media = reset($existing);
      try {
        if (!$media) {
          $media = $storage->create([
            'bundle' => $bundle,
            'uuid' => self::uuid('media:remote-video:1'),
            'name' => 'Showcase sample remote video',
            'status' => 1,
            $source->getName() => self::REMOTE_VIDEO,
          ] + $this->caption($bundle, 'Caption of the sample remote video'));
          $media->save();
        }
        $ids[] = $this->captioned($media, 'Caption of the sample remote video');
      }
      catch (\Throwable $e) {
        $this->warnings[] = "The sample remote video was not created ({$e->getMessage()}): layouts show without one.";
      }
    }
    elseif ($source !== NULL && $type->getSource()->getPluginId() === 'video_file' && in_array('mp4', preg_split('/[\s,]+/', strtolower((string) $source->getSetting('file_extensions'))) ?: [], TRUE)) {
      $ids = $this->video($bundle, $source->getName());
    }
    if (!$ids && $source !== NULL && !str_starts_with($type->getSource()->getPluginId(), 'oembed')) {
      $ids = array_map('intval', array_values($storage->getQuery()->accessCheck(FALSE)->condition('bundle', $bundle)->condition('status', 1)->sort('mid')->range(0, 1)->execute()));
    }
    return $this->files[$bundle] = $ids;
  }

  /**
   * The sample video, copied from the module once and found again by uuid.
   *
   * Shipped rather than drawn: PHP draws no video, and a showcase must build
   * on an environment that reaches no other host.
   *
   * @return int[]
   *   The media id, empty when the video could not be made.
   */
  private function video(string $bundle, string $sourceField): array {
    $mediaStorage = $this->entityTypeManager->getStorage('media');
    $existing = $mediaStorage->loadByProperties(['uuid' => self::uuid('media:video:1')]);
    if ($existing) {
      return [$this->captioned(reset($existing), 'Caption of the sample video')];
    }
    try {
      $directory = 'public://icms-showcase';
      $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $uri = $this->fileSystem->copy(dirname(__DIR__, 2) . '/' . self::VIDEO_FILE, "{$directory}/sample-video.mp4", FileExists::Replace);
      $fileStorage = $this->entityTypeManager->getStorage('file');
      $files = $fileStorage->loadByProperties(['uuid' => self::uuid('file:video:1')]);
      $file = reset($files) ?: $fileStorage->create(['uuid' => self::uuid('file:video:1'), 'uri' => $uri, 'status' => 1]);
      $file->save();
      $media = $mediaStorage->create([
        'bundle' => $bundle,
        'uuid' => self::uuid('media:video:1'),
        'name' => 'Showcase sample video',
        'status' => 1,
        $sourceField => ['target_id' => $file->id()],
      ] + $this->caption($bundle, 'Caption of the sample video'));
      $media->save();
      return [(int) $media->id()];
    }
    catch (\Throwable $e) {
      $this->warnings[] = "The sample video was not created ({$e->getMessage()}): layouts show without one.";
      return [];
    }
  }

  /**
   * Whether a layout has a short text that can name the value it shows.
   */
  private function namesItself(string $bundle): bool {
    foreach ($this->fieldManager->getFieldDefinitions('paragraph', $bundle) as $definition) {
      if ($definition->getType() === 'string' && !$definition->getFieldStorageDefinition()->isBaseField()) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * A text layout that only says which value the next section shows.
   *
   * The example index leaves it out: on a showcase page it lists the layouts
   * of the page's own bundle.
   */
  private function labelSpec(string $label): array {
    $attributes = [];
    foreach ($this->fieldManager->getFieldDefinitions('paragraph', self::LABEL_BUNDLE) as $name => $definition) {
      if (!$definition->getFieldStorageDefinition()->isBaseField() && in_array($definition->getType(), ['string', 'string_long'], TRUE) && str_contains($name, 'title') && !str_contains($name, 'pretitle') && !str_contains($name, 'subtitle')) {
        $attributes[$name] = $label;
        break;
      }
    }
    return ['type' => self::LABEL_BUNDLE, 'attributes' => $attributes];
  }

  /**
   * Fill the root page with a linked list of the pages below it in the menu.
   *
   * Only a root this class created: a page built by hand keeps its content.
   *
   * @param \Drupal\node\NodeInterface $root
   *   The root page.
   * @param string $alias
   *   The path alias of the root page.
   * @param string $layoutsField
   *   The node field holding the layout paragraphs.
   * @param string $langcode
   *   The language the showcase is written in.
   * @param bool $force
   *   Rewrite the page when nothing changed.
   *
   * @return string
   *   What happened to the root page, `skipped` when it gets no summary.
   */
  private function writeSummary(NodeInterface $root, string $alias, string $layoutsField, string $langcode, bool $force): string {
    $keyField = $this->sourceKeyField();
    $key = $root->hasField($keyField) ? (string) $root->get($keyField)->value : '';
    if (!str_starts_with($key, self::keyPrefix() . 'root#')) {
      return 'skipped';
    }
    $textField = NULL;
    if (in_array(self::LABEL_BUNDLE, $this->layoutBundles($root->bundle(), $layoutsField), TRUE)) {
      foreach ($this->fieldManager->getFieldDefinitions('paragraph', self::LABEL_BUNDLE) as $name => $definition) {
        if (!$definition->getFieldStorageDefinition()->isBaseField() && $definition->getType() === 'text_long') {
          $textField = $name;
          $formats = $definition->getSetting('allowed_formats') ?: [];
          break;
        }
      }
    }
    if ($textField === NULL) {
      // No text layout on this content type to hold the list.
      return 'skipped';
    }

    $items = '';
    foreach ($this->entityTypeManager->getStorage('node')->loadMultiple($this->exampleIndex->childNodeIds($root)) as $node) {
      $page = $node->hasTranslation($langcode) ? $node->getTranslation($langcode) : $node;
      if (!$page->isPublished()) {
        continue;
      }
      $bundle = LayoutExampleIndex::showcaseBundle($page);
      $description = $bundle === NULL ? '' : $this->catalogBuilder->bundleSummary('paragraph', $bundle);
      // An entity link, as the editor writes one: the text format turns it
      // into the alias of the page.
      $items .= sprintf(
        '<li><a href="/node/%d" data-entity-type="node" data-entity-uuid="%s" data-entity-substitution="canonical">%s</a>%s</li>',
        $page->id(), $page->uuid(), Html::escape((string) $page->label()), $description === '' ? '' : ': ' . Html::escape($description),
      );
    }
    if ($items === '') {
      return 'skipped';
    }
    $spec = $this->labelSpec('All pages');
    $spec['attributes'][$textField] = ['value' => '<ul>' . $items . '</ul>', 'format' => (string) (reset($formats) ?: 'basic_html')];
    $result = $this->import('root', $root->bundle(), ['title' => (string) $root->label(), 'langcode' => $langcode, 'status' => TRUE], [['sequence' => 0] + $spec], $alias, $force);
    if (empty($result['nid'])) {
      $this->warnings[] = 'The root page could not be updated: ' . ($result['error'] ?? $result['reason'] ?? json_encode($result['issues'] ?? []));
    }
    return (string) ($result['action'] ?? $result['status'] ?? 'error');
  }

  /**
   * A sample term for each term field of a bundle.
   *
   * @return array<string, array<int, array{target_id: int}>>
   *   Field values by field name.
   */
  private function sampleTopics(string $entityType, string $bundle, int $number): array {
    if (!$this->entityTypeManager->hasDefinition('taxonomy_term')) {
      return [];
    }
    $values = [];
    foreach ($this->fieldManager->getFieldDefinitions($entityType, $bundle) as $name => $definition) {
      if ($definition->getFieldStorageDefinition()->isBaseField() || $definition->getType() !== 'entity_reference' || $definition->getSetting('target_type') !== 'taxonomy_term') {
        continue;
      }
      $vocabulary = (string) (array_key_first($definition->getSetting('handler_settings')['target_bundles'] ?? []) ?? '');
      $tid = $vocabulary === '' ? NULL : $this->sampleTerm($vocabulary, $number);
      if ($tid !== NULL) {
        $values[$name] = [['target_id' => $tid]];
      }
    }
    return $values;
  }

  /**
   * A sample term of a vocabulary, made once and found again by uuid.
   */
  private function sampleTerm(string $vocabulary, int $number): ?int {
    $key = "sample:{$vocabulary}:{$number}";
    if (!array_key_exists($key, $this->terms)) {
      $storage = $this->entityTypeManager->getStorage('taxonomy_term');
      $label = $this->entityTypeManager->getStorage('taxonomy_vocabulary')->load($vocabulary)?->label();
      $terms = $label === NULL ? [] : $storage->loadByProperties(['uuid' => self::uuid("term:{$vocabulary}:{$number}")]);
      $term = reset($terms);
      if (!$term && $label !== NULL) {
        $term = $storage->create([
          'vid' => $vocabulary,
          'uuid' => self::uuid("term:{$vocabulary}:{$number}"),
          'name' => 'Sample ' . mb_strtolower((string) $label) . ' ' . $number,
          'langcode' => $this->langcode ?: $this->languageManager->getDefaultLanguage()->getId(),
        ]);
        $term->save();
      }
      $this->terms[$key] = $term ? (int) $term->id() : NULL;
    }
    return $this->terms[$key];
  }

  /**
   * Whether a layout is filled with several items of its own (cards, slides).
   */
  private function holdsItems(string $bundle): bool {
    $existing = $this->bundleInfo->getBundleInfo('paragraph');
    foreach ($this->fieldManager->getFieldDefinitions('paragraph', $bundle) as $definition) {
      if ($definition->getType() !== 'entity_reference_revisions' || $definition->getSetting('target_type') !== 'paragraph' || $definition->getFieldStorageDefinition()->getCardinality() === 1) {
        continue;
      }
      $bundles = array_values(array_filter(array_keys($definition->getSetting('handler_settings')['target_bundles'] ?? []), static fn ($child): bool => is_string($child) && isset($existing[$child])));
      if ($bundles && !$this->isButton(in_array('icms_layout_text', $bundles, TRUE) ? 'icms_layout_text' : $bundles[0])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a child bundle is a link and little else: one is enough.
   */
  private function isButton(string $bundle): bool {
    foreach ($this->fieldManager->getFieldDefinitions('paragraph', $bundle) as $definition) {
      if ($definition->getType() === 'link' && $definition->isRequired()) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Three published sample nodes per content type, to fill the listings.
   *
   * Also where the site has content of its own: that content may be of a kind
   * a listing leaves out (an event that is over), and then the layout would
   * show nothing.
   */
  private function sampleNodes(string $langcode, string $layoutsField, bool $force): array {
    $created = [];
    $key = $this->sourceKeyField();
    foreach ($this->bundleInfo->getBundleInfo('node') as $bundle => $info) {
      $definitions = $this->fieldManager->getFieldDefinitions('node', (string) $bundle);
      if (!isset($definitions[$key])) {
        continue;
      }
      for ($i = 0; $i < self::SAMPLE_COUNT; $i++) {
        $title = 'Sample ' . mb_strtolower((string) ($info['label'] ?? $bundle)) . ' ' . ($i + 1);
        $attributes = ['title' => $title, 'langcode' => $langcode, 'status' => TRUE];
        foreach ($definitions as $name => $definition) {
          if ($definition->getFieldStorageDefinition()->isBaseField() || $name === $key || $name === $layoutsField) {
            continue;
          }
          // Depth 1: a node's own child paragraphs (the date of an event)
          // get one item, and a node never references other sample nodes.
          $value = $definition->getSetting('target_type') === 'node' ? NULL : $this->sampleValue($definition, $title, 1, $i);
          if ($value !== NULL) {
            $attributes[$name] = $value;
          }
        }
        // The last sample has another topic, so a listing filtered by topic
        // shows fewer than one that lists all.
        $attributes = $this->sampleTopics('node', (string) $bundle, $i < self::SAMPLE_COUNT - 1 ? 1 : 2) + $attributes;
        $result = $this->import('sample/' . $bundle . '/' . ($i + 1), (string) $bundle, $attributes, [], '', $force);
        if (empty($result['nid'])) {
          $this->warnings[] = "Sample {$bundle} " . ($i + 1) . ' was not created: ' . (string) ($result['error'] ?? $result['reason'] ?? json_encode($result['issues'] ?? []));
          continue;
        }
        $created[(string) $bundle][] = (int) $result['nid'];
      }
    }
    return $created;
  }

  /**
   * Published nodes per bundle, sample or real, for layouts that reference them.
   */
  private function collectNodes(): void {
    $this->nodes = [];
    $key = $this->sourceKeyField();
    foreach (array_keys($this->bundleInfo->getBundleInfo('node')) as $bundle) {
      $query = $this->entityTypeManager->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('type', $bundle)->condition('status', 1);
      if (isset($this->fieldManager->getFieldDefinitions('node', (string) $bundle)[$key])) {
        // Never the showcase's own pages: a teaser of the page it sits on.
        $query->condition($query->orConditionGroup()->notExists($key)->condition($key, self::keyPrefix() . 'sample/%', 'LIKE')->condition($key, self::keyPrefix() . '%', 'NOT LIKE'));
      }
      $this->nodes[(string) $bundle] = array_map('intval', array_values($query->sort('nid')->range(0, self::SAMPLE_COUNT)->execute()));
    }
  }

  /**
   * Up to three nodes of the given bundles, taking turns between bundles.
   *
   * @return int[]
   */
  private function nodesOf(array $bundles): array {
    $pools = array_values(array_filter(array_intersect_key($this->nodes, array_flip($bundles ?: array_keys($this->nodes)))));
    $nids = [];
    for ($i = 0; $pools && count($nids) < self::SAMPLE_COUNT && $i < self::SAMPLE_COUNT * count($pools); $i++) {
      $nid = $pools[$i % count($pools)][intdiv($i, count($pools))] ?? NULL;
      if ($nid !== NULL) {
        $nids[] = $nid;
      }
    }
    return $nids;
  }

  private function firstTerm(array $vocabularies): ?int {
    $cacheKey = implode(',', $vocabularies);
    if (!array_key_exists($cacheKey, $this->terms)) {
      $query = $this->entityTypeManager->getStorage('taxonomy_term')->getQuery()->accessCheck(FALSE)->sort('tid')->range(0, 1);
      if ($vocabularies) {
        $query->condition('vid', $vocabularies, 'IN');
      }
      $tids = $query->execute();
      $this->terms[$cacheKey] = $tids ? (int) reset($tids) : NULL;
    }
    return $this->terms[$cacheKey];
  }

  /**
   * The media bundle that holds a photo: an image source that takes a JPEG.
   *
   * An icon bundle has an image source too, but takes SVG only; `image` wins
   * when several qualify.
   */
  private function imageBundle(): ?string {
    if ($this->imageBundle !== NULL) {
      return $this->imageBundle ?: NULL;
    }
    $this->imageBundle = '';
    if (!$this->entityTypeManager->hasDefinition('media_type')) {
      return NULL;
    }
    foreach ($this->entityTypeManager->getStorage('media_type')->loadMultiple() as $type) {
      if ($type->getSource()->getPluginId() !== 'image') {
        continue;
      }
      $extensions = (string) ($type->getSource()->getSourceFieldDefinition($type)?->getSetting('file_extensions') ?? '');
      if (!in_array('jpg', preg_split('/[\s,]+/', $extensions) ?: [], TRUE)) {
        continue;
      }
      if ($this->imageBundle === '' || $type->id() === 'image') {
        $this->imageBundle = (string) $type->id();
      }
    }
    return $this->imageBundle ?: NULL;
  }

  /**
   * The sample images, drawn once and found again by uuid afterwards.
   *
   * Drawn here rather than downloaded: a showcase must build on an
   * environment that reaches no other host.
   *
   * @return int[]
   */
  private function images(): array {
    if ($this->images !== NULL) {
      return $this->images;
    }
    $this->images = [];
    $bundle = $this->imageBundle();
    if ($bundle === NULL) {
      return [];
    }
    $mediaStorage = $this->entityTypeManager->getStorage('media');
    $type = $this->entityTypeManager->getStorage('media_type')->load($bundle);
    $sourceField = $type->getSource()->getSourceFieldDefinition($type)?->getName();
    for ($i = 1; $i <= self::IMAGE_COUNT; $i++) {
      $existing = $mediaStorage->loadByProperties(['uuid' => self::uuid('media:' . $i)]);
      if ($existing) {
        $this->images[] = $this->captioned(reset($existing), 'Caption of sample image ' . $i);
        continue;
      }
      if ($sourceField === NULL || !function_exists('imagecreatetruecolor')) {
        $this->warnings[] = 'Sample images were not created (the image media type has no source field, or PHP has no GD): layouts show without images.';
        return $this->images = [];
      }
      $directory = 'public://icms-showcase';
      $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $uri = $this->fileSystem->saveData(self::drawImage($i), "{$directory}/sample-{$i}.jpg", FileExists::Replace);
      $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uuid' => self::uuid('file:' . $i)]);
      $file = reset($files) ?: $this->entityTypeManager->getStorage('file')->create(['uuid' => self::uuid('file:' . $i), 'uri' => $uri, 'status' => 1]);
      $file->save();
      $media = $mediaStorage->create([
        'bundle' => $bundle,
        'uuid' => self::uuid('media:' . $i),
        'name' => 'Showcase sample ' . $i,
        'status' => 1,
        $sourceField => ['target_id' => $file->id(), 'alt' => 'Sample image ' . $i],
      ] + $this->caption($bundle, 'Caption of sample image ' . $i));
      $media->save();
      $this->images[] = (int) $media->id();
    }
    return $this->images;
  }

  /**
   * Sample documents or icons, for a media field that takes no photo.
   *
   * A document bundle (a file source) gets three small PDFs, or text files
   * where it takes no PDF; an icon bundle (an image source that takes SVG)
   * gets three icons. Like the images they are made here and found again by
   * uuid.
   *
   * @param string[] $bundles
   *   The media bundles the field allows.
   *
   * @return int[]
   *   Media ids.
   */
  private function files(array $bundles): array {
    if (!$this->entityTypeManager->hasDefinition('media_type')) {
      return [];
    }
    foreach ($bundles as $bundle) {
      if (isset($this->files[$bundle])) {
        return $this->files[$bundle];
      }
      $type = $this->entityTypeManager->getStorage('media_type')->load($bundle);
      $source = $type?->getSource()->getSourceFieldDefinition($type);
      if ($source === NULL) {
        continue;
      }
      $extensions = preg_split('/\s+/', strtolower((string) $source->getSetting('file_extensions')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
      [$kind, $extension] = match (TRUE) {
        $type->getSource()->getPluginId() === 'image' && in_array('svg', $extensions, TRUE) => ['icon', 'svg'],
        $type->getSource()->getPluginId() === 'file' && in_array('pdf', $extensions, TRUE) => ['document', 'pdf'],
        $type->getSource()->getPluginId() === 'file' && in_array('txt', $extensions, TRUE) => ['document', 'txt'],
        default => [NULL, NULL],
      };
      if ($kind === NULL) {
        continue;
      }
      $mediaStorage = $this->entityTypeManager->getStorage('media');
      $fileStorage = $this->entityTypeManager->getStorage('file');
      $ids = [];
      for ($i = 1; $i <= self::IMAGE_COUNT; $i++) {
        $existing = $mediaStorage->loadByProperties(['uuid' => self::uuid("media:{$kind}:{$i}")]);
        if ($existing) {
          $ids[] = $this->captioned(reset($existing), "Caption of sample {$kind} {$i}");
          continue;
        }
        $data = match ($extension) {
          'svg' => self::drawIcon($i),
          'pdf' => self::writePdf('Sample document ' . $i),
          default => "Sample document {$i}\n\nThis file stands in for a real download.\n",
        };
        $directory = 'public://icms-showcase';
        $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
        $uri = $this->fileSystem->saveData($data, "{$directory}/sample-{$kind}-{$i}.{$extension}", FileExists::Replace);
        $files = $fileStorage->loadByProperties(['uuid' => self::uuid("file:{$kind}:{$i}")]);
        $file = reset($files) ?: $fileStorage->create([
          'uuid' => self::uuid("file:{$kind}:{$i}"),
          'uri' => $uri,
          'status' => 1,
        ]);
        $file->save();
        $media = $mediaStorage->create([
          'bundle' => $bundle,
          'uuid' => self::uuid("media:{$kind}:{$i}"),
          'name' => 'Showcase sample ' . $kind . ' ' . $i,
          'status' => 1,
          $source->getName() => ['target_id' => $file->id()] + ($kind === 'icon' ? ['alt' => 'Sample icon ' . $i] : []),
        ] + $this->caption($bundle, "Caption of sample {$kind} {$i}"));
        $media->save();
        $ids[] = (int) $media->id();
      }
      return $this->files[$bundle] = $ids;
    }
    return [];
  }

  /**
   * The caption of a sample media, for a media type that has a caption field.
   *
   * A layout that can show captions shows none without one, and then the
   * option that switches them on changes nothing.
   *
   * @return array<string, string>
   *   The value by field name, empty when the type has no caption field.
   */
  private function caption(string $bundle, string $text): array {
    foreach ($this->fieldManager->getFieldDefinitions('media', $bundle) as $name => $definition) {
      $isText = str_starts_with($definition->getType(), 'string');
      if ($isText && !$definition->getFieldStorageDefinition()->isBaseField() && str_contains($name, 'caption')) {
        return [$name => $text];
      }
    }
    return [];
  }

  /**
   * Give a sample media of an earlier run its caption; returns its id.
   */
  private function captioned(MediaInterface $media, string $text): int {
    foreach ($this->caption($media->bundle(), $text) as $name => $value) {
      if ($media->get($name)->isEmpty()) {
        $media->set($name, $value)->save();
      }
    }
    return (int) $media->id();
  }

  /**
   * A 24×24 line icon in the text colour: a circle, a square or a triangle.
   */
  private static function drawIcon(int $number): string {
    $shapes = [
      '<circle cx="12" cy="12" r="9"/>',
      '<rect x="4" y="4" width="16" height="16" rx="2"/>',
      '<path d="M12 3 21 20H3Z"/>',
    ];
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round">' . $shapes[($number - 1) % count($shapes)] . '</svg>';
  }

  /**
   * A one-page PDF that shows one line of text.
   */
  private static function writePdf(string $text): string {
    $stream = 'BT /F1 24 Tf 72 720 Td (' . addcslashes($text, '\\()') . ') Tj ET';
    $objects = [
      '<< /Type /Catalog /Pages 2 0 R >>',
      '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
      '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
      '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream",
      '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $index => $object) {
      $offsets[] = strlen($pdf);
      $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
    }
    $start = strlen($pdf);
    $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
      $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    return $pdf . 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $start . "\n%%EOF\n";
  }

  /**
   * A 1600×1000 JPEG: a two-colour gradient with a few shapes and a number.
   *
   * Not blank on purpose: a crop, a focal point and an image side are only
   * visible on a picture that has a left, a right and a centre.
   */
  private static function drawImage(int $number): string {
    $width = 1600;
    $height = 1000;
    $palettes = [[[24, 78, 119], [118, 200, 147]], [[157, 78, 221], [255, 158, 0]], [[214, 40, 40], [252, 191, 73]]];
    [$from, $to] = $palettes[($number - 1) % count($palettes)];
    $image = imagecreatetruecolor($width, $height);
    for ($x = 0; $x < $width; $x++) {
      $t = $x / $width;
      $colour = imagecolorallocate($image, (int) ($from[0] + ($to[0] - $from[0]) * $t), (int) ($from[1] + ($to[1] - $from[1]) * $t), (int) ($from[2] + ($to[2] - $from[2]) * $t));
      imageline($image, $x, 0, $x, $height, $colour);
    }
    $light = imagecolorallocatealpha($image, 255, 255, 255, 90);
    imagefilledellipse($image, (int) ($width * 0.28), (int) ($height * 0.42), 520, 520, $light);
    imagefilledrectangle($image, (int) ($width * 0.58), (int) ($height * 0.3), (int) ($width * 0.9), (int) ($height * 0.78), $light);
    imagefilledpolygon($image, [(int) ($width * 0.42), (int) ($height * 0.9), (int) ($width * 0.56), (int) ($height * 0.52), (int) ($width * 0.7), (int) ($height * 0.9)], $light);
    $white = imagecolorallocate($image, 255, 255, 255);
    for ($i = 0; $i < $number; $i++) {
      imagefilledellipse($image, 90 + $i * 70, 90, 44, 44, $white);
    }
    ob_start();
    imagejpeg($image, NULL, 82);
    imagedestroy($image);
    return (string) ob_get_clean();
  }

  /**
   * The layout bundles the page type allows, in label order of the field.
   *
   * @return string[]
   */
  private function layoutBundles(string $pageBundle, string $layoutsField): array {
    $definition = $this->fieldManager->getFieldDefinitions('node', $pageBundle)[$layoutsField] ?? NULL;
    $bundles = array_keys($definition?->getSetting('handler_settings')['target_bundles'] ?? []);
    sort($bundles);
    return array_values(array_diff(array_map('strval', $bundles), self::SKIPPED_BUNDLES));
  }

  /**
   * The content type of the showcase pages: the plain page, when there is one.
   *
   * A type with a header of its own (an event, a news article) would put that
   * header on top of every showcase page. Without a plain page it is the type
   * whose layouts field allows the most layout bundles.
   */
  private function pageBundle(string $layoutsField): ?string {
    if (isset($this->fieldManager->getFieldDefinitions('node', self::PAGE_BUNDLE)[$layoutsField])) {
      return self::PAGE_BUNDLE;
    }
    $best = NULL;
    $most = -1;
    foreach (array_keys($this->bundleInfo->getBundleInfo('node')) as $bundle) {
      if (!isset($this->fieldManager->getFieldDefinitions('node', (string) $bundle)[$layoutsField])) {
        continue;
      }
      $count = count($this->layoutBundles((string) $bundle, $layoutsField));
      if ($count > $most) {
        $most = $count;
        $best = (string) $bundle;
      }
    }
    return $best;
  }

  /**
   * The root page's menu link, created when it has none.
   *
   * @return array{menu: string, plugin: string}|null
   */
  private function rootMenuLink(NodeInterface $root, string $menu, string $langcode): ?array {
    if ($this->menuLinkManager === NULL || !$this->entityTypeManager->hasDefinition('menu_link_content')) {
      $this->warnings[] = 'No menu links were written (menu_link_content is not installed): the pages are not indexed until they are linked below the root.';
      return NULL;
    }
    $links = $this->menuLinkManager->loadLinksByRoute('entity.node.canonical', ['node' => $root->id()], $menu !== '' ? $menu : NULL);
    $link = reset($links);
    if ($link) {
      return ['menu' => $link->getMenuName(), 'plugin' => $link->getPluginId()];
    }
    $menu = $menu !== '' ? $menu : 'main';
    $entity = $this->menuLink('root', (string) $root->label(), 'entity:node/' . $root->id(), $menu, '', 50, $langcode);
    return ['menu' => $menu, 'plugin' => $entity->getPluginId()];
  }

  /**
   * The sub-menu of a page: the site's own layouts first, then those of ICMS.
   *
   * @param string $name
   *   The layout bundle, or the name of a page another module made.
   * @param array{menu: string, plugin: string} $rootLink
   *   The root page's menu link.
   * @param string $langcode
   *   The language of the link.
   *
   * @return string
   *   The plugin id of the sub-menu's link, which has no page of its own.
   */
  private function groupPlugin(string $name, array $rootLink, string $langcode): string {
    $isProduct = (bool) array_filter(self::PRODUCT_PREFIXES, static fn (string $prefix): bool => str_starts_with($name, $prefix));
    $title = $isProduct ? 'ICMS' : ((string) $this->configFactory->get('system.site')->get('name') ?: 'Project');
    return $this->menuLink('group/' . ($isProduct ? 'icms' : 'project'), $title, 'route:<nolink>', $rootLink['menu'], $rootLink['plugin'], $isProduct ? 1 : 0, $langcode)->getPluginId();
  }

  /**
   * Create or update one of the showcase's own menu links.
   */
  private function menuLink(string $name, string $title, string $uri, string $menu, string $parent, int $weight, string $langcode) {
    $storage = $this->entityTypeManager->getStorage('menu_link_content');
    $existing = $storage->loadByProperties(['uuid' => self::uuid('menu:' . $name)]);
    $link = reset($existing) ?: $storage->create(['uuid' => self::uuid('menu:' . $name), 'langcode' => $langcode]);
    $values = ['title' => $title, 'link' => ['uri' => $uri], 'menu_name' => $menu, 'parent' => $parent, 'weight' => $weight, 'enabled' => TRUE];
    $changed = $link->isNew();
    foreach ($values as $field => $value) {
      $current = $field === 'link' ? ['uri' => $link->get('link')->uri] : $link->get($field)->value;
      if ($current != $value) {
        $link->set($field, $value);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $link->save();
    }
    return $link;
  }

  private function sourceKeyField(): string {
    return (string) $this->state->get('icms_mcp.source_key_field', IcmsMcpOperations::DEFAULT_SOURCE_KEY_FIELD);
  }

  private function layoutsField(): string {
    return (string) $this->state->get('icms_mcp.layouts_field', IcmsMcpOperations::DEFAULT_LAYOUTS_FIELD);
  }

}
