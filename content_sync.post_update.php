<?php

/**
 * @file
 * Post update functions for Content Sync.
 */

use Drupal\content_sync\ContentSyncManager;

/**
 * Remove snapshot rows for entities without UUIDs.
 *
 * Entity types without a "uuid" entity key used to share a single
 * "<entity_type>.<bundle>." row in the snapshot table, overwritten by each of
 * their entities. Such types are no longer tracked, so drop those rows; the
 * next export then removes the matching files from the sync directory.
 *
 * Rows are deleted by their exact collection and name, so that each delete
 * uses the table's primary key instead of scanning the whole table.
 */
function content_sync_post_update_remove_uuidless_snapshot_rows() {
  $database = \Drupal::database();
  if (!$database->schema()->tableExists('cs_db_snapshot')) {
    return t('No snapshot table; nothing to remove.');
  }

  $bundle_info = \Drupal::service('entity_type.bundle.info');
  $deleted = 0;
  foreach (\Drupal::entityTypeManager()->getDefinitions() as $entity_type_id => $entity_type) {
    if (ContentSyncManager::isSupportedEntityType($entity_type)) {
      continue;
    }
    foreach (array_keys($bundle_info->getBundleInfo($entity_type_id)) as $bundle) {
      $collection = "{$entity_type_id}.{$bundle}";
      $deleted += $database->delete('cs_db_snapshot')
        ->condition('collection', $collection)
        ->condition('name', "{$collection}.")
        ->execute();
    }
  }

  return \Drupal::translation()->formatPlural(
    $deleted,
    'Removed 1 snapshot row without a UUID.',
    'Removed @count snapshot rows without a UUID.'
  );
}
