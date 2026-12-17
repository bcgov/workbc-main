<?php

namespace Drupal\workbc_ssot\Form;

/**
 * Upload form for the yearly High Opportunity Occupations (HOO) datasheet.
 *
 * The workbook has one tabs that feeds one SSoT dataset:
 * - "Regional Profiles - LMO" -> regional_labour_market_outlook
 * - "Top Occupation" -> regional_top_occupations
 *
 * @package Drupal\workbc_ssot\Form
 */
class SsotUploadRegionalProfileForm extends SsotUploadFormBase {

  protected static string $id = 'regional_profile';
  protected static string $title = 'B.C. Labour Market Outlook: Regional Profile';
  protected string $label = 'B.C. Labour Market Outlook';


  // The sheet has no reliable period cell: trust the year selected in the form.
  protected array $period = ['granularity' => 'year'];

  protected array $toc = [
    // @see https://github.com/bcgov/workbc-ssot/blob/master/migration/load/regional_labour_market_outlook.load
    'regional_labour_market_outlook' => [
      'sheet' => 'Regional Profiles - LMO',
      'shape' => 'table',
      'range' => 'A5:L12',
      'write' => 'replace',
      'fields' => [
        'region' => [
          'type' => 'region',
          'aggregate_validators' => [
            'coverage' => 'validateRegionCoverage',
          ],
        ],
        'job_openings_first5y' => ['type' => 'abs'],
        'job_openings_second5y' => ['type' => 'abs'],
        'job_openings_10y' => ['type' => 'abs'],
        'replacement_of_retiring_workers_openings' => ['type' => 'abs'],
        'replacement_of_retiring_workers_pct' => ['type' => 'pct'],
        'new_jobs_due_to_economic_growth_openings' => ['type' => 'abs'],
        'new_jobs_due_to_economic_growth_pct' => ['type' => 'pct'],
        'forecasted_total_employment_growth_10y' => ['type' => 'abs'],
        'forecasted_annual_employment_growth_rate' => ['type' => 'chg_pct'],
        'forecasted_employment_growth_rate_first5y' => ['type' => 'chg_pct'],
        'forecasted_employment_growth_rate_second5y' => ['type' => 'chg_pct'],
      ],
    ],
    // @see https://github.com/bcgov/workbc-ssot/blob/master/migration/load/regional_top_occupations.load
    'regional_top_occupations' => [
      'sheet' => 'Top Occupation',
      'shape' => 'table',
      'range' => 'A4:D73',
      'write' => 'replace',
      'fields' => [
        'noc' => ['type' => 'noc'],
        'occupation' => [],
        'openings' => ['type' => 'abs'],
        'region' => ['type' => 'region'],
      ],
    ],
  ];

}
