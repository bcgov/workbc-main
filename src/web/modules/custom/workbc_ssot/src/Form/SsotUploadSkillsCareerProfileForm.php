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
class SsotUploadSkillsCareerProfileForm extends SsotUploadFormBase {

  protected static string $id = 'skills';
  protected static string $title = 'Skills Data for Career Profiles';



  // The sheet has no reliable period cell: trust the year selected in the form.
  protected array $period = ['granularity' => 'year'];

  protected array $toc = [
    // @see https://github.com/bcgov/workbc-ssot/blob/master/migration/load/skills.load
    'skills' => [
      'sheet' => 'Sheet 1',
      'shape' => 'table',
      'range' => 'A2:G17641',
      'write' => 'replace',
      'fields' => [
        'noc' => [
          'type' => 'noc',
          'aggregate_validators' => [
            'coverage' => 'validateNocCoverage',
          ],
          'warn_only' => ['coverage']
        ],
        'noc_title' => ['type' => 'ignore'],
        'skills_competencies' => ['type' => 'skill'],
        'importance' => ['type' => 'num'],
        'importance_description' => ['type' => 'importance'],
        'proficiency' => ['type' => 'num'],
        'proficiency_description' => ['type' => 'proficiency'],
      ],
    ],
  ];

}
