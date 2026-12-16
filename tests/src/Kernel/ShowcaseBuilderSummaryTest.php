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
 * The generated root page lists the showcase pages with links.
 *
 * The import needs icms_core_logic, which is not a Composer dependency of
 * this module: run the test from an ICMS project.
 *
 * @group icms_mcp
 */
class ShowcaseBuilderSummaryTest extends KernelTestBase {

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
    ParagraphsType::create(['id' => self::LAYOUT, 'label' => 'Text & more'])->save();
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
      'settings' => ['handler_settings' => ['target_bundles' => [self::LAYOUT => self::LAYOUT]]],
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
   * The root links every page below it and stays out of the example index.
   */
  public function testRootListsThePages(): void {
    $result = $this->builder->build(['samples' => FALSE]);
    $this->assertSame([], $result['warnings']);
    $page = Node::load($result['pages'][0]['nid']);
    $html = $this->rootHtml($result['root']['nid']);
    $this->assertStringContainsString('data-entity-uuid="' . $page->uuid() . '"', $html);
    $this->assertStringContainsString('>Text &amp; more</a>: ', $html);

    $index = $this->container->get('icms_mcp.layout_example_index')->build('field_icms_paragraphs');
    $this->assertNotContains($result['root']['nid'], array_column($index['pages'], 'nid'));

    // Nothing changed: the root is left alone.
    $this->assertSame('unchanged', $this->builder->build(['samples' => FALSE])['root']['summary']);
  }

  /**
   * A page built by hand is listed too, also when no page is rebuilt.
   */
  public function testHandBuiltPageIsListed(): void {
    $result = $this->builder->build(['samples' => FALSE]);
    $own = Node::create(['type' => 'icms_page', 'title' => 'Built by hand', 'status' => 1]);
    $own->save();
    $links = $this->container->get('plugin.manager.menu.link')->loadLinksByRoute('entity.node.canonical', ['node' => $result['root']['nid']]);
    MenuLinkContent::create([
      'title' => 'Built by hand',
      'link' => ['uri' => 'entity:node/' . $own->id()],
      'menu_name' => 'main',
      'parent' => reset($links)->getPluginId(),
    ])->save();

    $this->builder->build(['samples' => FALSE, 'bundles' => ['none']]);
    $html = $this->rootHtml($result['root']['nid']);
    $this->assertStringContainsString('>Built by hand</a></li>', $html);
    $this->assertStringContainsString('>Text &amp; more</a>', $html);
  }

  /**
   * A root page built by hand keeps its content.
   */
  public function testHandBuiltRootIsLeftAlone(): void {
    $root = Node::create(['type' => 'icms_page', 'title' => 'Our showcase', 'status' => 1]);
    $root->save();
    $this->config('icms_mcp.catalog_examples')->set('root', $root->uuid())->save();

    $result = $this->builder->build(['samples' => FALSE]);
    $this->assertSame((int) $root->id(), $result['root']['nid']);
    $this->assertSame('skipped', $result['root']['summary']);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertTrue(Node::load($root->id())->get('field_icms_paragraphs')->isEmpty());
  }

  /**
   * The stored text of the root page's only layout.
   */
  private function rootHtml(int $nid): string {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $layouts = Node::load($nid)->get('field_icms_paragraphs')->referencedEntities();
    $this->assertCount(1, $layouts);
    return (string) $layouts[0]->get('field_icms_text')->value;
  }

}
