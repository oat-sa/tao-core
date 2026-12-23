<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\model\resources\Service;

use oat\generis\model\data\Ontology;
use oat\tao\model\resources\Contract\RootClassesListServiceInterface;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\Contract\ResourceTransferInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Copies a batch of instances to a destination class.
 *
 * Each item is transferred independently: a failure on one item is logged,
 * recorded in the result, and never aborts the remaining items of the batch.
 */
class BulkInstanceCopyService
{
    public const MESSAGE_CLASS_NOT_COPYABLE = 'Resource is a class and cannot be copied as an instance';

    private ResourceTransferInterface $resourceTransfer;
    private Ontology $ontology;
    private LoggerInterface $logger;
    private RootClassesListServiceInterface $rootClasses;

    public function __construct(
        ResourceTransferInterface $resourceTransfer,
        Ontology $ontology,
        LoggerInterface $logger,
        RootClassesListServiceInterface $rootClasses
    ) {
        $this->resourceTransfer = $resourceTransfer;
        $this->ontology = $ontology;
        $this->logger = $logger;
        $this->rootClasses = $rootClasses;
    }

    /**
     * @param string[] $ids List of instance URIs to copy
     * @param string $destinationClassUri URI of the destination class
     * @param string|null $aclMode One of ResourceTransferCommand::ACL_* or null (defaults to destination ACL)
     *
     * @return array{
     *     processed: int,
     *     succeeded: int,
     *     failed: int,
     *     failures: array<int, array{id: string, message: string}>
     * }
     */
    public function copyAll(array $ids, string $destinationClassUri, ?string $aclMode): array
    {
        $succeeded = 0;
        $failures = [];

        foreach ($ids as $id) {
            try {
                $this->copyInstance((string)$id, $destinationClassUri, $aclMode);
                $succeeded++;
            } catch (Throwable $exception) {
                $this->logger->error(
                    'Error copying instance {uri} to {destination}: {message}',
                    [
                        'uri' => $id,
                        'destination' => $destinationClassUri,
                        'message' => $exception->getMessage(),
                        'exception' => $exception,
                    ]
                );

                $failures[] = [
                    'id' => (string)$id,
                    'message' => $exception->getMessage(),
                ];
            }
        }

        $failed = count($failures);

        return [
            'processed' => $succeeded + $failed,
            'succeeded' => $succeeded,
            'failed' => $failed,
            'failures' => $failures,
        ];
    }

    /**
     * Copy selected classes as hierarchies and individual items into the destination.
     * This method is used only by the asynchronous Copy To task.
     *
     * @param string[] $ids
     * @param string $destinationClassUri
     * @param string|null $aclMode
     * @return array{processed:int,succeeded:int,failed:int,failures:array<int,array{id:string,message:string}>}
     */
    public function copyAllAsync(array $ids, string $destinationClassUri, ?string $aclMode): array
    {
        $selection = $this->normalizeSelection($ids);
        $result = [
            'succeeded' => 0,
            'failures' => $selection['failures'],
        ];

        $this->copySelectedClasses($selection['classes'], $destinationClassUri, $aclMode, $result);
        $this->copySelectedInstances($selection['instances'], $destinationClassUri, $aclMode, $result);

        return $this->createAsyncCopyResult($result);
    }

    /**
     * Separate explicitly selected classes from instances and record lookup failures.
     *
     * @param string[] $ids
     * @return array{classes:string[],instances:string[],failures:array<int,array{id:string,message:string}>}
     */
    public function normalizeSelection(array $ids): array
    {
        $selection = ['classes' => [], 'instances' => [], 'failures' => []];
        foreach (array_unique(array_map('strval', $ids)) as $id) {
            try {
                $resource = $this->ontology->getResource($id);
                $key = $resource->isClass() ? 'classes' : 'instances';
                $selection[$key][] = $id;
            } catch (Throwable $exception) {
                $selection['failures'][] = ['id' => $id, 'message' => $exception->getMessage()];
            }
        }

        if ($selection['classes'] === []) {
            return $selection;
        }

        $selectedClasses = [];
        foreach ($selection['classes'] as $classId) {
            try {
                $selectedClasses[$classId] = $this->ontology->getClass($classId);
            } catch (Throwable $exception) {
                $selection['failures'][] = ['id' => $classId, 'message' => $exception->getMessage()];
            }
        }
        $selection['classes'] = array_keys($selectedClasses);

        // A selected class already includes its descendants and their instances.
        foreach (['classes', 'instances'] as $key) {
            $filteredIds = [];
            foreach ($selection[$key] as $id) {
                try {
                    $types = $key === 'classes'
                        ? [$selectedClasses[$id]]
                        : $this->ontology->getResource($id)->getTypes();
                    $covered = false;
                    foreach ($selectedClasses as $classId => $class) {
                        if ($key === 'classes' && $id === $classId) {
                            continue;
                        }
                        foreach ($types as $type) {
                            if ($type->getUri() === $classId || $type->isSubClassOf($class)) {
                                $covered = true;
                                break 2;
                            }
                        }
                    }

                    if (!$covered) {
                        $filteredIds[] = $id;
                    }
                } catch (Throwable $exception) {
                    $selection['failures'][] = ['id' => $id, 'message' => $exception->getMessage()];
                }
            }
            $selection[$key] = $filteredIds;
            if ($key === 'classes') {
                $selectedClasses = array_intersect_key($selectedClasses, array_flip($filteredIds));
            }
        }

        return $selection;
    }

    /**
     * Copy explicitly selected classes with their complete class trees.
     *
     * @param string[] $classIds
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function copySelectedClasses(
        array $classIds,
        string $destinationClassUri,
        ?string $aclMode,
        array &$result
    ): void {
        foreach ($classIds as $classId) {
            try {
                $this->resourceTransfer->transfer(new ResourceTransferCommand(
                    $classId,
                    $destinationClassUri,
                    $aclMode,
                    ResourceTransferCommand::TRANSFER_MODE_COPY,
                    [ResourceTransferCommand::OPTION_COPY_TRANSLATIONS => true]
                ));
                $result['succeeded']++;
            } catch (Throwable $exception) {
                $this->recordAsyncCopyFailure($classId, $destinationClassUri, $exception, $result);
            }
        }
    }

    /**
     * Copy individually selected items directly, applying the destination schema.
     *
     * @param string[] $instanceIds
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function copySelectedInstances(
        array $instanceIds,
        string $destinationClassUri,
        ?string $aclMode,
        array &$result
    ): void {
        foreach ($instanceIds as $id) {
            try {
                $this->copyInstance($id, $destinationClassUri, $aclMode, true);
                $result['succeeded']++;
            } catch (Throwable $exception) {
                $this->recordAsyncCopyFailure($id, $destinationClassUri, $exception, $result);
            }
        }
    }

    /**
     * Build the task result from its success count and per-resource failures.
     *
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     * @return array{processed:int,succeeded:int,failed:int,failures:array<int,array{id:string,message:string}>}
     */
    private function createAsyncCopyResult(array $result): array
    {
        $failed = count($result['failures']);

        return [
            'processed' => $result['succeeded'] + $failed,
            'succeeded' => $result['succeeded'],
            'failed' => $failed,
            'failures' => $result['failures'],
        ];
    }

    /**
     * Log and retain a failed resource copy for the queued task report.
     *
     * @param array{succeeded:int,failures:array<int,array{id:string,message:string}>} $result
     */
    private function recordAsyncCopyFailure(
        string $resourceUri,
        string $destinationClassUri,
        Throwable $exception,
        array &$result
    ): void {
        $this->logAsyncCopyFailure($resourceUri, $destinationClassUri, $exception);
        $result['failures'][] = ['id' => $resourceUri, 'message' => $exception->getMessage()];
    }

    private function logAsyncCopyFailure(string $sourceUri, string $destinationClassUri, Throwable $exception): void
    {
        $this->logger->error(
            'Error copying resource {uri} to {destination}: {message}',
            [
                'uri' => $sourceUri,
                'destination' => $destinationClassUri,
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]
        );
    }

    private function copyInstance(
        string $id,
        string $destinationClassUri,
        ?string $aclMode,
        bool $copyTranslations = false
    ): void {
        if ($this->ontology->getResource($id)->isClass()) {
            throw new RuntimeException(
                sprintf('%s (uri: %s)', self::MESSAGE_CLASS_NOT_COPYABLE, $id)
            );
        }

        $this->resourceTransfer->transfer(
            new ResourceTransferCommand(
                $id,
                $destinationClassUri,
                $aclMode,
                ResourceTransferCommand::TRANSFER_MODE_COPY,
                $copyTranslations ? [ResourceTransferCommand::OPTION_COPY_TRANSLATIONS => true] : []
            )
        );
    }
}
