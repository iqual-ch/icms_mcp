<?php

declare(strict_types=1);

namespace Drupal\Tests\icms_mcp\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\icms_mcp\Showcase\ShowcaseBuilder;
use Drupal\icms_mcp\Showcase\ShowcaseListingFilter;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Query\QueryInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;

/**
 * The showcase's sample nodes stay in the showcase.
 *
 * Outside the showcase a listing leaves the samples out; on a showcase page
 * (the page the listing excludes, or the sample topics it filters by) it
 * keeps only them.
 *
 * @group icms_mcp
 */
class ShowcaseListingFilterTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'node',
    'taxonomy',
    'search_api',
    'search_api_test',
    'icms_mcp',
  ];

  private const KEY_FIELD = 'field_icms_source_key';

  private const TOPICS_FIELD = 'field_icms_topics';

  /**
   * A sample node.
   */
  private int $sample;

  /**
   * A showcase page.
   */
  private int $page;

  /**
   * A node of the site.
   */
  private int $real;

  /**
   * A sample term.
   */
  private int $sampleTerm;

  /**
   * A term of the site.
   */
  private int $realTerm;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig('search_api');
    Server::create([
      'id' => 'test',
      'name' => 'Test',
      'status' => TRUE,
      'backend' => 'search_api_test',
    ])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    Vocabulary::create(['vid' => 'topics', 'name' => 'Topics'])->save();
    // The module adds the source-key field to every new node type.
    FieldStorageConfig::create([
      'field_name' => self::TOPICS_FIELD,
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create(['field_name' => self::TOPICS_FIELD, 'entity_type' => 'node', 'bundle' => 'page'])->save();

    $sampleTerm = Term::create([
      'vid' => 'topics',
      'name' => 'Sample topics 1',
      'uuid' => ShowcaseBuilder::uuid('term:topics:1'),
    ]);
    $sampleTerm->save();
    $realTerm = Term::create(['vid' => 'topics', 'name' => 'Food']);
    $realTerm->save();
    $this->sampleTerm = (int) $sampleTerm->id();
    $this->realTerm = (int) $realTerm->id();
    $this->sample = $this->node('sample/page/1#abc');
    $this->page = $this->node('page/icms_layout_news#def');
    $this->real = $this->node('');

    Index::create([
      'id' => 'content',
      'name' => 'Content',
      'server' => 'test',
      'datasource_settings' => ['entity:node' => []],
      'field_settings' => [
        'nid' => ['label' => 'ID', 'datasource_id' => 'entity:node', 'property_path' => 'nid', 'type' => 'integer'],
        'topics' => [
          'label' => 'Topics',
          'datasource_id' => 'entity:node',
          'property_path' => self::TOPICS_FIELD,
          'type' => 'integer',
        ],
      ],
      'tracker_settings' => ['default' => []],
      'options' => ['index_directly' => FALSE],
    ])->save();
  }

  /**
   * A listing of the site leaves the samples out.
   */
  public function testSamplesStayOutOfTheSitesListings(): void {
    $this->assertSampleCondition('NOT IN', $this->query());
    $this->assertSampleCondition('NOT IN', $this->query()->addCondition('nid', [$this->real], '<>'));
    $this->assertSampleCondition('NOT IN', $this->query()->addCondition('topics', [$this->realTerm], 'IN'));
  }

  /**
   * A listing on a showcase page keeps only the samples.
   */
  public function testShowcasePageListsOnlyTheSamples(): void {
    $this->assertSampleCondition('IN', $this->query()->addCondition('nid', [$this->page], '<>'));
    $this->assertSampleCondition('IN', $this->query()->addCondition('topics', [$this->sampleTerm], 'IN'));
  }

  /**
   * A query that asks for everything gets everything.
   */
  public function testTaggedQueryIsLeftAlone(): void {
    $query = $this->query();
    $query->addTag(ShowcaseListingFilter::SKIP_TAG);
    \Drupal::service('icms_mcp.showcase_listing_filter')->alter($query);
    $this->assertSame([], $this->idConditions($query));
  }

  /**
   * Creates a page node with a source key, or none.
   */
  private function node(string $key): int {
    $node = Node::create([
      'type' => 'page',
      'title' => $key ?: 'Real page',
      self::KEY_FIELD => $key === '' ? NULL : ShowcaseBuilder::keyPrefix() . $key,
    ]);
    $node->save();
    return (int) $node->id();
  }

  /**
   * A query on the test index.
   */
  private function query(): QueryInterface {
    return Index::load('content')->query();
  }

  /**
   * Asserts the filter narrows the query to or away from the sample.
   */
  private function assertSampleCondition(string $operator, QueryInterface $query): void {
    \Drupal::service('icms_mcp.showcase_listing_filter')->alter($query);
    $this->assertSame([[$operator, ['entity:node/' . $this->sample . ':en']]], $this->idConditions($query));
  }

  /**
   * The `search_api_id` conditions of a query, as [operator, value].
   */
  private function idConditions(QueryInterface $query): array {
    $found = [];
    foreach ($query->getConditionGroup()->getConditions() as $condition) {
      if (method_exists($condition, 'getField') && $condition->getField() === 'search_api_id') {
        $found[] = [$condition->getOperator(), $condition->getValue()];
      }
    }
    return $found;
  }

}
