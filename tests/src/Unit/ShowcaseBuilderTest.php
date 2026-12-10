<?php

declare(strict_types=1);

namespace Drupal\Tests\icms_mcp\Unit;

use Drupal\icms_mcp\Showcase\ShowcaseBuilder;
use Drupal\Tests\UnitTestCase;

/** @coversDefaultClass \Drupal\icms_mcp\Showcase\ShowcaseBuilder */
final class ShowcaseBuilderTest extends UnitTestCase {

  /**
   * One section per value that changes the layout, one option at a time.
   *
   * @covers ::sections
   */
  public function testEachLayoutValueGetsOneSection(): void {
    $sections = ShowcaseBuilder::sections([
      'teaserVariant' => [
        'type' => 'radios',
        'default' => 'teaser',
        'values' => ['spotlight', 'teaser', 'text'],
        'label' => 'Teaser variant',
        'valueLabels' => ['spotlight' => 'Spotlight card', 'teaser' => 'Teaser card', 'text' => 'Text card'],
      ],
      'slider' => ['type' => 'checkbox', 'default' => FALSE, 'values' => [TRUE, FALSE], 'label' => 'Slider', 'group' => 'Slider'],
      'sliderColumns' => ['type' => 'number', 'default' => 1, 'values' => [1, 2], 'label' => 'Columns', 'group' => 'Slider'],
    ]);

    self::assertSame(
      [
        ['label' => 'Default', 'options' => []],
        ['label' => 'Slider: on', 'options' => ['slider' => '1']],
        // Columns only show while the slider of the same group is on.
        ['label' => 'Columns: 2', 'options' => ['sliderColumns' => '2', 'slider' => '1']],
        ['label' => 'Teaser variant: Spotlight card', 'options' => ['teaserVariant' => 'spotlight']],
        ['label' => 'Teaser variant: Text card', 'options' => ['teaserVariant' => 'text']],
      ],
      $sections,
    );
  }

  /**
   * Every colour and spacing is shown too, after the layout values.
   *
   * @covers ::sections
   */
  public function testColoursAndSpacingsFollowTheLayoutValues(): void {
    $sections = ShowcaseBuilder::sections([
      'colorScheme' => ['type' => 'radios', 'default' => 'none', 'values' => ['accent', 'dark', 'none'], 'label' => 'Color', 'displayAs' => 'colors'],
      'spacingTop' => ['type' => 'radios', 'default' => 'small', 'values' => ['large', 'none', 'small'], 'group' => 'Spacing'],
      'width' => ['type' => 'radios', 'default' => 'wide', 'values' => ['narrow', 'wide'], 'label' => 'Width'],
    ]);

    self::assertSame(
      [
        ['label' => 'Default', 'options' => []],
        ['label' => 'Width: narrow', 'options' => ['width' => 'narrow']],
        ['label' => 'Color: accent', 'options' => ['colorScheme' => 'accent']],
        ['label' => 'Color: dark', 'options' => ['colorScheme' => 'dark']],
        ['label' => 'spacingTop: large', 'options' => ['spacingTop' => 'large']],
        ['label' => 'spacingTop: none', 'options' => ['spacingTop' => 'none']],
      ],
      $sections,
    );
    self::assertSame([['label' => 'Default', 'options' => []]], ShowcaseBuilder::sections([]));
  }

  /**
   * The sample video ships with the module, as a small MP4.
   */
  public function testTheSampleVideoIsShipped(): void {
    $path = dirname(__DIR__, 3) . '/resources/showcase/sample-video.mp4';
    self::assertFileExists($path);
    self::assertSame('ftyp', substr((string) file_get_contents($path), 4, 4));
    self::assertLessThan(100 * 1024, filesize($path));
  }

  /**
   * A second run finds what the first one wrote.
   *
   * @covers ::uuid
   * @covers ::slug
   * @covers ::keyPrefix
   */
  public function testNamesAreStable(): void {
    self::assertSame(ShowcaseBuilder::uuid('media:1'), ShowcaseBuilder::uuid('media:1'));
    self::assertNotSame(ShowcaseBuilder::uuid('media:1'), ShowcaseBuilder::uuid('media:2'));
    self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-3[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/', ShowcaseBuilder::uuid('menu:root'));
    self::assertSame('icms-layout-text-media', ShowcaseBuilder::slug('icms_layout_text_media'));
    self::assertSame('https://icms-showcase.invalid/', ShowcaseBuilder::keyPrefix());
  }

}
