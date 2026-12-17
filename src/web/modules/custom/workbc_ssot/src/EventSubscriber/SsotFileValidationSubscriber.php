<?php

namespace Drupal\workbc_ssot\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Validation\ConstraintManager;
use Drupal\file\Validation\FileValidationEvent;
use Drupal\filehash\EventSubscriber\FileValidationSubscriber;
use Drupal\workbc_ssot\SsotUploadForms;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Skips the filehash duplicate-file check on SSoT upload form routes.
 *
 * When the site-wide "Disallow duplicate files" setting is enabled, filehash
 * rejects any uploaded file whose hash matches a permanent file already in the
 * database. SSoT spreadsheets are legitimately uploaded more than once (e.g.
 * to fix validation errors or to re-run an upload), so the check is skipped on
 * the upload form routes. This decorates filehash's subscriber rather than
 * stopping the event so that other file validations are unaffected.
 */
class SsotFileValidationSubscriber extends FileValidationSubscriber {

  /**
   * Constructs the SsotFileValidationSubscriber.
   */
  public function __construct(
    ConfigFactoryInterface $configFactory,
    ConstraintManager $constraintManager,
    ValidatorInterface $validator,
    protected RouteMatchInterface $routeMatch,
  ) {
    parent::__construct($configFactory, $constraintManager, $validator);
  }

  /**
   * {@inheritdoc}
   */
  public function onFileValidation(FileValidationEvent $event): void {
    $route_name = $this->routeMatch->getRouteName();
    if ($route_name !== NULL && array_key_exists($route_name, SsotUploadForms::definitions())) {
      return;
    }
    parent::onFileValidation($event);
  }

}
