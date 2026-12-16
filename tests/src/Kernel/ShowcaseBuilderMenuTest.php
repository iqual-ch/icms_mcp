<?php

declare(strict_types=1);

namespace Drupal\Tests\icms_mcp\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\icms_mcp\Showcase\ShowcaseBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\system\Entity\Menu;

/**
 * The showcase pages are linked in one sub-menu for the site and one for ICMS.
 *
 * The import needs icms_core_logic, which is not a Composer dependency of
 * this module: run the test from an ICMS project.
 *
 * @group icms_mcp
 */
class ShowcaseBuilderMenuTest extends KernelTestBase {

  /**
   * One class per contributed module of $modules, to detect a missing one.
   */
  private const REQUIRED_CLASSES = [
    'entity_reference_revisions' => 'Drupal\entity_reference_revisions\EntityReferenceRevisionsFieldItemList',
    'paragraphs' => 'Drupal\paragraphs\Entity\Paragraph',
    'paragraphs_blokkli' => 'Drupal\paragraphs_blokkli\BlokkliOptionsSchemaHelper',
    'search_api' => 'Drupal\search_api\Entity\Index',
    'icms_core_logic' => 'Drupal\icms_core_logic\DetachedContent\DetachedContentManager',
  ];

  private const LAYOUT = 'icms_layout_text';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'file',
    'image',
    'link',
    'media',
    'menu_link_content',
    'node',
    'path',
    'path_alias',
    'language',
    'content_translation',
    'entity_reference_revisions',
    'paragraphs',
    'paragraphs_blokkli',
    'search_api',
    'icms_core_logic',
    'icms_mcp',
  ];

  /**
   * The builder under test.
   */
  protected ShowcaseBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $missing = array_keys(array_filter(self::REQUIRED_CLASSES, fn(string $class): bool => !class_exists($class)));
    if ($missing) {
      $this->markTestSkipped('Not in this codebase: ' . implode(', ', $missing) . '. Run the test from an ICMS project.');
    }
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('paragraphs_blokkli_edit_state');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['language', 'media', 'icms_mcp']);

    NodeType::create(['type' => 'icms_page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => self::LAYOUT, 'label' => 'Text'])->save();
    ParagraphsType::create(['id' => 'site_layout_promo', 'label' => 'Promo'])->save();
    $this->config('system.site')->set('name', 'Example site')->set('page.front', '/user')->save();
    // The module adds the source key field to a new content type itself.
    $this->assertNotNull(FieldConfig::loadByName('node', 'icms_page', 'field_icms_source_key'));
    FieldStorageConfig::create([
      'field_name' => 'field_icms_paragraphs',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_icms_paragraphs',
      'entity_type' => 'node',
      'bundle' => 'icms_page',
      'settings' => [
        'handler_settings' => [
          'target_bundles' => [
            self::LAYOUT => self::LAYOUT,
            'site_layout_promo' => 'site_layout_promo',
          ],
        ],
      ],
    ])->save();
    foreach (['field_icms_title' => 'string', 'field_icms_text' => 'text_long'] as $name => $type) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => 'paragraph',
        'type' => $type,
      ])->save();
      FieldConfig::create([
        'field_name' => $name,
        'entity_type' => 'paragraph',
        'bundle' => self::LAYOUT,
      ])->save();
    }
    Menu::create(['id' => 'main', 'label' => 'Main'])->save();
    // The import logs each pivot to private files; not needed here.
    $this->container->get('state')->set('icms_mcp.log_pivots', FALSE);

    $this->builder = $this->container->get('icms_mcp.showcase_builder');
  }

  /**
   * The site's layouts come first, those of ICMS second; a rerun keeps both.
   */
  public function testPagesAreGrouped(): void {
    $expected = ['Showcase' => ['Example site' => ['Promo' => []], 'ICMS' => ['Text' => []]]];
    $result = $this->builder->build(['samples' => FALSE]);
    $this->assertSame([], $result['warnings']);
    $this->assertSame($expected, $this->tree());

    $this->builder->build(['samples' => FALSE]);
    $this->assertSame($expected, $this->tree());

    // The pages are still found for the example index.
    $index = $this->container->get('icms_mcp.layout_example_index');
    $this->assertEqualsCanonicalizing(array_column($result['pages'], 'nid'), $index->childNodeIds($index->rootNode()));
  }

  /**
   * A page of another module joins its group, linked already or not.
   */
  public function testPageOfAnotherModule(): void {
    $root = $this->builder->build(['samples' => FALSE])['root']['nid'];
    $links = $this->container->get('plugin.manager.menu.link')->loadLinksByRoute('entity.node.canonical', ['node' => $root]);
    foreach (['site_one' => 'One', 'site_two' => 'Two'] as $name => $title) {
      $page = Node::create([
        'type' => 'icms_page',
        'title' => $title,
        'status' => 1,
        'field_icms_source_key' => ShowcaseBuilder::keyPrefix() . "page/{$name}#1",
      ]);
      $page->save();
      if ($name === 'site_two') {
        MenuLinkContent::create([
          'title' => $title,
          'link' => ['uri' => 'entity:node/' . $page->id()],
          'menu_name' => 'main',
          'parent' => reset($links)->getPluginId(),
          'weight' => 101,
        ])->save();
      }
      $this->builder->linkPage($page);
      $this->builder->linkPage($page);
    }
    $this->assertSame(['Promo', 'One', 'Two'], array_keys($this->tree()['Showcase']['Example site']));
  }

  /**
   * Deleting the showcase removes the groups too.
   */
  public function testDeleteRemovesTheGroups(): void {
    $this->builder->build(['samples' => FALSE]);
    $this->builder->delete();
    $this->assertSame([], MenuLinkContent::loadMultiple());
  }

  /**
   * The titles of the main menu's links, nested.
   */
  private function tree(string $parent = ''): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('menu_name', 'main')->sort('weight');
    $query = $parent === '' ? $query->notExists('parent') : $query->condition('parent', $parent);
    $titles = [];
    foreach ($storage->loadMultiple($query->execute()) as $link) {
      $titles[$link->getTitle()] = $this->tree($link->getPluginId());
    }
    return $titles;
  }

}
