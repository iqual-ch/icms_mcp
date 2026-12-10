<?php

declare(strict_types=1);

namespace Drupal\Tests\icms_mcp\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\icms_mcp\Showcase\ShowcaseBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\system\Entity\Menu;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * The showcase shows a video file where a layout takes one.
 *
 * A media field that takes photos and video files gets a section with the
 * sample video the module ships. The video is made once, found again on the
 * next run and removed with the rest of the showcase.
 *
 * The import needs icms_core_logic, which is not a Composer dependency of
 * this module: run the test from an ICMS project.
 *
 * @group icms_mcp
 */
class ShowcaseBuilderVideoTest extends KernelTestBase {

  use MediaTypeCreationTrait;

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

  private const LAYOUT = 'icms_layout_media';

  private const MEDIA_FIELD = 'field_icms_media_elements';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'link',
    'media',
    'menu_link_content',
    'node',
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
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('paragraphs_blokkli_edit_state');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['language', 'media', 'icms_mcp']);

    $this->createMediaType('image', ['id' => 'image']);
    $this->createMediaType('video_file', ['id' => 'video', 'label' => 'Video']);
    FieldStorageConfig::create([
      'field_name' => 'field_caption',
      'entity_type' => 'media',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_caption',
      'entity_type' => 'media',
      'bundle' => 'image',
    ])->save();

    NodeType::create(['type' => 'icms_page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => self::LAYOUT, 'label' => 'Media'])->save();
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
    FieldStorageConfig::create([
      'field_name' => self::MEDIA_FIELD,
      'entity_type' => 'paragraph',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'media'],
    ])->save();
    FieldConfig::create([
      'field_name' => self::MEDIA_FIELD,
      'entity_type' => 'paragraph',
      'bundle' => self::LAYOUT,
      'label' => 'Media elements',
      'settings' => ['handler_settings' => ['target_bundles' => ['image' => 'image', 'video' => 'video']]],
    ])->save();
    Menu::create(['id' => 'main', 'label' => 'Main'])->save();
    // The import logs each pivot to private files; not needed here.
    $this->container->get('state')->set('icms_mcp.log_pivots', FALSE);

    $this->builder = $this->container->get('icms_mcp.showcase_builder');
  }

  /**
   * A layout that takes a video file gets a section that shows the sample.
   */
  public function testVideoSectionShowsTheShippedVideo(): void {
    $result = $this->builder->build(['samples' => FALSE]);

    $this->assertSame('ok', $result['status']);
    $this->assertSame([], $result['warnings']);
    $video = $this->sampleVideo();
    $this->assertInstanceOf(MediaInterface::class, $video);
    $this->assertSame('video', $video->bundle());
    $file = $video->get($video->getSource()->getConfiguration()['source_field'])->entity;
    $this->assertSame('public://icms-showcase/sample-video.mp4', $file->getFileUri());
    $this->assertFileEquals(dirname(__DIR__, 3) . '/resources/showcase/sample-video.mp4', $file->getFileUri());

    // The default section shows photos, the section of the video type the
    // video alone.
    $sections = $this->mediaBundlesPerSection((int) $result['pages'][0]['nid']);
    $this->assertSame(2, $result['pages'][0]['sections']);
    $this->assertSame([['image', 'image', 'image'], ['video']], $sections);
  }

  /**
   * A second run finds the video again; delete removes it with its file.
   */
  public function testVideoIsMadeOnceAndRemoved(): void {
    $this->builder->build(['samples' => FALSE]);
    $mid = (int) $this->sampleVideo()->id();
    $fid = (int) $this->sampleVideo()->get('field_media_video_file')->target_id;

    $second = $this->builder->build(['samples' => FALSE]);
    $this->assertSame('unchanged', $second['pages'][0]['action']);
    $this->assertSame($mid, (int) $this->sampleVideo()->id());
    $this->assertCount(1, $this->container->get('entity_type.manager')->getStorage('media')->loadByProperties(['bundle' => 'video']));

    $this->builder->delete();
    $this->assertNull($this->sampleVideo());
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('file')->load($fid));
  }

  /**
   * Sample media of a type with a caption field carry a caption.
   *
   * Media of an earlier run get theirs on the next one; a type without the
   * field is left as it is.
   */
  public function testSampleMediaHaveCaptions(): void {
    $this->builder->build(['samples' => FALSE]);
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $image = static function () use ($storage): MediaInterface {
      $storage->resetCache();
      $media = $storage->loadByProperties(['uuid' => ShowcaseBuilder::uuid('media:2')]);
      return reset($media);
    };
    $this->assertSame('Caption of sample image 2', $image()->get('field_caption')->value);
    $this->assertFalse($this->sampleVideo()->hasField('field_caption'));

    $image()->set('field_caption', NULL)->save();
    $this->builder->build(['samples' => FALSE]);
    $this->assertSame('Caption of sample image 2', $image()->get('field_caption')->value);

    $image()->set('field_caption', 'Written by an editor')->save();
    $this->builder->build(['samples' => FALSE]);
    $this->assertSame('Written by an editor', $image()->get('field_caption')->value);
  }

  /**
   * A video type that takes no MP4 shows a video the site already has.
   */
  public function testOtherVideoTypeFallsBackToExistingMedia(): void {
    FieldConfig::loadByName('media', 'video', 'field_media_video_file')->setSetting('file_extensions', 'webm')->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $own = $storage->create(['bundle' => 'video', 'name' => 'A video of the site', 'status' => 1]);
    $own->save();
    $result = $this->builder->build(['samples' => FALSE]);

    $this->assertNull($this->sampleVideo());
    $this->assertSame([['image', 'image', 'image'], ['video']], $this->mediaBundlesPerSection((int) $result['pages'][0]['nid']));
  }

  /**
   * The video the showcase made, if it made one.
   */
  private function sampleVideo(): ?MediaInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $storage->resetCache();
    $media = $storage->loadByProperties(['uuid' => ShowcaseBuilder::uuid('media:video:1')]);
    return reset($media) ?: NULL;
  }

  /**
   * The media bundles each section of a showcase page references.
   *
   * @return array<int, string[]>
   *   One list of media bundles per layout paragraph, in page order.
   */
  private function mediaBundlesPerSection(int $nid): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $sections = [];
    foreach ($storage->load($nid)->get('field_icms_paragraphs')->referencedEntities() as $paragraph) {
      $sections[] = array_map(static fn(MediaInterface $media): string => $media->bundle(), $paragraph->get(self::MEDIA_FIELD)->referencedEntities());
    }
    return $sections;
  }

}
