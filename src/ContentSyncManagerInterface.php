<?php

namespace Drupal\content_sync;


/**
 * Interface ContentSyncManagerInterface.
 *
 * @package Drupal\content_sync
 */
interface ContentSyncManagerInterface {

  const DEFAULT_DIRECTORY = 'sync';

  /**
   * @return \Drupal\content_sync\Importer\ContentImporterInterface
   */
  public function getContentImporter();

  /**
   * @return \Drupal\content_sync\Exporter\ContentExporterInterface
   */
  public function getContentExporter();

  /**
   * @return \Symfony\Component\Serializer\Serializer
   */
  public function getSerializer();

  /**
   * @return \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  public function getEntityTypeManager();

  /**
   * Logs that entities of the given type are being skipped.
   *
   * Callers should log each skipped entity type once per operation, not once
   * per entity.
   *
   * @param string $entity_type_id
   *   The ID of the skipped entity type.
   *
   * @see \Drupal\content_sync\ContentSyncManager::isSupportedEntityType()
   */
  public function logUnsupportedEntityType(string $entity_type_id) : void;

}
