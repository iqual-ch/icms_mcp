<?php

declare(strict_types=1);

namespace Drupal\Tests\icms_mcp\Unit;

use Drupal\icms_mcp\Service\IcmsMcpOperations;
use Drupal\Tests\UnitTestCase;

/** @coversDefaultClass \Drupal\icms_mcp\Service\IcmsMcpOperations */
final class IcmsMcpSpacingEdgesTest extends UnitTestCase {

  /**
   * Option definitions as the catalog publishes them, for every bundle.
   */
  private static function definitions(?string $default = NULL): callable {
    return static fn (string $bundle): ?array => [
      'spacingBottom' => ['type' => 'radios', 'default' => $default, 'values' => ['none', 'small', 'large']],
    ];
  }

  private static function spec(string $color = '', string $bottom = 'none'): array {
    return [
      'type' => 'paragraph--icms_layout_text',
      'options' => array_filter(['colorScheme' => $color, 'spacingBottom' => $bottom]),
    ];
  }

  private static function bottoms(array $paragraphs): array {
    return array_map(static fn (array $spec): ?string => $spec['options']['spacingBottom'] ?? NULL, $paragraphs);
  }

  /** @covers ::closeOpenSpacingEdges */
  public function testTheLastParagraphKeepsBottomSpacing(): void {
    $out = IcmsMcpOperations::closeOpenSpacingEdges([self::spec(), self::spec()], self::definitions());
    self::assertSame(['none', 'small'], self::bottoms($out));
    self::assertSame('last', $out[1]['spacingAdjusted']['spacingBottom']['reason']);
    self::assertArrayNotHasKey('spacingAdjusted', $out[0], 'the next paragraph brings its own top spacing');
  }

  /** @covers ::closeOpenSpacingEdges */
  public function testAColourBandIsClosedWhereItEnds(): void {
    $out = IcmsMcpOperations::closeOpenSpacingEdges(
      [self::spec('light'), self::spec('light'), self::spec(), self::spec('', 'large')],
      self::definitions(),
    );
    // The first light paragraph continues into the second: one band.
    self::assertSame(['none', 'small', 'none', 'large'], self::bottoms($out));
    self::assertSame('colour-band-ends', $out[1]['spacingAdjusted']['spacingBottom']['reason']);
  }

  /** @covers ::closeOpenSpacingEdges */
  public function testTheBundleDefaultIsPreferredAndAnUnknownValueIsNeverWritten(): void {
    $out = IcmsMcpOperations::closeOpenSpacingEdges([self::spec()], self::definitions('large'));
    self::assertSame(['large'], self::bottoms($out));

    $none_only = static fn (string $bundle): ?array => ['spacingBottom' => ['values' => ['none']]];
    $out = IcmsMcpOperations::closeOpenSpacingEdges([self::spec()], $none_only);
    self::assertSame(['none'], self::bottoms($out));

    $no_schema = static fn (string $bundle): ?array => NULL;
    $out = IcmsMcpOperations::closeOpenSpacingEdges([self::spec()], $no_schema);
    self::assertSame(['none'], self::bottoms($out));
  }

}
