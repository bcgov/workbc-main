<?php

namespace Drupal\workbc_ssot\Form;

/**
 * Upload form for the yearly Top 10 Careers by Aggregate Industry datasheet.
 *
 * The workbook has one tabs that feeds one SSoT dataset:
 * - "Sheet1" -> high_opportunity_occupations
 *
 * @package Drupal\workbc_ssot\Form
 */
class SsotUploadOpeningsIndustryForm extends SsotUploadFormBase {

  protected static string $id = 'openings_industry';
  protected static string $title = 'Top 10 Careers by Aggregate Industry';

  // The sheet has no reliable period cell: trust the year selected in the form.
  protected array $period = ['granularity' => 'year'];

  protected array $toc = [
    // @see https://github.com/bcgov/workbc-ssot/blob/master/migration/load/openings_industry.load
    'openings_industry' => [
      'sheet' => 'Sheet 1',
      'shape' => 'table',
      'range' => 'A2:D181',
      'write' => 'replace',
      'fields' => [
        'industry' => ['type' => 'industry'],
        'noc' => ['type' => 'noc'],
        'description' => [],
        'openings' => ['type' => 'abs']
      ],
    ],
  ];


}
