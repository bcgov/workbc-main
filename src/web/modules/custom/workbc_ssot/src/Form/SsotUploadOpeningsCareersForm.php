<?php

namespace Drupal\workbc_ssot\Form;

/**
 * Upload form for the yearly Job Openings by Industry LMO data sheet.
 *
 * The workbook has one tab that feeds one SSoT dataset:
 * - "Career Profiles" -> openings_careers
 *
 * @package Drupal\workbc_ssot\Form
 */
class SsotUploadOpeningsCareersForm extends SsotUploadFormBase {

  protected static string $id = 'openings_careers';
  protected static string $title = 'B.C. Labour Market Outlook: Job Openings by Industry';
  protected string $label = 'B.C. Labour Market Outlook';
  protected ?string $author = '';

  protected bool $repo_default = FALSE;

  // The sheet has no reliable period cell: trust the year selected in the form.
  protected array $period = ['granularity' => 'year'];

  protected array $toc = [
    // @see https://github.com/bcgov/workbc-ssot/blob/master/migration/load/openings_careers.load
    'openings_careers' => [
      'sheet' => 'Career Profiles',
      'shape' => 'table',
      'range' => 'A5:Q515',
      'write' => 'replace',
      'fields' => [
        'noc' => ['type' => 'noc'],
        'description' => [],
        'industry_1_name' => ['type' => 'industry', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_1_percent' => [],
        'industry_1_openings' => ['type' => 'abs'],
        'industry_2_name' => ['type' => 'industry', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_2_percent' => ['validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_2_openings' => ['type' => 'abs', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_3_name' => ['type' => 'industry', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_3_percent' => ['validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_3_openings' => ['type' => 'abs', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_4_name' => ['type' => 'industry', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_4_percent' => ['validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_4_openings' => ['type' => 'abs', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_5_name' => ['type' => 'industry', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_5_percent' => ['validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'industry_5_openings' => ['type' => 'abs', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
      ],
    ],
  ];

}
