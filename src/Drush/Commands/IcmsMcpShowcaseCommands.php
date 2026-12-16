<?php

declare(strict_types=1);

namespace Drupal\icms_mcp\Drush\Commands;

use Drupal\icms_mcp\Showcase\ShowcaseBuilder;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands that build and remove the component showcase.
 */
final class IcmsMcpShowcaseCommands extends DrushCommands {

  public function __construct(private readonly ShowcaseBuilder $builder) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self($container->get('icms_mcp.showcase_builder'));
  }

  /**
   * Build or refresh the component showcase the migration reads.
   */
  #[CLI\Command(name: 'icms-mcp:showcase', aliases: ['icms-mcp-showcase'])]
  #[CLI\Option(name: 'bundles', description: 'Comma-separated layout bundles to build (default: every layout the page type allows).')]
  #[CLI\Option(name: 'no-samples', description: 'Do not create the three sample nodes per content type.')]
  #[CLI\Option(name: 'force', description: 'Rewrite pages whose content did not change.')]
  #[CLI\Option(name: 'menu', description: 'Menu for the root link when the root page has none (default: the configured menu, then main).')]
  #[CLI\Usage(name: 'drush icms-mcp:showcase', description: 'One page per layout, one section per option value, below the root in icms_mcp.catalog_examples.')]
  #[CLI\Usage(name: 'drush icms-mcp:showcase --bundles=icms_layout_teasers,icms_layout_cards', description: 'Only these two pages.')]
  public function build(array $options = ['bundles' => '', 'no-samples' => FALSE, 'force' => FALSE, 'menu' => '']): void {
    $result = $this->builder->build([
      'bundles' => array_filter(array_map('trim', explode(',', (string) $options['bundles']))),
      'samples' => !$options['no-samples'],
      'force' => (bool) $options['force'],
      'menu' => (string) $options['menu'],
    ]);
    if (($result['status'] ?? '') !== 'ok') {
      throw new \RuntimeException((string) ($result['error'] ?? 'The showcase could not be built.'));
    }
    foreach ($result['samples'] as $bundle => $nids) {
      $this->output()->writeln(sprintf('Sample content  %-34s %d nodes', $bundle, count($nids)));
    }
    foreach ($result['pages'] as $page) {
      $this->output()->writeln(sprintf('%-15s %-34s %2d sections%s', $page['action'], $page['bundle'] . ($page['project'] ? ' (project)' : ''), $page['sections'], isset($page['reason']) ? '  ' . $page['reason'] : ''));
    }
    foreach ($result['warnings'] as $warning) {
      $this->logger()->warning($warning);
    }
    $this->output()->writeln(sprintf('Showcase root: %s (node %d, %s), %d sample images, list of pages %s.', $result['root']['path'], $result['root']['nid'], $result['langcode'], $result['images'], $result['root']['summary']));
    if ($result['root']['created']) {
      $this->output()->writeln('The root was created and icms_mcp.catalog_examples now points to it: export the configuration.');
    }
  }

  /**
   * Remove the showcase pages, sample nodes, sample images and menu links.
   */
  #[CLI\Command(name: 'icms-mcp:showcase-delete', aliases: ['icms-mcp-showcase-delete'])]
  #[CLI\Option(name: 'dry-run', description: 'Only count what would be removed.')]
  #[CLI\Usage(name: 'drush icms-mcp:showcase-delete', description: 'Remove everything icms-mcp:showcase wrote. Hand-built pages and migrated content are never touched.')]
  public function delete(array $options = ['dry-run' => FALSE]): void {
    $result = $this->builder->delete((bool) $options['dry-run']);
    $this->output()->writeln(sprintf(
      '%s %d nodes, %d menu links, %d media, %d files, %d terms.',
      $result['dry_run'] ? 'Would remove' : 'Removed',
      $result['nodes'], $result['menu_links'], $result['media'], $result['files'], $result['terms'],
    ));
  }

}
