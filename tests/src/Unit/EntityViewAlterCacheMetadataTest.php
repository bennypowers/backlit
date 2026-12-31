<?php

declare(strict_types=1);

namespace Drupal\Tests\backlit\Unit;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\TestCase;

// The hook under test lives in backlit.module, which Drupal's test
// bootstrap does not load for unit tests of an uninstalled module.
require_once __DIR__ . '/../../../backlit.module';

/**
 * Pins the cache-metadata merge in backlit_entity_view_alter().
 *
 * Regression guard for the bug where CacheableMetadata::applyTo()
 * overwrote the build's accumulated #cache entries: node builds lost
 * their cache contexts, and the corrupted entries then failed the
 * page-level variation cache's consistency check with a LogicException,
 * 500ing every cached page that renders a node.
 *
 * @group backlit
 */
class EntityViewAlterCacheMetadataTest extends TestCase {

  /**
   * Set up a container whose config factory returns the given config.
   */
  private function setUpContainer(ImmutableConfig $config): void {
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('backlit.settings')->willReturn($config);

    $container = new ContainerBuilder();
    $container->set('config.factory', $configFactory);
    \Drupal::setContainer($container);
  }

  /**
   * Mock an ImmutableConfig carrying backlit's settings and cacheability.
   */
  private function mockConfig(array $settings, array $cacheTags = ['config:backlit.settings']): ImmutableConfig {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(
      static fn (string $key): mixed => $settings[$key] ?? NULL,
    );
    $config->method('getCacheContexts')->willReturn([]);
    $config->method('getCacheTags')->willReturn($cacheTags);
    $config->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    return $config;
  }

  /**
   * The merge must preserve contexts accumulated by earlier hooks.
   *
   * If the implementation regresses to a bare applyTo(), the
   * user.permissions and url.path contexts are dropped and this test
   * fails.
   */
  public function testMergePreservesExistingCacheContexts(): void {
    $this->setUpContainer($this->mockConfig(['render_mode' => 'response']));

    $build = [
      '#cache' => [
        'contexts' => ['user.permissions', 'url.path'],
        'tags' => ['node:1'],
        'max-age' => 300,
      ],
    ];

    backlit_entity_view_alter($build, $this->createMock(NodeInterface::class), $this->createMock(EntityViewDisplayInterface::class));

    $this->assertSame(
      ['user.permissions', 'url.path'],
      $build['#cache']['contexts'],
      'Pre-existing cache contexts must survive the config metadata merge',
    );
    $this->assertContains('node:1', $build['#cache']['tags']);
    $this->assertContains('config:backlit.settings', $build['#cache']['tags']);
    $this->assertSame(300, $build['#cache']['max-age'], 'The tighter max-age must win over the permanent config');
  }

  /**
   * A build with no #cache entry must still receive the config tag.
   */
  public function testBuildWithoutCacheEntryStillGetsConfigTag(): void {
    $this->setUpContainer($this->mockConfig(['render_mode' => 'response']));

    $build = [];

    backlit_entity_view_alter($build, $this->createMock(NodeInterface::class), $this->createMock(EntityViewDisplayInterface::class));

    $this->assertContains('config:backlit.settings', $build['#cache']['tags']);
  }

  /**
   * The merge applies in every render mode, not just post_render.
   *
   * The response-mode subscriber also reads backlit.settings, so the
   * config cacheability must land on the build regardless of mode.
   */
  public function testMergeAppliesInEveryRenderMode(): void {
    foreach (['response', 'post_render', 'bogus_mode'] as $mode) {
      $this->setUpContainer($this->mockConfig(['render_mode' => $mode]));

      $build = ['#cache' => ['contexts' => ['url.site'], 'tags' => [], 'max-age' => Cache::PERMANENT]];
      backlit_entity_view_alter($build, $this->createMock(NodeInterface::class), $this->createMock(EntityViewDisplayInterface::class));

      $this->assertContains('config:backlit.settings', $build['#cache']['tags'], "Config tag must land in render_mode=$mode");
    }
  }

  /**
   * Non-node entities must pass through untouched.
   */
  public function testNonNodeEntityIsUntouched(): void {
    $this->setUpContainer($this->mockConfig(['render_mode' => 'post_render']));

    $build = ['#cache' => ['contexts' => ['url.site'], 'tags' => ['taxonomy_term:1']]];

    backlit_entity_view_alter($build, $this->createMock(EntityInterface::class), $this->createMock(EntityViewDisplayInterface::class));

    $this->assertSame(['url.site'], $build['#cache']['contexts']);
    $this->assertSame(['taxonomy_term:1'], $build['#cache']['tags']);
  }

}
