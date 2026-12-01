<?php

declare(strict_types=1);

namespace Drupal\Tests\icms_mcp\Unit;

use Drupal\icms_mcp\Service\IcmsMcpOperations;
use Drupal\Tests\UnitTestCase;

/** @coversDefaultClass \Drupal\icms_mcp\Service\IcmsMcpOperations */
final class IcmsMcpMediaTermsTest extends UnitTestCase {

  private const AVAILABLE = [
    ['tid' => 4, 'uuid' => 'u-logo', 'name' => 'Logo'],
    ['tid' => 7, 'uuid' => 'u-staff', 'name' => 'Mitarbeitendenfoto'],
  ];

  /** @covers ::matchTerms */
  public function testATermIsMatchedByUuidThenByName(): void {
    self::assertSame([7, 4], IcmsMcpOperations::matchTerms(
      [['uuid' => 'u-staff', 'name' => 'renamed on the target'], ['name' => 'logo']],
      self::AVAILABLE,
    ));
  }

  /** @covers ::matchTerms */
  public function testAnUnknownTermIsLeftOutAndATermCountsOnce(): void {
    self::assertSame([4], IcmsMcpOperations::matchTerms(
      [['name' => 'Logo'], ['uuid' => 'u-logo'], ['name' => 'Produktbild']],
      self::AVAILABLE,
    ));
    self::assertSame([], IcmsMcpOperations::matchTerms([['name' => 'Produktbild']], self::AVAILABLE));
  }

}
