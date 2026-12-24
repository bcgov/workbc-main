<?php

namespace Drupal\workbc_ssot;

/**
 * Measures PHP memory use and elapsed time for upload processing stages.
 */
final class SsotUploadMemory {

  /**
   * Runs an upload stage and logs its peak PHP memory use and duration.
   *
   * @param string $stage
   *   Machine-readable stage name.
   * @param callable $operation
   *   The operation to measure.
   * @param array $context
   *   Datasheet, attempt, endpoint and row-count details.
   *
   * @return mixed
   *   The operation's return value.
   */
  public static function measure(string $stage, callable $operation, array $context = []): mixed {
    $baseline_used = memory_get_usage();
    $baseline_allocated = memory_get_usage(TRUE);
    memory_reset_peak_usage();
    $started = hrtime(TRUE);

    try {
      return $operation();
    }
    finally {
      $peak_used = memory_get_peak_usage();
      $peak_allocated = memory_get_peak_usage(TRUE);
      $elapsed_ms = (hrtime(TRUE) - $started) / 1_000_000;
      $memory_limit = ini_get('memory_limit');
      $rows = $context['rows'] ?? 'unknown';
      if ($rows instanceof \Closure) {
        $rows = $rows();
      }

      \Drupal::logger('workbc')->info(
        'SSoT upload memory @stage for @datasheet (attempt @attempt, endpoint @endpoint, @rows rows): PHP used baseline @used_baseline B, peak @used_peak B (+@used_delta B); allocated baseline @allocated_baseline B, peak @allocated_peak B (+@allocated_delta B); memory_limit @memory_limit; elapsed @elapsed_ms ms.',
        [
          '@stage' => $stage,
          '@datasheet' => $context['datasheet'] ?? 'unknown',
          '@attempt' => $context['attempt'] ?? 'not recorded',
          '@endpoint' => $context['endpoint'] ?? 'all',
          '@rows' => $rows,
          '@used_baseline' => $baseline_used,
          '@used_peak' => $peak_used,
          '@used_delta' => max(0, $peak_used - $baseline_used),
          '@allocated_baseline' => $baseline_allocated,
          '@allocated_peak' => $peak_allocated,
          '@allocated_delta' => max(0, $peak_allocated - $baseline_allocated),
          '@memory_limit' => $memory_limit === FALSE ? 'unknown' : $memory_limit,
          '@elapsed_ms' => number_format($elapsed_ms, 2, '.', ''),
        ]
      );
    }
  }

}
