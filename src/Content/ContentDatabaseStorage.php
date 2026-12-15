<?php

namespace Drupal\content_sync\Content;

use Drupal\Core\Config\DatabaseStorage as DatabaseStorage;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Database\Database;

/**
 * Defines the Database storage.
 */
class ContentDatabaseStorage extends DatabaseStorage {

  /**
   * Gets the snapshot collection for the given content name.
   *
   * Content is stored under names of the form "<entity_type>.<bundle>.<uuid>",
   * in the "<entity_type>.<bundle>" collection. Anything else (such as
   * "site.uuid") is stored in the default collection.
   *
   * Lookups should include the collection, so that they can use the table's
   * (collection, name) primary key instead of scanning the whole table.
   *
   * @param string $name
   *   The content name.
   *
   * @return string
   *   The collection the content is stored in.
   */
  public static function collectionFromName(string $name) : string {
    $parts = explode('.', $name);
    return count($parts) === 3 ? "{$parts[0]}.{$parts[1]}" : StorageInterface::DEFAULT_COLLECTION;
  }

  /**
   * {@inheritdoc}
   */
  public function cs_write($name, array $data, $collection) {
    $data = $this->encode($data);
    try {
      return $this->cs_doWrite($name, $data, $collection);
    }
    catch (\Exception $e) {
      // If there was an exception, try to create the table.
      if ($this->ensureTableExists()) {
        return $this->cs_doWrite($name, $data, $collection);
      }
      // Some other failure that we can not recover from.
      throw $e;
    }
  }

  /**
   * Helper method so we can re-try a write.
   *
   * @param string $name
   *   The content name.
   * @param string $data
   *   The content data, already dumped to a string.
   * @param string $collection
   *   The content collection name, entity type + bundle.
   *
   * @return bool
   */
  protected function cs_doWrite($name, $data, $collection) {
    // The merge on the (collection, name) primary key replaces any existing
    // row, so there is no need to delete it first.
    return (bool) $this->connection->merge($this->table, $this->options)
      ->keys(['collection', 'name'], [$collection, $name])
      ->fields(['data' => $data])
      ->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function cs_read($name) {
    $data = FALSE;
    try {
      $raw = $this->connection->query('SELECT data FROM {' . $this->connection->escapeTable($this->table) . '} WHERE collection = :collection AND name = :name', [
        ':collection' => static::collectionFromName($name),
        ':name' => $name,
      ], $this->options)->fetchField();
      if ($raw !== FALSE) {
        $data = $this->decode($raw);
      }
    }
    catch (\Exception $e) {
      // If we attempt a read without actually having the database or the table
      // available, just return FALSE so the caller can handle it.
    }
    return $data;
  }

  /**
   * Implements Drupal\Core\Config\StorageInterface::delete().
   *
   * @throws PDOException
   *
   * @todo Ignore replica targets for data manipulation operations.
   */
  public function cs_delete($name) {
    return (bool) $this->connection->delete($this->table, $this->options)
      ->condition('collection', static::collectionFromName($name))
      ->condition('name', $name)
      ->execute();
  }

}
