<?php

namespace Drupal\workbc_custom\Plugin\Block;

use Drupal\Core\Block\BlockBase;

/**
 * Provides the WorkBC social sharing bar.
 *
 * @Block(
 *   id = "workbc_social_sharing_bar",
 *   admin_label = @Translation("WorkBC social sharing bar"),
 *   category = @Translation("WorkBC"),
 * )
 */
class SocialSharingBarBlock extends BlockBase {

  /**
   * {@inheritdoc}
   */
  public function build() {
    return ['#theme' => 'workbc_social_sharing_bar'];
  }

}
