<?php

/**
 * @file
 * Post update functions for Content Sync.
 */

/**
 * Remove snapshot rows for entities without UUIDs.
 *
 * Entity types without a "uuid" entity key used to share a single
 * "<entity_type>.<bundle>." row in the snapshot table, overwritten by each of
 * their entities. Such types are no longer tracked, so drop those rows; the
 * next export then removes the matching files from the sync directory.
 */
function content_sync_post_update_remove_uuidless_snapshot_rows() {
  $database = \Drupal::database();
  if (!$database->schema()->tableExists('cs_db_snapshot')) {
    return t('No snapshot table; nothing to remove.');
  }

  $deleted = $database->delete('cs_db_snapshot')
    ->condition('name', '%' . $database->escapeLike('.'), 'LIKE')
    ->execute();

  return \Drupal::translation()->formatPlural(
    $deleted,
    'Removed 1 snapshot row without a UUID.',
    'Removed @count snapshot rows without a UUID.'
  );
}
