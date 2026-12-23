<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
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

use common_exception_Unauthorized;
use InvalidArgumentException;
use oat\generis\model\data\Ontology;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\Contract\ResourceTransferInterface;
use oat\tao\model\accessControl\PermissionChecker;
use oat\tao\model\security\SignatureValidator;
use oat\tao\model\task\BulkMoveAll;
use oat\tao\model\taskQueue\QueueDispatcherInterface;
use oat\tao\model\taskQueue\BatchTaskScheduler;
use oat\tao\model\taskQueue\Task\TaskInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class BulkMoveAllService
{
    private const BATCH_SIZE = 50;
    private QueueDispatcherInterface $queueDispatcher;
    private PermissionChecker $permissionChecker;
    private SignatureValidator $signatureValidator;
    private Ontology $ontology;
    private ResourceTransferInterface $resourceTransfer;
    private LoggerInterface $logger;

    public function __construct(
        QueueDispatcherInterface $queueDispatcher,
        PermissionChecker $permissionChecker,
        SignatureValidator $signatureValidator,
        Ontology $ontology,
        ResourceTransferInterface $resourceTransfer,
        LoggerInterface $logger
    ) {
        $this->queueDispatcher = $queueDispatcher;
        $this->permissionChecker = $permissionChecker;
        $this->signatureValidator = $signatureValidator;
        $this->ontology = $ontology;
        $this->resourceTransfer = $resourceTransfer;
        $this->logger = $logger;
    }

    public function queue(
        mixed $items,
        string $destinationClassUri,
        string $rootClassUri,
        ?string $aclMode
    ): TaskInterface {
        [$ids, $destinationClass, $containsClasses] = $this->validate($items, $destinationClassUri, $rootClassUri);

        $scheduler = new BatchTaskScheduler($this->queueDispatcher);
        return $scheduler->schedule(
            $ids,
            $containsClasses ? count($ids) : self::BATCH_SIZE,
            new BulkMoveAll(),
            static fn (array $batch): array => [
                BulkMoveAll::PARAM_IDS => $batch,
                BulkMoveAll::PARAM_DESTINATION => $destinationClassUri,
                BulkMoveAll::PARAM_ACL_MODE => $aclMode,
            ],
            __('Moving resources to "%s"', $destinationClass->getLabel())
        );
    }

    /**
     * @param string[] $ids
     * @return array{
     *     processed: int,
     *     succeeded: int,
     *     failed: int,
     *     failures: array<int, array{id: string, message: string}>
     * }
     */
    public function moveAll(array $ids, string $destinationClassUri, ?string $aclMode): array
    {
        $succeeded = 0;
        $failures = [];

        foreach ($ids as $id) {
            try {
                $this->resourceTransfer->transfer(
                    new ResourceTransferCommand(
                        (string) $id,
                        $destinationClassUri,
                        $aclMode,
                        ResourceTransferCommand::TRANSFER_MODE_MOVE
                    )
                );
                $succeeded++;
            } catch (Throwable $exception) {
                $this->logger->error(
                    'Error moving resource {uri} to {destination}: {message}',
                    [
                        'uri' => $id,
                        'destination' => $destinationClassUri,
                        'message' => $exception->getMessage(),
                        'exception' => $exception,
                    ]
                );
                $failures[] = ['id' => (string) $id, 'message' => $exception->getMessage()];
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
     * @return array{0: string[], 1: core_kernel_classes_Class, 2: bool}
     */
    private function validate(mixed $items, string $destinationClassUri, string $rootClassUri): array
    {
        if (!is_array($items) || $items === []) {
            throw new InvalidArgumentException('No instances specified.');
        }

        $ids = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id'], $item['signature']) || !is_string($item['id'])) {
                throw new InvalidArgumentException('Resource ids and signatures must be specified.');
            }
            $ids[] = $item['id'];
        }

        $rootClass = $this->ontology->getClass($rootClassUri);
        $containsClasses = false;
        foreach ($ids as $id) {
            $resource = $this->ontology->getResource($id);
            if ($resource->isClass()) {
                $containsClasses = true;
                $resourceClass = $this->ontology->getClass($id);
                $belongsToRoot = $resourceClass->isSubClassOf($rootClass) || $resourceClass->equals($rootClass);
            } else {
                $belongsToRoot = $resource->isInstanceOf($rootClass);
            }

            if (!$belongsToRoot) {
                throw new \oat\tao\model\security\SecurityException(
                    sprintf('Resource "%s" is not part of root class "%s".', $id, $rootClassUri)
                );
            }
        }

        $this->signatureValidator->checkSignatures($items);

        foreach ($ids as $id) {
            if (!$this->permissionChecker->hasWriteAccess($id)) {
                throw new common_exception_Unauthorized(
                    sprintf('Permission denied to write to resource "%s".', $id)
                );
            }
        }

        $destinationClass = $this->ontology->getClass($destinationClassUri);
        if (!$destinationClass->isClass()) {
            throw new InvalidArgumentException('Destination class must be a valid class');
        }

        if (!$destinationClass->isSubClassOf($rootClass) && !$destinationClass->equals($rootClass)) {
            throw new InvalidArgumentException(
                sprintf('Destination class "%s" is not valid for this resource type.', $destinationClassUri)
            );
        }

        if (!$this->permissionChecker->hasWriteAccess($destinationClassUri)) {
            throw new common_exception_Unauthorized('Permission denied to write in the selected class.');
        }

        return [$ids, $destinationClass, $containsClasses];
    }
}
