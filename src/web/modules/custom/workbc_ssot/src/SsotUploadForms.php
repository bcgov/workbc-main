<?php

namespace Drupal\workbc_ssot;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\workbc_ssot\Form\SsotUploadCareerProfileForm;
use Drupal\workbc_ssot\Form\SsotUploadCareerTransitionOpportunitiesForm;
use Drupal\workbc_ssot\Form\SsotUploadHighOpportunityOccupationsForm;
use Drupal\workbc_ssot\Form\SsotUploadIndustryProfileForm;
use Drupal\workbc_ssot\Form\SsotUploadLabourForceSurveyForm;
use Drupal\workbc_ssot\Form\SsotUploadOpeningsIndustryForm;
use Drupal\workbc_ssot\Form\SsotUploadLmmuForm;
use Drupal\workbc_ssot\Form\SsotUploadOpeningsCareersForm;
use Drupal\workbc_ssot\Form\SsotUploadRegionalProfileForm;
use Drupal\workbc_ssot\Form\SsotUploadSkillsCareerProfileForm;
use Drupal\workbc_ssot\Form\SsotUploadWagesForm;
use Drupal\workbc_ssot\Routing\SsotUploadAccess;
use Symfony\Component\Routing\Route;

/**
 * Registers upload forms and their navigation and permission definitions.
 */
class SsotUploadForms {

  private const FORMS = [
    SsotUploadLmmuForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Labour Market Monthly Update.',
      'weight' => 60,
    ],
    SsotUploadIndustryProfileForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Labour Market Outlook: Industry Profile.',
      'weight' => 10,
    ],
    SsotUploadLabourForceSurveyForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Labour Force Survey.',
      'weight' => 50,
    ],
    SsotUploadHighOpportunityOccupationsForm::class => [
      'description' => 'Upload a new datasheet to the SSoT High Opportunity Occupations.',
      'weight' => 40,
    ],
    SsotUploadCareerProfileForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Labour Market Outlook: Career Profile.',
      'weight' => 0,
    ],
    SsotUploadCareerTransitionOpportunitiesForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Career Transition Opportunities.',
      'weight' => 30,
    ],
    SsotUploadOpeningsCareersForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Labour Market Outlook: Job Openings by Industry LMO.',
      'weight' => 20,
    ],
    SsotUploadOpeningsIndustryForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Top 10 Careers by Aggregate Industry.',
      'weight' => 70,
    ],
    SsotUploadRegionalProfileForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Labour Market Outlook: Regional Profile.',
      'weight' => 25,
    ],
    SsotUploadSkillsCareerProfileForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Skills Data for Career Profiles.',
      'weight' => 80,
    ],
    SsotUploadWagesForm::class => [
      'description' => 'Upload a new datasheet to the SSoT Wages Data.',
      'weight' => 90,
    ],
  ];

  /**
   * Returns registered forms keyed by their route names.
   */
  public static function definitions(): array {
    $definitions = [];
    foreach (self::FORMS as $class => $menu) {
      $name = $class::getUploadRouteName();
      if (isset($definitions[$name])) {
        throw new \LogicException("Duplicate SSoT upload route $name.");
      }

      $definitions[$name] = ['class' => $class] + $menu;
    }
    return $definitions;
  }

  /**
   * Finds a registered form by its datasheet ID.
   */
  public static function formClass(string $id): ?string {
    foreach (self::definitions() as $definition) {
      $class = $definition['class'];
      if ($class::getUploadId() === $id) {
        return $class;
      }
    }
    return NULL;
  }

  /**
   * Returns dynamically generated upload routes.
   */
  public function routes(): array {
    $routes = [];
    foreach (self::definitions() as $name => $definition) {
      $class = $definition['class'];
      $routes[$name] = new Route(
        '/admin/config/workbc/ssot/upload/' . str_replace('_', '-', $class::getUploadId()),
        ['_title' => $class::getUploadTitle(), '_form' => '\\' . $class],
        ['_custom_access' => '\\' . $class . '::access']
      );
    }
    return $routes;
  }

  /**
   * Returns dynamically generated sheet permissions.
   */
  public function permissions(): array {
    $permissions = [];
    foreach (self::definitions() as $definition) {
      $class = $definition['class'];
      $permissions[SsotUploadAccess::SHEET_PERMISSION_PREFIX . $class::getUploadId()] = [
        'title' => new TranslatableMarkup('Upload SSoT datasheet <em>@title</em>.', ['@title' => $class::getUploadTitle()]),
      ];
    }
    return $permissions;
  }

  /**
   * Returns the menu link definitions for the registered forms.
   */
  public static function menuLinks(): array {
    $links = [];
    foreach (self::definitions() as $name => $definition) {
      $class = $definition['class'];
      $links[$name] = [
        'title' => new TranslatableMarkup($class::getUploadTitle()),
        'description' => new TranslatableMarkup($definition['description']),
        'parent' => 'workbc_ssot.uploads',
        'route_name' => $name,
        'weight' => $definition['weight'],
        'provider' => 'workbc_ssot',
      ];
    }
    return $links;
  }

}
