<?php

namespace Engine\Cache\MySQL;

use Engine\Cache\Contract\CacheableInterface;
use Engine\Cache\Contract\CacheableTypeRegistryInterface;
use Engine\Cache\Contract\CacheRepositoryInterface;
use Engine\Database\Exception\CoreDatabaseException;
use Engine\Database\MySQL\MySQLClient;

class MySQLCacheRepository implements CacheRepositoryInterface
{
    public function __construct(
        private string $storageTableName,
        private MySQLClient $storage,
        private CacheableTypeRegistryInterface $cacheableTypeRegistry,
    )
    {
    }

    /**
     * @throws CoreDatabaseException
     */
    public function getByKey(string $cacheKey): ?CacheableInterface
    {
        $cacheRecord = current(
            $this
                ->storage
                ->select(
                    $this->storageTableName,
                    [
                        '`key`' => $cacheKey,
                        'expires_at' => [
                            'operator' => '>',
                            'value' => $this->formatTimestamp(time()),
                        ],
                    ],
                    limit: 1,
                ) ?? [],
        );

        if (!is_array($cacheRecord)) {
            return null;
        }

        $cacheableType = $this->cacheableTypeRegistry->getByName((string) $cacheRecord['type']);

        if ($cacheableType === null) {
            return null;
        }

        $blueprintClass = $cacheableType->getBlueprintClass();

        if (!is_a($blueprintClass, CacheableInterface::class, true)) {
            return null;
        }

        $value = json_decode((string) $cacheRecord['value'], true);

        if (!is_array($value)) {
            return null;
        }

        return $blueprintClass::fromArray($value);
    }

    /**
     * @throws CoreDatabaseException
     */
    public function set(
        string $cacheKey,
        CacheableInterface $cacheValue,
        int $ttl = 3600,
    ): void
    {
        $value = json_encode($cacheValue->toArray());

        if ($value === false) {
            return;
        }

        $this
            ->storage
            ->insert(
                $this->storageTableName,
                [
                    'key' => $cacheKey,
                    'type' => $cacheValue->getCachedItemType()->getName(),
                    'expires_at' => $this->formatTimestamp(time() + $ttl),
                    'value' => $value,
                ],
                'ON DUPLICATE KEY UPDATE'
                    . ' `type` = VALUES(`type`),'
                    . ' `expires_at` = VALUES(`expires_at`),'
                    . ' `value` = VALUES(`value`)',
            );
    }

    /**
     * @throws CoreDatabaseException
     */
    public function delete(string $cacheKey): void
    {
        $this
            ->storage
            ->delete(
                $this->storageTableName,
                [
                    '`key`' => $cacheKey,
                ],
            );
    }

    /**
     * @throws CoreDatabaseException
     */
    public function clear(): void
    {
        $this
            ->storage
            ->delete(
                $this->storageTableName,
                [],
            );
    }

    /**
     * @throws CoreDatabaseException
     */
    public function clearExpired(): int
    {
        $condition = [
            'expires_at' => [
                'operator' => '<=',
                'value' => $this->formatTimestamp(time()),
            ],
        ];
        $expiredCount = $this->storage->count($this->storageTableName, $condition);

        $this->storage->delete($this->storageTableName, $condition);

        return $expiredCount;
    }

    private function formatTimestamp(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }
}
