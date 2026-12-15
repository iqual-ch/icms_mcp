<?php

declare(strict_types=1);

namespace Drupal\icms_mcp\Showcase;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\TypedData\FieldItemDataDefinitionInterface;
use Drupal\Core\State\StateInterface;
use Drupal\icms_mcp\Service\IcmsMcpOperations;
use Drupal\search_api\Query\ConditionGroupInterface;
use Drupal\search_api\Query\ConditionInterface;
use Drupal\search_api\Query\QueryInterface;

/**
 * Keeps the showcase's sample content inside the showcase.
 *
 * The showcase builder writes published sample nodes so its listing layouts
 * show something. Search API indexes them like any node, so they turned up
 * in the listings and the search of the real site. This filter, run on
 * every Search API query:
 *
 * - on a showcase page, keeps only the samples;
 * - anywhere else, leaves the samples out.
 *
 * A listing query does not say which page it is for. Two of its conditions
 * do: a node listing leaves out the node it sits on (`nid <> <page>`), and a
 * manual or contextual listing filters by topics, which on a showcase page
 * are the showcase's sample terms. Without either, the query is not on a
 * showcase page. Items are matched by their Search API id, so the filter
 * needs no field on the index: nodes by id, and paragraphs (event
 * occurrences) by the node they belong to.
 */
final class ShowcaseListingFilter {

  /**
   * Query tag that turns the filter off for one query.
   */
  public const SKIP_TAG = 'icms_mcp_showcase_unfiltered';

  /**
   * Sample terms the builder makes per vocabulary (`sampleTerm()` numbers).
   */
  private const SAMPLE_TERM_NUMBERS = [1, 2, 3];

  /**
   * Sample node ids, then showcase page ids, once looked up.
   *
   * @var array{0: int[], 1: int[]}|null
   */
  private ?array $nodes = NULL;

  /**
   * Sample term ids, once looked up.
   *
   * @var int[]|null
   */
  private ?array $terms = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly StateInterface $state,
  ) {}

  /**
   * Narrows a Search API query to the samples or away from them.
   */
  public function alter(QueryInterface $query): void {
    if ($query->hasTag(self::SKIP_TAG)) {
      return;
    }
    [$samples, $pages] = $this->showcaseNodes();
    if (!$samples) {
      return;
    }
    $ids = $this->itemIds($query, $samples);
    if (!$ids) {
      return;
    }
    $onShowcase = array_intersect($this->excludedNodes($query->getConditionGroup()), $pages)
      || array_intersect($this->termValues($query, $query->getConditionGroup()), $this->sampleTerms());
    $query->addCondition('search_api_id', $ids, $onShowcase ? 'IN' : 'NOT IN');
  }

  /**
   * The nodes the showcase wrote: its samples and its pages.
   *
   * @return array{0: int[], 1: int[]}
   *   The sample node ids, then the showcase page ids.
   */
  private function showcaseNodes(): array {
    if ($this->nodes !== NULL) {
      return $this->nodes;
    }
    $this->nodes = [[], []];
    $field = (string) $this->state->get('icms_mcp.source_key_field', IcmsMcpOperations::DEFAULT_SOURCE_KEY_FIELD);
    $storage = $this->entityTypeManager->getStorage('node');
    foreach (['sample/', 'page/'] as $position => $kind) {
      try {
        $ids = $storage->getQuery()->accessCheck(FALSE)
          ->condition($field, ShowcaseBuilder::keyPrefix() . $kind, 'STARTS_WITH')
          ->execute();
      }
      catch (\Exception) {
        // No node bundle carries the source key yet: nothing to filter.
        return $this->nodes;
      }
      $this->nodes[$position] = array_map('intval', array_values($ids));
    }
    return $this->nodes;
  }

  /**
   * The Search API ids of the samples in the datasources of the query's index.
   *
   * @param \Drupal\search_api\Query\QueryInterface $query
   *   The query whose index is searched.
   * @param int[] $samples
   *   The sample node ids.
   *
   * @return string[]
   *   Ids like `entity:node/12:de`, one per translation.
   */
  private function itemIds(QueryInterface $query, array $samples): array {
    $ids = [];
    $datasources = $query->getIndex()->getDatasourceIds();
    if (in_array('entity:node', $datasources, TRUE)) {
      foreach ($this->entityTypeManager->getStorage('node')->loadMultiple($samples) as $node) {
        foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
          $ids[] = 'entity:node/' . $node->id() . ':' . $langcode;
        }
      }
    }
    if (in_array('entity:paragraph', $datasources, TRUE) && $this->entityTypeManager->hasDefinition('paragraph')) {
      $storage = $this->entityTypeManager->getStorage('paragraph');
      $paragraphs = $storage->getQuery()->accessCheck(FALSE)
        ->condition('parent_type', 'node')
        ->condition('parent_id', array_map('strval', $samples), 'IN')
        ->execute();
      foreach ($storage->loadMultiple($paragraphs) as $paragraph) {
        foreach (array_keys($paragraph->getTranslationLanguages()) as $langcode) {
          $ids[] = 'entity:paragraph/' . $paragraph->id() . ':' . $langcode;
        }
      }
    }
    return $ids;
  }

  /**
   * Node ids the query leaves out by a `nid <> …` or `nid NOT IN …` condition.
   *
   * @return int[]
   *   The node ids.
   */
  private function excludedNodes(ConditionGroupInterface $group): array {
    $nodes = [];
    foreach ($group->getConditions() as $condition) {
      if ($condition instanceof ConditionGroupInterface) {
        $nodes = array_merge($nodes, $this->excludedNodes($condition));
      }
      elseif ($condition instanceof ConditionInterface && $condition->getField() === 'nid'
        && in_array($condition->getOperator(), ['<>', 'NOT IN'], TRUE)) {
        $nodes = array_merge($nodes, array_map('intval', (array) $condition->getValue()));
      }
    }
    return $nodes;
  }

  /**
   * The term ids the query's conditions on taxonomy reference fields name.
   *
   * @return int[]
   *   The term ids.
   */
  private function termValues(QueryInterface $query, ConditionGroupInterface $group): array {
    $values = [];
    foreach ($group->getConditions() as $condition) {
      if ($condition instanceof ConditionGroupInterface) {
        $values = array_merge($values, $this->termValues($query, $condition));
      }
      elseif ($condition instanceof ConditionInterface && $this->referencesTerms($query, (string) $condition->getField())) {
        foreach ((array) $condition->getValue() as $value) {
          if (is_numeric($value)) {
            $values[] = (int) $value;
          }
        }
      }
    }
    return $values;
  }

  /**
   * Whether an index field holds taxonomy term references.
   */
  private function referencesTerms(QueryInterface $query, string $name): bool {
    $definition = $query->getIndex()->getField($name)?->getDataDefinition();
    if ($definition instanceof FieldItemDataDefinitionInterface) {
      return $definition->getFieldDefinition()->getSetting('target_type') === 'taxonomy_term';
    }
    return FALSE;
  }

  /**
   * The ids of the sample terms the builder made, in any vocabulary.
   *
   * @return int[]
   *   The term ids.
   */
  private function sampleTerms(): array {
    if ($this->terms !== NULL) {
      return $this->terms;
    }
    $this->terms = [];
    if (!$this->entityTypeManager->hasDefinition('taxonomy_term')) {
      return $this->terms;
    }
    $uuids = [];
    foreach (array_keys($this->entityTypeManager->getStorage('taxonomy_vocabulary')->loadMultiple()) as $vocabulary) {
      foreach (self::SAMPLE_TERM_NUMBERS as $number) {
        $uuids[] = ShowcaseBuilder::uuid("term:{$vocabulary}:{$number}");
      }
    }
    if ($uuids) {
      $this->terms = array_map('intval', array_values($this->entityTypeManager->getStorage('taxonomy_term')->getQuery()
        ->accessCheck(FALSE)->condition('uuid', $uuids, 'IN')->execute()));
    }
    return $this->terms;
  }

}
