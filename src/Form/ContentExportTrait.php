<?php

namespace Drupal\content_sync\Form;

use Drupal\content_sync\ContentSyncManager;
use Drupal\content_sync\ContentSyncManagerInterface;
use Drupal\Core\Archiver\ArchiveTar;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\Core\Queue\DatabaseQueue;
use Drupal\Core\Site\Settings;
use Drupal\content_sync\Content\ContentDatabaseStorage;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Url;

/**
 * Defines the content export form.
 */
trait ContentExportTrait {

  /**
   * Define the export queue prefix.
   *
   * XXX: Would be a constant; however, traits are not allowed to define them.
   *
   * @return string
   *   The queue prefix to use.
   */
  public static function getExportQueuePrefix() {
    return 'content_sync_export';
  }

  /**
   * @var ArchiveTar
   */
  protected $archiver;

  /**
   * The queue in which to keep the items to export prior to processing.
   *
   * @var \Drupal\Core\Queue\QueueInterface
   */
  protected $exportQueue;

  /**
   * The name of the export queue.
   *
   * Unset for batches created before it was tracked, which then claim items
   * one at a time.
   *
   * @var string|null
   */
  protected ?string $exportQueueName;

  /**
   * Lazy accessor for the export queue.
   *
   * @return \Drupal\Core\Queue\QueueInterface
   *   The export queue.
   */
  public function getExportQueue() {
    if (!isset($this->exportQueue)) {
      $uuid = \Drupal::service('uuid')->generate();
      $this->exportQueueName = static::getExportQueuePrefix() . ":{$uuid}";
      $this->exportQueue = \Drupal::queue($this->exportQueueName, TRUE);
    }
    return $this->exportQueue;
  }

  /**
   * @param $entities
   *
   * @param $serializer_context
   * export_type:
   * Tar -> YML to Tar file
   * Snapshot -> YML to content_sync table.
   * Directory -> YML to content_sync_directory_entities
   *
   * content_sync_directory:
   * path for the content sync directory.
   *
   * content_sync_directory_entities:
   * path for the content sync entities directory.
   *
   * content_sync_directory_files:
   * path to store media/files.
   *
   * content_sync_file_base_64:
   * Include file as a data in the YAML.
   *
   * @return array
   */
  public function generateExportBatch(iterable $entities = [], array $serializer_context = []) {
    if (!isset($serializer_context['content_sync_directory'])) {
      $serializer_context['content_sync_directory'] = content_sync_get_content_directory(ContentSyncManagerInterface::DEFAULT_DIRECTORY);
    }
    $serializer_context['content_sync_directory_entities'] = $serializer_context['content_sync_directory'] . "/entities";
    if (isset($serializer_context['include_files'])){
      if ($serializer_context['include_files'] == 'folder'){
        $serializer_context['content_sync_directory_files'] = $serializer_context['content_sync_directory'] . "/files";
      }
      if ($serializer_context['include_files'] == 'base64') {
        $serializer_context['content_sync_file_base_64'] = TRUE;
      }
      unset($serializer_context['include_files']);
    }

    //Set batch operations by entity type/bundle
    $operations = [];
    $operations[] = [[$this, 'generateSiteUUIDFile'], [$serializer_context]];
    foreach ($entities as $entity) {
      $this->getExportQueue()->createItem($entity);
    }
    $operations[] = [
      [$this, 'processContentExportFiles'],
      [$serializer_context],
    ];

    //Set Batch
    $batch = [
      'operations' => $operations,
      'title' => $this->t('Exporting content'),
      'init_message' => $this->t('Starting content export.'),
      'progress_message' => $this->t('Completed @current step of @total.'),
      'error_message' => $this->t('Content export has encountered an error.'),
    ];
    if (isset($serializer_context['export_type'])
      && $serializer_context['export_type'] == 'tar') {
      $batch['finished'] = [$this,'finishContentExportBatch'];
    }
    return $batch;
  }

  /**
   * Helper; split an identifier into its parts.
   *
   * @param string $name
   *   The identifier to split; something like: "entity_type.bundle.uuid".
   *
   * @return string[]
   *   An associative array containing:
   *   - entity_type: The type of entity.
   *   - entity_uuid: The UUID of the identified entity.
   */
  protected static function exportSplitName($name) {
    [$entity_type, , $entity_uuid] = explode('.', $name);
    return compact('entity_type', 'entity_uuid');
  }

  /**
   * Gets the number of export queue items to process per batch callback.
   *
   * Set with the CONTENT_SYNC_EXPORT_CHUNK_SIZE environment variable, or the
   * "content_sync_export_chunk_size" setting in settings.php; the environment
   * variable wins, so it can be set for a single drush invocation. Defaults to
   * 1.
   *
   * @return int
   *   The chunk size; at least 1.
   */
  public static function getExportChunkSize() : int {
    $size = getenv('CONTENT_SYNC_EXPORT_CHUNK_SIZE');
    if ($size === FALSE || $size === '') {
      $size = Settings::get('content_sync_export_chunk_size', 1);
    }
    return max(1, (int) $size);
  }

  /**
   * Processes the content archive export batch.
   *
   * Each call handles a chunk of queue items (see ::getExportChunkSize()): the
   * chunk is claimed in bulk, its entities (and the entities they reference)
   * are loaded together, and the whole chunk is written in one transaction, so
   * a failure releases the chunk's claims instead of leaving them leased.
   *
   * @param array $serializer_context
   *   The serializer context.
   * @param \DrushBatchContext|array $context
   *   The batch context.
   */
  public function processContentExportFiles(array $serializer_context = [], &$context = []) {
    //Initialize Batch
    if (!isset($context['sandbox']['progress'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['max'] = $this->exportQueue->numberOfItems();
      $context['sandbox']['dependencies'] = [];
      $context['sandbox']['exported'] = [];
    }

    $transaction = \Drupal::database()->startTransaction();
    try {
      $queue_items = $this->claimExportQueueItems(static::getExportChunkSize());
      if (!$queue_items) {
        $context['message'] = 'Nothing in queue...';
        return;
      }

      [$entities, $touched_types] = $this->loadExportEntities($queue_items, $context);
      foreach ($entities as $entity) {
        $this->exportEntityToContext($entity, $serializer_context, $context);
      }

      $this->deleteExportQueueItems($queue_items);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    finally {
      // Commits, unless rolled back above.
      unset($transaction);
    }

    // Keep the worker's memory bounded: nothing in the next chunk needs this
    // chunk's entities.
    foreach ($touched_types as $entity_type_id) {
      $this->getEntityTypeManager()->getStorage($entity_type_id)->resetCache();
    }

    $context['sandbox']['progress'] += count($queue_items);
    $context['finished'] = $context['sandbox']['max'] > 0
                           && $context['sandbox']['progress'] < $context['sandbox']['max'] ?
                           $context['sandbox']['progress'] / $context['sandbox']['max'] : 1;
  }

  /**
   * Claims up to the given number of items from the export queue.
   *
   * For the database queue, the items are selected with one query and claimed
   * with one update; should another consumer have claimed any of them in the
   * meantime, falls back to claiming them one at a time. Other queue backends
   * get ::claimItem() called repeatedly.
   *
   * @param int $count
   *   The most items to claim.
   *
   * @return object[]
   *   The claimed queue items, in queue order.
   */
  protected function claimExportQueueItems(int $count) : array {
    // The lease only has to outlast processing the chunk.
    $lease_time = 30 * $count;

    if ($count > 1 && $this->exportQueue instanceof DatabaseQueue && isset($this->exportQueueName)) {
      $database = \Drupal::database();
      $items = $database->queryRange('SELECT [data], [created], [item_id] FROM {' . DatabaseQueue::TABLE_NAME . '} q WHERE [expire] = 0 AND [name] = :name ORDER BY [created], [item_id] ASC', 0, $count, [
        ':name' => $this->exportQueueName,
      ])->fetchAll();
      if (!$items) {
        return [];
      }

      $savepoint = $database->startTransaction();
      $claimed = $database->update(DatabaseQueue::TABLE_NAME)
        ->fields(['expire' => \Drupal::time()->getCurrentTime() + $lease_time])
        ->condition('item_id', array_column($items, 'item_id'), 'IN')
        ->condition('expire', 0)
        ->execute();
      if ($claimed == count($items)) {
        unset($savepoint);
        foreach ($items as $item) {
          $item->data = unserialize($item->data);
        }
        return $items;
      }
      // Something else claimed some of them: undo, and claim one at a time.
      $savepoint->rollBack();
      unset($savepoint);
    }

    $items = [];
    while (count($items) < $count && ($item = $this->exportQueue->claimItem($lease_time))) {
      $items[] = $item;
    }
    return $items;
  }

  /**
   * Deletes processed items from the export queue.
   *
   * @param object[] $items
   *   The queue items, as claimed.
   */
  protected function deleteExportQueueItems(array $items) : void {
    if (count($items) > 1 && $this->exportQueue instanceof DatabaseQueue) {
      \Drupal::database()->delete(DatabaseQueue::TABLE_NAME)
        ->condition('item_id', array_column($items, 'item_id'), 'IN')
        ->execute();
      return;
    }
    array_map([$this->exportQueue, 'deleteItem'], $items);
  }

  /**
   * Loads the entities for a chunk of export queue items.
   *
   * Entities are loaded per entity type in one go, and so are the content
   * entities they reference, so that serializing them finds those in the
   * static entity cache instead of loading them one at a time.
   *
   * @param object[] $queue_items
   *   The claimed queue items.
   * @param \DrushBatchContext|array $context
   *   The batch context, to which errors are added.
   *
   * @return array
   *   An array containing:
   *   - The loaded entities, in queue order.
   *   - The IDs of the entity types loaded, to reset their static caches once
   *     the chunk is done.
   */
  protected function loadExportEntities(array $queue_items, &$context) : array {
    $by_type = [];
    foreach ($queue_items as $queue_item) {
      $item = $queue_item->data;
      if (!is_array($item)) {
        $item = static::exportSplitName($item);
      }
      $by_type[$item['entity_type']][$queue_item->item_id] = $item;
    }

    $entity_type_manager = $this->getEntityTypeManager();
    $instances = $entity_type_manager->getDefinitions();
    $loaded = [];
    $touched_types = [];
    foreach ($by_type as $entity_type => $items) {
      //Validate that it is a Content Entity
      if (!ContentSyncManager::isSupportedEntityType($instances[$entity_type] ?? NULL)) {
        $context['results']['errors'][] = $this->t('Entity type @type does not exist, is not a content entity type, or has no "uuid" entity key.', [
          '@type' => $entity_type,
        ]);
        continue;
      }
      $touched_types[$entity_type] = $entity_type;
      $storage = $entity_type_manager->getStorage($entity_type);

      $ids = array_filter(array_column($items, 'entity_id'), fn ($id) => $id !== NULL);
      $by_id = $ids ? $storage->loadMultiple(array_unique($ids)) : [];
      $by_uuid = [];
      $uuids = array_column($items, 'entity_uuid');
      if ($uuids) {
        foreach ($storage->loadByProperties(['uuid' => array_values(array_unique($uuids))]) as $entity) {
          $by_uuid[$entity->uuid()] = $entity;
        }
      }

      foreach ($items as $item_id => $item) {
        $entity = isset($item['entity_uuid']) ?
          ($by_uuid[$item['entity_uuid']] ?? NULL) :
          ($by_id[$item['entity_id']] ?? NULL);
        //Make sure the entity exist for import
        if (empty($entity)) {
          $entity_id = $item['entity_uuid'] ?? $item['entity_id'];
          $context['results']['errors'][] = $this->t('Entity does not exist:') . $entity_type . "(" . $entity_id . ")";
          continue;
        }
        $loaded[$item_id] = $entity;
      }
    }

    if (count($loaded) > 1) {
      $touched_types += $this->loadReferencedEntities($loaded);
    }

    // Back into queue order.
    $entities = [];
    foreach ($queue_items as $queue_item) {
      if (isset($loaded[$queue_item->item_id])) {
        $entities[] = $loaded[$queue_item->item_id];
      }
    }
    return [$entities, $touched_types];
  }

  /**
   * Loads the content entities referenced by the given entities, in bulk.
   *
   * Only one level deep; this just warms the static entity cache for
   * serialization.
   *
   * @param \Drupal\Core\Entity\EntityInterface[] $entities
   *   The entities whose references to load.
   *
   * @return string[]
   *   The IDs of the entity types loaded, keyed by themselves.
   */
  protected function loadReferencedEntities(array $entities) : array {
    $entity_type_manager = $this->getEntityTypeManager();
    $targets = [];
    foreach ($entities as $entity) {
      if (!$entity instanceof FieldableEntityInterface) {
        continue;
      }
      foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
        if (!is_a($definition->getItemDefinition()->getClass(), EntityReferenceItem::class, TRUE)) {
          continue;
        }
        $target_type = $definition->getSetting('target_type');
        if (!$target_type || !(($entity_type_manager->getDefinition($target_type, FALSE)) instanceof ContentEntityTypeInterface)) {
          continue;
        }
        foreach ($entity->get($field_name) as $field_item) {
          if (isset($field_item->target_id)) {
            $targets[$target_type][$field_item->target_id] = $field_item->target_id;
          }
        }
      }
    }

    foreach ($targets as $target_type => $ids) {
      $entity_type_manager->getStorage($target_type)->loadMultiple(array_values($ids));
    }
    $types = array_keys($targets);
    return array_combine($types, $types);
  }

  /**
   * Exports a single entity, as part of the export batch.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to export.
   * @param array $serializer_context
   *   The serializer context.
   * @param \DrushBatchContext|array $context
   *   The batch context.
   */
  protected function exportEntityToContext(EntityInterface $entity, array $serializer_context, &$context) : void {
    $entity_type = $entity->getEntityTypeId();

    // Create the name
    $bundle = $entity->bundle();
    $uuid = $entity->uuid();
    $name = $entity_type . "." .  $bundle . "." . $uuid;

    if (!isset($context['sandbox']['exported'][$name])) {

      // Generate the YAML file.
      $exported_entity = $this->getContentExporter()
                              ->exportEntity($entity, $serializer_context);

      if (isset($serializer_context['export_type'])){
        if ($serializer_context['export_type'] == 'snapshot') {
          //Save to cs_db_snapshot table.
          $activeStorage = new ContentDatabaseStorage(\Drupal::database(), 'cs_db_snapshot');
          $activeStorage->cs_write($name, Yaml::decode($exported_entity), $entity_type.'.'.$bundle);
        }else{
          // Compate the YAML from the snapshot.
          // If for some reason is not on our snapshoot then add it.
          // Or if the new YAML is different the update it.
          $activeStorage = new ContentDatabaseStorage(\Drupal::database(), 'cs_db_snapshot');
          $exported_entity_snapshoot = $activeStorage->cs_read($name);

          if (!$exported_entity_snapshoot || Yaml::encode($exported_entity_snapshoot) !== $exported_entity ){
            //Save to cs_db_snapshot table.
            $activeStorage->cs_write($name, Yaml::decode($exported_entity), $entity_type.'.'.$bundle);
          }

          if ($serializer_context['export_type'] == 'tar') {
            // YAML in Archive .
            $this->getArchiver()->addString("entities/$entity_type/$bundle/$name.yml", $exported_entity);

            // Include Files to the archiver.
            if (method_exists($entity, 'getFileUri')
                && !empty($serializer_context['content_sync_directory_files']) ) {
              $uri = $entity->getFileUri();
              $scheme = \Drupal::service('stream_wrapper_manager')->getScheme($uri);
              $destination = "{$serializer_context['content_sync_directory_files']}/{$scheme}/";
              $destination = str_replace($scheme . '://', $destination, $uri);
              $strip_path = str_replace('/files' , '', $serializer_context['content_sync_directory_files'] );
              $this->getArchiver()->addModify([$destination], '', $strip_path);
            }
          }
          if( $serializer_context['export_type'] == 'folder') {
            // YAML in a directory.
            $path = $serializer_context['content_sync_directory_entities']."/$entity_type/$bundle";
            $destination = $path . "/$name.yml";
            \Drupal::service('file_system')->prepareDirectory($path, FileSystemInterface::CREATE_DIRECTORY);
            $file =  \Drupal::service('file_system')->saveData($exported_entity, $destination, FileSystemInterface::EXISTS_REPLACE);
          }

          // Invalidate the CS Cache of the entity.
          \Drupal::cache('content')->invalidate($entity_type.".".$bundle.":".$name);

          if (
            isset($serializer_context['include_dependencies']) && $serializer_context['include_dependencies']
            &&
            (
              // Lacking more specific info, proceed.
              !isset($serializer_context['batch_info']) || !is_array($serializer_context['batch_info']) ||
              // Export initially targeted some set of entities, so deal with
              // all dependencies.
              !empty($serializer_context['batch_info']['uuids']) ||
              // Export targeting all the given entity types, so "including dependencies" is already accounted for.
              (!isset($serializer_context['batch_info']['entity_types']) || !empty($serializer_context['batch_info']['entity_types']))
            )
          ) {
            //Include Dependencies
            if (!isset($context['sandbox']['dependencies'][$name])) {
              $exported_entity = Yaml::decode($exported_entity);

              $queue = $this->contentSyncManager->generateExportQueue([$name => $exported_entity], $context['sandbox']['exported'], $serializer_context);
              $new_deps = array_diff_key($queue, $context['sandbox']['dependencies']);
              $context['sandbox']['dependencies'] += $new_deps;
              unset($new_deps[$name]);
              if (!empty($new_deps)) {
                // Update the batch queue.
                array_map([$this->exportQueue, 'createItem'], $new_deps);
                $context['sandbox']['max'] = $context['sandbox']['max'] + count($new_deps);
              }
            }
          }

          $context['sandbox']['exported'][$name] = $name;
          $context['results'][] = $name;
          // Increment the progress for the message.
          $message_progress = $context['sandbox']['progress'] + 1;
          $context['message'] = "$name {$message_progress}/{$context['sandbox']['max']}";
        }
      }

    }
  }

  /**
   * Generate UUID YAML file
   * To use for site UUID validation.
   *
   * @param array $serializer_context
   *   The batch content to persist.
   * @param \DrushBatchContext|array $context
   *   The batch context.
   */
  public function generateSiteUUIDFile(array $serializer_context, &$context) {
    //Include Site UUID to YML file
    $site_config = \Drupal::config('system.site');
    $site_uuid_source = $site_config->get('uuid');
    $entity['site_uuid'] = $site_uuid_source;

    // Set the name
    $name = "site.uuid";
    if (isset($serializer_context['export_type'])){
      if ($serializer_context['export_type'] == 'snapshot') {
        //Save to cs_db_snapshot table.
        $activeStorage = new ContentDatabaseStorage(\Drupal::database(), 'cs_db_snapshot');
        $activeStorage->write($name, $entity);
      }elseif( $serializer_context['export_type'] == 'tar') {
        // Add YAML to the archiver
        $this->getArchiver()->addString("entities/$name.yml", Yaml::encode($entity));
      }elseif( $serializer_context['export_type'] == 'folder') {
        $path = $serializer_context['content_sync_directory_entities'];
        $destination = $path . "/$name.yml";
        \Drupal::service('file_system')->prepareDirectory($path, FileSystemInterface::CREATE_DIRECTORY);
        $file = \Drupal::service('file_system')->saveData(Yaml::encode($entity), $destination, FileSystemInterface::EXISTS_REPLACE);
      }
    }
    $context['message'] = $name;
    $context['results'][] = $name;
    $context['finished'] = 1;
  }

  /**
   * Finish batch.
   *
   * Provide information about the Content Batch results.
   */
   public function finishContentExportBatch($success, $results, $operations) {
    if ($success) {
      if (isset($results['errors'])){
        $errors = $results['errors'];
        unset($results['errors']);
      }
      $results = array_unique($results);
      // Log all the items processed
      foreach ($results as $key => $result) {
        if ($key != 'errors') {
          //drupal_set_message(t('Processed UUID @title.', array('@title' => $result)));
          $this->getExportLogger()
               ->info('Processed UUID @title.', [
                 '@title' => $result,
                 'link' => 'Export',
               ]);
        }
      }
      if (isset($errors) && !empty($errors)) {
        // Log the errors
        $errors = array_unique($errors);
        foreach ($errors as $error) {
          //drupal_set_message($error, 'error');
          $this->getExportLogger()->error($error);
        }
        // Log the note that the content was exported with errors.
        \Drupal::messenger()->addWarning($this->t('The content was exported with errors. <a href=":content-overview">Logs</a>', [':content-overview' => Url::fromRoute('content.overview')->toString()]));
        $this->getExportLogger()
             ->warning('The content was exported with errors.', ['link' => 'Export']);
      }
      else {
        // Log the new created export link if applicable.
        \Drupal::messenger()->addStatus($this->t('The content was exported successfully. <a href=":export-download">Download tar file</a>', [':export-download' => Url::fromRoute('content.export_download')->toString()]));
        $this->getExportLogger()
             ->info('The content was exported successfully. <a href=":export-download">Download tar file</a>', [
               ':export-download' =>  Url::fromRoute('content.export_download')->toString(),
               'link' => 'Export',
             ]);
      }
    }
    else {
      // Log that there was an error.
      $message = $this->t('Finished with an error.<a href=":content-overview">Logs</a>', [':content-overview' => Url::fromRoute('content.overview')->toString()]);
      \Drupal::messenger()->addStatus($message);
      $this->getExportLogger()
           ->error('Finished with an error.', ['link' => 'Export']);
    }
  }

  protected function getArchiver() {
    if (!isset($this->archiver)) {
      $this->archiver = new ArchiveTar($this->getTempFile(), 'gz');
    }
    return $this->archiver;
  }

  protected function getTempFile() {
    return \Drupal::service('file_system')->getTempDirectory() . '/content.tar.gz';
  }

  /**
   * @return \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  abstract protected function getEntityTypeManager();

  /**
   * @return \Drupal\content_sync\Exporter\ContentExporterInterface
   */
  abstract protected function getContentExporter();

  /**
   * @return \Psr\Log\LoggerInterface
   */
  abstract protected function getExportLogger();

}
