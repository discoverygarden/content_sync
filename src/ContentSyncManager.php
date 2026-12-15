<?php

namespace Drupal\content_sync;

use Drupal\content_sync\DependencyResolver\ImportQueueResolver;
use Drupal\content_sync\DependencyResolver\ExportQueueResolver;
use Drupal\content_sync\Exporter\ContentExporterInterface;
use Drupal\content_sync\Importer\ContentImporterInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\Serializer;

class ContentSyncManager implements ContentSyncManagerInterface {

  const DELIMITER = '.';

  /**
   * @var \Symfony\Component\Serializer\Serializer
   */
  protected $serializer;

  /**
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * @var \Drupal\content_sync\Exporter\ContentExporterInterface
   */
  protected $contentExporter;

  /**
   * @var \Drupal\content_sync\Importer\ContentImporterInterface
   */
  protected $contentImporter;

  /**
   * The content_sync logger channel.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * ContentSyncManager constructor.
   *
   * @param \Symfony\Component\Serializer\Serializer $serializer
   *   The serializer.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\content_sync\Exporter\ContentExporterInterface $content_exporter
   *   The content exporter.
   * @param \Drupal\content_sync\Importer\ContentImporterInterface $content_importer
   *   The content importer.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The content_sync logger channel. Optional, so that a container cached
   *   before this argument was added, and subclasses that don't pass it, keep
   *   working; falls back to the content_sync channel.
   */
  public function __construct(Serializer $serializer, EntityTypeManagerInterface $entity_type_manager, ContentExporterInterface $content_exporter, ContentImporterInterface $content_importer, ?LoggerInterface $logger = NULL) {
    $this->serializer = $serializer;
    $this->entityTypeManager = $entity_type_manager;
    $this->contentExporter = $content_exporter;
    $this->contentImporter = $content_importer;
    $this->logger = $logger ?? \Drupal::logger('content_sync');
  }

  /**
   * @return \Drupal\content_sync\Exporter\ContentExporterInterface
   */
  public function getContentExporter() {
    return $this->contentExporter;
  }

  /**
   * @return \Drupal\content_sync\Importer\ContentImporterInterface
   */
  public function getContentImporter() {
    return $this->contentImporter;
  }


  /**
   * @param $file_names
   * @param $directory
   *
   * @return array
   */
  public function generateImportQueue($file_names, $directory) {
    $queue = [];
    $skipped = [];
    $unknown = [];
    foreach ($file_names as $file) {
      $ids = explode('.', $file);
      list($entity_type_id, $bundle, $uuid) = $ids + ['', '', ''];
      $file_path = $directory . "/" . $entity_type_id . "/" . $bundle . "/" . $file . ".yml";
      if (!file_exists($file_path) || !$this->isValidFilename($file)) {
        continue;
      }
      $definition = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
      if (!$definition) {
        $unknown[$entity_type_id] = $entity_type_id;
        continue;
      }
      if (!static::isSupportedEntityType($definition)) {
        $skipped[$entity_type_id] = $entity_type_id;
        continue;
      }
      $content = file_get_contents($file_path);
      $format = $this->contentImporter->getFormat();
      $decoded_entity = $this->serializer->decode($content, $format);
      $decoded_entities[$file] = $decoded_entity;
    }
    foreach ($unknown as $entity_type_id) {
      $this->logger->warning('Skipping entity type {entity_type}: it does not exist. The module providing it might not be enabled.', [
        'entity_type' => $entity_type_id,
      ]);
    }
    foreach ($skipped as $entity_type_id) {
      $this->logUnsupportedEntityType($entity_type_id);
    }
    if (!empty($decoded_entities)) {
      $resolver = new ImportQueueResolver();
      $queue = $resolver->resolve($decoded_entities);
    }
    return $queue;
  }

  /**
   * @param $file_names
   * @param $directory
   *
   * @return array
   */
  public function generateExportQueue($decoded_entities, $visited, $serializer_context = []) {
    $queue = [];
    if (!empty($decoded_entities)) {
      $resolver = new ExportQueueResolver();
      $queue = $resolver->resolve($decoded_entities, $visited, $serializer_context);
    }
    return $queue;
  }

  /**
   * @return \Symfony\Component\Serializer\Serializer
   */
  public function getSerializer() {
    return $this->serializer;
  }

  /**
   * @return \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  public function getEntityTypeManager() {
    return $this->entityTypeManager;
  }

  /**
   * Checks whether content_sync can handle entities of the given type.
   *
   * Content entities are identified as "<entity_type>.<bundle>.<uuid>", so
   * only content entity types with a "uuid" entity key are supported. Entities
   * of types without one would all collide on the same identifier.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface|null $entity_type
   *   The entity type definition, or NULL if there is none.
   *
   * @return bool
   *   TRUE if entities of the type can be exported, imported and snapshotted;
   *   otherwise, FALSE.
   */
  public static function isSupportedEntityType(?EntityTypeInterface $entity_type) : bool {
    return $entity_type instanceof ContentEntityTypeInterface && $entity_type->hasKey('uuid');
  }

  /**
   * {@inheritdoc}
   */
  public function logUnsupportedEntityType(string $entity_type_id) : void {
    $this->logger->notice('Skipping entity type {entity_type}: it is not a content entity type with a "uuid" entity key.', [
      'entity_type' => $entity_type_id,
    ]);
  }

  /**
   * Checks filename structure
   *
   * @param $filename
   *
   * @return bool
   */
  protected function isValidFilename($filename) {
    $parts = explode(static::DELIMITER, $filename);
    return count($parts) === 3;
  }

}
