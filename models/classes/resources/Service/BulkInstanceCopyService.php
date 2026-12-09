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

    public function __construct(
        ResourceTransferInterface $resourceTransfer,
        Ontology $ontology,
        LoggerInterface $logger
    ) {
        $this->resourceTransfer = $resourceTransfer;
        $this->ontology = $ontology;
        $this->logger = $logger;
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

    private function copyInstance(string $id, string $destinationClassUri, ?string $aclMode): void
    {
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
                ResourceTransferCommand::TRANSFER_MODE_COPY
            )
        );
    }
}
