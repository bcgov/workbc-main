<?php

namespace Drupal\workbc_ssot\Form;

/**
 * Upload form for the yearly Skills Data for Career Profiles datasheet.
 *
 * The workbook has one tabs that feeds one SSoT dataset:
 * - "Sheet 1" -> skills
 *
 * @package Drupal\workbc_ssot\Form
 */
class SsotUploadWagesForm extends SsotUploadFormBase {

  protected static string $id = 'wages';
  protected static string $title = 'Wage Data';
  protected string $label = 'B.C. Labour Market Information Office, derived from 2025 Job Bank Wage data';


  // The sheet has no reliable period cell: trust the year selected in the form.
  protected array $period = ['granularity' => 'year'];

  protected array $toc = [
    // @see https://github.com/bcgov/workbc-ssot/blob/master/migration/load/wages.load
    'wages' => [
      'sheet' => 'Data Table',
      'shape' => 'table',
      'range' => 'A2:I513',
      'write' => 'replace',
      'fields' => [
        'noc' => ['type' => 'noc'],
        'occupation_title' => [],
        'esdc_wage_rate_low' => ['type' => 'num', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'esdc_wage_rate_median' => ['type' => 'num', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'esdc_wage_rate_high' => ['type' => 'num', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'hours_week' => ['type' => 'num', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'calculated_median_annual_salary_old' => ['type' => 'num', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'calculated_median_annual_salary' => ['type' => 'num', 'validators' => ['blank_if' => ['callback' => 'validateBlankIfNull']]],
        'source_information' => [],
      ],
    ],
  ];

}
