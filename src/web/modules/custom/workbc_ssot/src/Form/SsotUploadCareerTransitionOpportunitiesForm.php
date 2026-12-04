<?php

namespace Drupal\workbc_ssot\Form;

/**
 * Upload form for the yearly Career Transition Opportunities data sheet.
 *
 * The workbook has one tab that feed four SSoT datasets:
 * - "Sheet 1" -> career_transition_opportunities
 *
 * @package Drupal\workbc_ssot\Form
 */
class SsotUploadCareerTransitionOpportunitiesForm extends SsotUploadFormBase {

  protected static string $id = 'career_transition_opportunities';
  protected static string $title = 'Career Transition Opportunities';
  protected string $label = '{year} Career Transition Opportunities';
  protected ?string $author = '';

  protected bool $repo_default = FALSE;

  // The sheet has no reliable period cell: trust the year selected in the form.
  protected array $period = ['granularity' => 'year'];

  protected array $toc = [
    // @see https://github.com/bcgov/workbc-ssot/blob/master/migration/load/career_transition_opportunities.load
    'career_transition_opportunities' => [
      'sheet' => 'Sheet 1',
      'shape' => 'table',
      'range' => 'A2:I',
      'write' => 'replace',
      'fields' => [
        'noc' => ['type' => 'noc'],
        'title' => [],
        'current_occupation' => ['type' => 'ignore'],
        'teer' => [],
        'option_noc' => ['type' => 'noc'],
        'option_title' => [],
        'option_teer' => [],
        'distance' => ['type' => 'num'],
        'similarity' => [],
      ],
    ],
  ];

}
